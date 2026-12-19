<?php

namespace App\Services\Fees;

use Brick\Math\BigDecimal as Decimal;
use Brick\Math\RoundingMode;
use DomainException;

/** Versioned decimal arithmetic. No tariff defaults, database lookup or early rounding. */
final class QuantityFeeCalculator
{
    private const BASES = ['item', 'actual_kg', 'volumetric_kg', 'chargeable_kg', 'm3', 'package', 'declared_value'];

    public function validate(array $rules): void
    {
        if (! in_array($rules['combination'] ?? null, ['max', 'sum'], true)
            || ! in_array($rules['rounding_method'] ?? null, ['HALF_UP', 'CEILING'], true)
            || $this->number($rules['rounding_step'] ?? null)->isLessThan(1)
            || $this->number($rules['rounding_step'])->stripTrailingZeros()->getScale() > 0
            || ! in_array($rules['measurement_basis'] ?? null, ['initial', 'before_service', 'before_each_service', 'final'], true)
            || $this->number($rules['volumetric_divisor'] ?? null)->isLessThanOrEqualTo(0)
            || ! isset($rules['components']) || ! is_array($rules['components'])) {
            throw new DomainException('Thiếu cấu hình công thức, cân đo hoặc làm tròn.');
        }
        $this->number($rules['minimum_fee_vnd'] ?? null);
        $this->number($rules['fixed_fee_vnd'] ?? null);
        if ($rules['components'] === [] && ! $this->number($rules['fixed_fee_vnd'])->isPositive() && ! $this->number($rules['minimum_fee_vnd'])->isPositive()) {
            throw new DomainException('Phí cố định cần số tiền hoặc phí tối thiểu lớn hơn 0.');
        }
        if (collect($rules['components'])->contains(fn ($component) => ($component['method'] ?? null) === 'base_increment')
            && count($rules['components']) !== 1 && ! (($rules['pricing_policy'] ?? null) === 'wood_max_kg_m3_v1'
                && $rules['combination'] === 'max' && count($rules['components']) === 2
                && collect($rules['components'])->pluck('basis_unit')->sort()->values()->all() === ['actual_kg', 'm3']
                && collect($rules['components'])->every(fn ($c) => ($c['method'] ?? null) === 'base_increment'))) {
            throw new DomainException('Bảng giá phí cơ sở chọn đúng một phương pháp tính.');
        }
        $seen = [];
        foreach ($rules['components'] as $component) {
            $basis = $component['basis_unit'] ?? '';
            if (! in_array($basis, self::BASES, true) || isset($seen[$basis])
                || ! in_array($component['method'] ?? null, ['flat_tier', 'progressive', 'base_increment'], true)
                || empty($component['bands'])) {
                throw new DomainException('Cơ sở tính phí hoặc phương pháp bậc giá không hợp lệ.');
            }
            $seen[$basis] = true;
            $previous = Decimal::zero();
            foreach (array_values($component['bands']) as $i => $band) {
                $from = $this->number($band['from'] ?? null);
                $to = isset($band['to']) ? $this->number($band['to']) : null;
                $this->number($band['unit_price_vnd'] ?? null);
                if ($component['method'] === 'base_increment') {
                    $this->number($band['base_fee_vnd'] ?? null);
                    $baseQuantity = $this->number($band['base_quantity'] ?? null);
                    $step = $this->number($band['increment_step'] ?? null);
                    if (! $step->isPositive() || $baseQuantity->isLessThan($from)
                        || ($to !== null && $baseQuantity->isGreaterThan($to))) {
                        throw new DomainException('Phí cơ sở và bước tăng thêm không thuộc khoảng áp dụng.');
                    }
                }

                if ($previous === null || ! $from->isEqualTo($previous) || ($to !== null && ! $to->isGreaterThan($from))) {
                    throw new DomainException('Bậc giá phải liên tiếp, không chồng lấn, bắt đầu từ 0.');
                }
                if ($to === null && $i !== count($component['bands']) - 1) {
                    throw new DomainException('Chỉ bậc cuối được không giới hạn.');
                }
                $previous = $to;
            }
            if ($previous !== null && $component['method'] !== 'base_increment') {
                throw new DomainException('Bậc cuối phải bao phủ phần vượt ngưỡng.');
            }
        }
    }

    /** Bands use (from,to]; zero is valid and has zero variable fee. */
    public function calculate(array $rules, array $quantities, array $alreadyPerformed = []): array
    {
        $this->validate($rules);
        $amounts = [];
        $details = [];
        foreach ($rules['components'] as $component) {
            $basis = $component['basis_unit'];
            $quantity = $this->number($quantities[$basis] ?? null);
            $offset = $this->number($alreadyPerformed[$basis] ?? '0');
            if (in_array($basis, ['item', 'package'], true) && ($quantity->stripTrailingZeros()->getScale() > 0 || $offset->stripTrailingZeros()->getScale() > 0)) {
                throw new DomainException('Số lượng sản phẩm/kiện phải là số nguyên.');
            }
            if (! $offset->isZero() && $component['method'] !== 'progressive') {
                throw new DomainException('Bậc đạt được cần khóa tổng phạm vi và phân bổ trước khi quyết toán từng phần.');
            }
            $end = $offset->plus($quantity);
            $amount = Decimal::zero();
            $slices = [];
            $matched = false;
            foreach ($component['bands'] as $band) {
                $from = $this->number($band['from']);
                $to = isset($band['to']) ? $this->number($band['to']) : null;
                if ($component['method'] === 'base_increment') {
                    if ($quantity->isZero()) { $matched = true; break; }
                    if ($end->isGreaterThan($from) && ($to === null || $end->isLessThanOrEqualTo($to))) {
                        $steps = Decimal::max(Decimal::zero(), $quantity->minus($band['base_quantity']))
                            ->dividedBy($band['increment_step'], 0, RoundingMode::CEILING);
                        $amount = $steps->multipliedBy($band['unit_price_vnd'])->plus($band['base_fee_vnd']);
                        $slices[] = ['quantity' => (string) $quantity, 'increment_count' => (string) $steps,
                            'band' => $band, 'amount_vnd' => (string) $amount];
                        $matched = true;
                        break;
                    }
                } elseif ($component['method'] === 'flat_tier') {
                    if ($quantity->isZero() || ($end->isGreaterThan($from) && ($to === null || $end->isLessThanOrEqualTo($to)))) {
                        $amount = $quantity->multipliedBy($band['unit_price_vnd']);
                        $slices[] = ['quantity' => (string) $quantity, 'band' => $band, 'amount_vnd' => (string) $amount];
                        break;
                    }
                } else {
                    $slice = Decimal::min($end, $to ?? $end)->minus(Decimal::max($offset, $from));
                    if ($slice->isPositive()) {
                        $value = $slice->multipliedBy($band['unit_price_vnd']);
                        $amount = $amount->plus($value);
                        $slices[] = ['quantity' => (string) $slice, 'band' => $band, 'amount_vnd' => (string) $value];
                    }
                }
            }
            if ($component['method'] === 'base_increment' && ! $matched) {
                throw new DomainException('Số đo vượt phạm vi bảng giá đã chấp thuận.');
            }
            $amounts[] = $amount;
            $details[] = ['basis_unit' => $basis, 'quantity' => (string) $quantity, 'offset' => (string) $offset, 'amount_vnd' => (string) $amount, 'slices' => $slices];
        }
        $variable = $amounts === [] ? Decimal::zero() : ($rules['combination'] === 'max' ? Decimal::max(...$amounts) : array_reduce($amounts, fn ($sum, $v) => $sum->plus($v), Decimal::zero()));
        $raw = Decimal::max($variable->plus($rules['fixed_fee_vnd']), $this->number($rules['minimum_fee_vnd']));
        $mode = $rules['rounding_method'] === 'CEILING' ? RoundingMode::CEILING : RoundingMode::HALF_UP;
        $amount = $raw->dividedBy($rules['rounding_step'], 0, $mode)->multipliedBy($rules['rounding_step'])->toInt();
        if (array_filter($alreadyPerformed, fn ($v) => ! $this->number($v)->isZero()) !== []) {
            if (count($rules['components']) !== 1 || $rules['components'][0]['method'] !== 'progressive'
                || ! $this->number($rules['fixed_fee_vnd'])->isZero() || ! $this->number($rules['minimum_fee_vnd'])->isZero()) {
                throw new DomainException('Phân bổ lũy tiến nhiều lần cần một cơ sở tính và không có phí cố định/tối thiểu từng lần.');
            }
            $basis = $rules['components'][0]['basis_unit'];
            $previous = $this->number($alreadyPerformed[$basis] ?? '0');
            $end = $previous->plus($this->number($quantities[$basis]));
            // Difference of cumulative rounded totals preserves exact historical allocations.
            $amount = $this->calculate($rules, [$basis => (string) $end])['amount_vnd']
                - $this->calculate($rules, [$basis => (string) $previous])['amount_vnd'];
        }

        return ['amount_vnd' => $amount, 'unrounded_vnd' => (string) $raw, 'components' => $details, 'rules' => $rules];
    }

    public function measurements(array $data, string $divisor): array
    {
        $weight = $this->number($data['weight_kg'] ?? null);
        $length = $this->number($data['length_cm'] ?? null);
        $width = $this->number($data['width_cm'] ?? null);
        $height = $this->number($data['height_cm'] ?? null);
        $divide = $this->number($divisor);
        if (! $weight->isPositive() || ! $length->isPositive() || ! $width->isPositive() || ! $height->isPositive() || ! $divide->isPositive()) {
            throw new DomainException('Cân nặng, kích thước cm và hệ số quy đổi phải lớn hơn 0.');
        }
        $cm3 = $length->multipliedBy($width)->multipliedBy($height);
        $volume = $cm3->dividedBy('1000000', 9, RoundingMode::HALF_UP);
        $volumetric = $cm3->dividedBy($divide, 9, RoundingMode::HALF_UP);

        return ['actual_kg' => (string) $weight, 'm3' => (string) $volume, 'volumetric_kg' => (string) $volumetric, 'chargeable_kg' => (string) Decimal::max($weight, $volumetric)];
    }

    private function number(mixed $value): Decimal
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/\A\d+(?:\.\d{1,9})?\z/D', (string) $value)) {
            throw new DomainException('Thiếu số thập phân không âm hợp lệ (tối đa 9 chữ số thập phân).');
        }
        $number = Decimal::of($value);
        if ($number->isGreaterThan('9999999999999')) {
            throw new DomainException('Giá trị vượt giới hạn nghiệp vụ.');
        }

        return $number;
    }
}
