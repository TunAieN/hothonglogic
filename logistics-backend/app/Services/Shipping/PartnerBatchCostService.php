<?php

namespace App\Services\Shipping;

use App\Exceptions\CnPackageInputException;
use App\Models\AuditLog;
use App\Models\CnBatch;
use App\Models\PartnerBatchCost;
use App\Models\PartnerBatchCostAllocation;
use App\Models\PartnerRateCard;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PartnerBatchCostService
{
    public function estimateAtDispatch(CnBatch $batch, Collection $packages, array $packing, string $date, ?int $actor): PartnerBatchCost
    {
        // The dispatch transaction owns the batch and package row locks.
        $existing = $batch->partnerCost()->lockForUpdate()->first();
        if ($existing) {
            return $existing;
        }
        if ($batch->status !== CnBatch::STATUS_PENDING) {
            throw new CnPackageInputException('Chỉ ghi giá vốn dự kiến khi xác nhận xuất lô mới.');
        }

        $cards = PartnerRateCard::query()
            ->where('partner_id', $batch->logistics_partner_id)
            ->whereHas('offering', fn ($offering) => $offering->where('route_id', $batch->cross_border_route_id)
                ->where('service_id', $batch->cross_border_service_id)->where('is_active', true))
            ->where('status', 'active')->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->limit(2)->lockForUpdate()->get();
        if ($cards->count() !== 1) {
            throw new CnPackageInputException('Cần đúng một bảng giá vốn có hiệu lực cho đối tác, tuyến và dịch vụ của lô trước khi xuất.');
        }
        $card = $cards->sole();
        if (! in_array($card->currency, ['VND', 'CNY'], true)) {
            throw new CnPackageInputException('Đơn vị tiền của bảng giá vốn chưa được hỗ trợ.');
        }
        $scale = $card->currency === 'VND' ? 0 : 2;

        $gross = CrossBorderWeight::kg($packing['actual_batch_weight']);
        $material = CrossBorderWeight::kg($packing['package_material_weight']);
        $goods = $gross->minus($material);
        $volume = CrossBorderWeight::volumetric($packing);
        $chargeable = match ($card->pricing_basis) {
            'batch_chargeable_weight' => BigDecimal::max($gross, $volume),
            'batch_actual_weight' => $gross,
            'batch_goods_weight' => $goods,
            default => throw new CnPackageInputException('Phương pháp cân của hợp đồng chưa được hỗ trợ.'),
        };
        if (! $goods->isPositive() || ! $chargeable->isPositive() || $chargeable->isGreaterThan('999999999.999')) {
            throw new CnPackageInputException('Số cân tính giá vốn của lô không hợp lệ.');
        }

        $schedule = $card->tiers()->orderBy('sort_order')->lockForUpdate()->get();
        $tiers = $schedule->filter(fn ($tier) => $chargeable->isGreaterThan($tier->min_weight)
            && ($tier->max_weight === null || $chargeable->isLessThanOrEqualTo($tier->max_weight)));
        if ($tiers->count() !== 1) {
            throw new CnPackageInputException('Cân tính giá vốn không khớp duy nhất một khung của hợp đồng.');
        }
        $tier = $tiers->first();
        $method = $card->calculation_method ?? CrossBorderTierPricing::WHOLE_WEIGHT;
        $progressive = null;
        if ($method === CrossBorderTierPricing::PROGRESSIVE) {
            try {
                $progressive = CrossBorderTierPricing::progressive($chargeable, $schedule->map(
                    fn ($band) => $band->only(['id', 'min_weight', 'max_weight', 'unit_price']),
                ), false, $scale);
            } catch (DomainException $exception) {
                throw new CnPackageInputException($exception->getMessage());
            }
        }
        $estimate = $progressive['total'] ?? $chargeable->multipliedBy($tier->unit_price)->toScale($scale, RoundingMode::HALF_UP);
        if ($estimate->isGreaterThan('99999999999999.99')) {
            throw new CnPackageInputException('Giá vốn dự kiến vượt giới hạn lưu trữ.');
        }

        $weights = $packages->mapWithKeys(function ($package) {
            $weight = BigDecimal::max(CrossBorderWeight::kg($package->getRawOriginal('weight')),
                CrossBorderWeight::kg($package->getRawOriginal('volumetric_weight')),
                CrossBorderWeight::kg($package->getRawOriginal('chargeable_weight')));
            if (! $weight->isPositive()) {
                throw new CnPackageInputException('Có kiện trong lô thiếu cân phân bổ giá vốn.');
            }

            return [$package->id => (string) $weight];
        })->all();

        $cost = new PartnerBatchCost;
        $cost->forceFill([
            'cn_batch_id' => $batch->id, 'partner_id' => $batch->logistics_partner_id,
            'rate_card_id' => $card->id, 'currency' => $card->currency,
            'chargeable_weight' => (string) $chargeable, 'estimated_total' => (string) $estimate, 'status' => 'estimated',
            'rate_snapshot' => [
                'version' => $progressive ? 2 : 1, 'applied_on' => $date, 'currency' => $card->currency, 'money_scale' => $scale,
                'partner_id' => $batch->logistics_partner_id, 'route_id' => $batch->cross_border_route_id,
                'service_id' => $batch->cross_border_service_id, 'service_code' => $batch->shipping_type,
                'rate_card' => $card->only(['id', 'code', 'name', 'effective_from', 'effective_to', 'updated_at']),
                'tier' => $tier->only(['id', 'min_weight', 'max_weight', 'unit_price']),
                'calculation_method' => $method,
                ...($progressive ? ['tier_schedule' => $progressive['schedule'], 'charged_tiers' => $progressive['tiers']] : []),
                'pricing_basis' => $card->pricing_basis, 'volumetric_divisor' => 6000,
                'weights' => ['goods_kg' => (string) $goods, 'packaging_kg' => (string) $material, 'gross_kg' => (string) $gross,
                    'volumetric_kg' => (string) $volume, 'chargeable_kg' => (string) $chargeable],
                'package_weights' => $weights, 'estimated_total' => (string) $estimate,
            ],
        ])->save();
        $this->audit($cost, 'partner_batch_cost_estimated', $actor, null, $cost->rate_snapshot);

        return $cost;
    }

    public function confirm(CnBatch $batch, string $freight, string $surcharge, string $reason, int $actor): PartnerBatchCost
    {
        return DB::transaction(function () use ($batch, $freight, $surcharge, $reason, $actor) {
            $batch = CnBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $cost = $batch->partnerCost()->lockForUpdate()->firstOrFail();
            $snapshot = $cost->rate_snapshot;
            $scale = $snapshot['money_scale'];
            $base = BigDecimal::of($freight);
            $extras = BigDecimal::of($surcharge);
            if (! $base->isPositiveOrZero() || ! $extras->isPositiveOrZero()
                || ! $base->isEqualTo($base->toScale($scale, RoundingMode::DOWN))
                || ! $extras->isEqualTo($extras->toScale($scale, RoundingMode::DOWN))) {
                throw new HttpException(422, 'Giá vốn hoặc phụ phí không đúng đơn vị làm tròn của tiền tệ.');
            }
            $total = $base->plus($extras)->toScale(2);
            abort_if($total->isGreaterThan('99999999999999.99'), 422, 'Tổng giá vốn vượt giới hạn lưu trữ.');
            $reason = trim($reason);
            $difference = $total->minus($cost->estimated_total);
            $confirmation = [
                'freight' => (string) $base->toScale(2), 'surcharge' => (string) $extras->toScale(2),
                'total' => (string) $total, 'difference' => (string) $difference, 'reason' => $reason,
            ];

            if ($cost->status === 'confirmed') {
                abort_unless($confirmation == ($snapshot['confirmation'] ?? null), 409, 'Giá vốn đã chốt. Cần dùng quy trình điều chỉnh để thay đổi.');

                return $cost;
            }
            abort_unless($cost->status === 'estimated' && $batch->handed_over_at, 409, 'Chỉ chốt giá vốn đã dự kiến của lô đã bàn giao.');
            abort_if((! $difference->isZero() || $extras->isPositive()) && $reason === '', 422, 'Cần ghi lý do chênh lệch hoặc phụ phí.');

            foreach ($this->allocate($total, $scale, $snapshot['package_weights']) as $id => $amount) {
                (new PartnerBatchCostAllocation)->forceFill([
                    'partner_batch_cost_id' => $cost->id, 'cn_package_id' => $id,
                    'allocated_weight' => $snapshot['package_weights'][$id], 'allocated_amount' => $amount,
                ])->save();
            }
            $cost->forceFill([
                'confirmed_total' => (string) $total, 'surcharge_total' => (string) $extras->toScale(2),
                'confirmed_by' => $actor, 'confirmed_at' => now(), 'status' => 'confirmed',
                'rate_snapshot' => $snapshot + ['confirmation' => $confirmation],
            ])->save();
            $this->audit($cost, 'partner_batch_cost_confirmed', $actor, ['status' => 'estimated', 'estimated_total' => $cost->estimated_total], $confirmation);

            return $cost;
        }, 3);
    }

    private function allocate(BigDecimal $total, int $scale, array $weights): array
    {
        $units = $total->toScale($scale)->getUnscaledValue();
        $weights = array_map(fn ($weight) => BigDecimal::of($weight)->toScale(3)->getUnscaledValue(), $weights);
        $totalWeight = array_reduce($weights, fn (BigInteger $sum, BigInteger $weight) => $sum->plus($weight), BigInteger::zero());
        abort_unless($totalWeight->isPositive(), 409, 'Thiếu snapshot cân phân bổ của lô.');

        $allocated = BigInteger::zero();
        $shares = [];
        foreach ($weights as $id => $weight) {
            [$whole, $remainder] = $units->multipliedBy($weight)->quotientAndRemainder($totalWeight);
            $shares[] = ['id' => $id, 'whole' => $whole, 'remainder' => $remainder];
            $allocated = $allocated->plus($whole);
        }
        usort($shares, fn ($a, $b) => $b['remainder']->compareTo($a['remainder']) ?: ($a['id'] <=> $b['id']));
        $left = $units->minus($allocated)->toInt();
        $amounts = [];
        foreach ($shares as $index => $share) {
            $unitsForPackage = $share['whole']->plus($index < $left ? 1 : 0);
            $amounts[$share['id']] = (string) BigDecimal::ofUnscaledValue($unitsForPackage, $scale)->toScale(2);
        }

        return $amounts;
    }

    private function audit(PartnerBatchCost $cost, string $action, ?int $actor, ?array $before, array $after): void
    {
        AuditLog::query()->create([
            'entity_type' => PartnerBatchCost::class, 'entity_id' => $cost->id,
            'user_id' => $actor, 'action' => $action, 'created_at' => now(),
            'before_data' => $before, 'after_data' => $after,
        ]);
    }
}
