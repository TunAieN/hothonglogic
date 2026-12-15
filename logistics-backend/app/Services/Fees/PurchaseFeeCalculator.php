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
        usort($bands, fn ($a, $b) => $a['amount_from_vnd'] <=> $b['amount_from_vnd']);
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

    public function calculate(int $base, array $bands): array
    {
        abort_if($base < 0, 422, 'Tiền hàng không được âm.');
        foreach ($this->validate($bands) as $band) {
            if ($base >= (int) $band['amount_from_vnd'] && ($band['amount_to_vnd'] === null || $base <= (int) $band['amount_to_vnd'])) {
                return ['base_amount_vnd' => $base, 'percentage' => (string) $band['percentage'],
                    'gross_amount_vnd' => BigDecimal::of($base)->multipliedBy((string) $band['percentage'])->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt(), 'band' => $band];
            }
        }
        throw new HttpException(422, 'Không xác định được bậc giá.');
    }
}
