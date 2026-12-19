<?php

namespace App\Services\Fees;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PurchaseFeeCalculator
{
    public function validate(array $bands): array
    {
        abort_if($bands === [], 422, 'Bảng giá cần có ít nhất một bậc.');
        abort_unless(array_is_list($bands), 422, 'Danh sách bậc giá không hợp lệ.');
        $next = 0;
        foreach ($bands as $i => $band) {
            $from = $band['amount_from_vnd'] ?? null;
            $to = $band['amount_to_vnd'] ?? null;
            foreach ([$from, $to] as $value) {
                abort_if($value !== null && (! preg_match('/^\d+$/D', (string) $value) || BigDecimal::of($value)->isGreaterThan(PHP_INT_MAX - 1)), 422, 'Ngưỡng VND phải là số nguyên không âm hợp lệ.');
            }
            abort_if($from === null || (int) $from !== $next || ($to !== null && (int) $to < (int) $from), 422, 'Bậc giá chồng lấn, thiếu khoảng hoặc sai thứ tự.');
            $p = (string) ($band['percentage'] ?? '');
            abort_unless(preg_match('/^\d+(\.\d{1,4})?$/D', $p), 422, 'Tỷ lệ cần có tối đa 4 chữ số thập phân.');
            abort_if(BigDecimal::of($p)->isGreaterThan(100), 422, 'Tỷ lệ phải từ 0 đến 100%.');
            abort_if(($to === null) !== ($i === count($bands) - 1), 422, 'Chỉ bậc cuối được không giới hạn và phải không giới hạn.');
            $next = $to === null ? 0 : (int) $to + 1;
        }

        return $bands;
    }

    public function calculate(int $base, array $bands, string $method = 'flat_tier'): array
    {
        abort_if($base < 0, 422, 'Tiền hàng không được âm.');
        $bands = $this->validate($bands);
        if ($method === 'progressive_tier') {
            return $this->progressive($base, $bands);
        }
        abort_unless($method === 'flat_tier', 422, 'Phương pháp tính phí không hợp lệ.');
        foreach ($bands as $band) {
            if ($base >= (int) $band['amount_from_vnd'] && ($band['amount_to_vnd'] === null || $base <= (int) $band['amount_to_vnd'])) {
                return ['base_amount_vnd' => $base, 'percentage' => (string) $band['percentage'],
                    'gross_amount_vnd' => BigDecimal::of($base)->multipliedBy((string) $band['percentage'])->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt(), 'band' => $band];
            }
        }
        throw new HttpException(422, 'Không xác định được bậc giá.');
    }

    private function progressive(int $base, array $bands): array
    {
        $lower = 0;
        $total = BigDecimal::zero();
        $allocated = 0;
        $tiers = [];
        foreach ($bands as $band) {
            $upper = $band['amount_to_vnd'] ?? null;
            // Inclusive integer bands begin at previous upper + 1, not the slice boundary.
            $part = max(0, min($base, (int) ($upper ?? $base)) - $lower);
            $exact = BigDecimal::of($part)->multipliedBy((string) $band['percentage'])->dividedBy(100, 6);
            $total = $total->plus($exact);
            // Display deltas telescope. Never feed display rounding back into the fee.
            $display = $total->toScale(0, RoundingMode::HALF_UP)->toInt();
            $tiers[] = [
                'amount_from_vnd' => (int) $band['amount_from_vnd'],
                'amount_to_vnd' => $upper === null ? null : (int) $upper,
                'percentage' => (string) $band['percentage'],
                'portion_vnd' => $part, 'exact_fee_vnd' => (string) $exact,
                'fee_vnd' => $display - $allocated,
            ];
            $allocated = $display;
            $lower = (int) $upper;
        }

        return ['base_amount_vnd' => $base, 'percentage' => null, 'band' => null,
            'tiers' => $tiers, 'exact_total_vnd' => (string) $total,
            'gross_amount_vnd' => $allocated, 'discount_amount_vnd' => 0,
            'final_amount_vnd' => $allocated, 'rounding' => 'HALF_UP',
            'calculation_method' => 'progressive_tier'];
    }

    public function lockedProgressive(int $base, array $snapshot): int
    {
        return $this->calculate($base, $snapshot['tiers'] ?? [], 'progressive_tier')['gross_amount_vnd'];
    }
}
