<?php

namespace App\Services\Shipping;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;

final class CrossBorderTierPricing
{
    public const WHOLE_WEIGHT = 'whole_weight';

    public const PROGRESSIVE = 'progressive';

    /**
     * Partner lower bounds are exclusive. Retail lower bounds are the first
     * valid 0.001 kg increment, so 5.001 means the part strictly above 5 kg.
     */
    public static function progressive(BigDecimal $weight, iterable $tiers, bool $inclusiveMinimum, int $moneyScale): array
    {
        $weight = CrossBorderWeight::kg((string) $weight);
        $lower = CrossBorderWeight::kg(0);
        $total = BigDecimal::zero();
        $charged = [];
        $schedule = [];

        foreach ($tiers as $tier) {
            $min = CrossBorderWeight::kg($tier['min_weight']);
            $max = $tier['max_weight'] === null ? null : CrossBorderWeight::kg($tier['max_weight']);
            $price = BigDecimal::of($tier['unit_price'])->toScale(2);
            $configuredLower = $inclusiveMinimum && $min->isPositive() ? $min->minus('0.001') : $min;
            if ($lower === null || ! $configuredLower->isEqualTo($lower)
                || ($max !== null && $max->isLessThanOrEqualTo($lower))
                || $price->isNegative() || ($tier['price_type'] ?? 'per_kg') !== 'per_kg') {
                throw new DomainException('Các khung giá lũy tiến phải nối tiếp từ 0 kg, có đơn giá theo kg và không chồng lấn.');
            }

            $band = ['id' => $tier['id'], 'min_exclusive' => (string) $lower,
                'max_inclusive' => $max === null ? null : (string) $max, 'unit_price' => (string) $price];
            $schedule[] = $band;
            if ($weight->isGreaterThan($lower)) {
                $portion = ($max === null ? $weight : BigDecimal::min($weight, $max))->minus($lower);
                $amount = $portion->multipliedBy($price);
                $total = $total->plus($amount);
                $charged[] = $band + ['charged_weight' => (string) $portion, 'amount_before_rounding' => (string) $amount];
            }
            $lower = $max;
        }

        if ($charged === [] || ($lower !== null && $weight->isGreaterThan($lower))) {
            throw new DomainException('Khung giá lũy tiến không bao phủ toàn bộ cân tính phí.');
        }

        return ['total' => $total->toScale($moneyScale, RoundingMode::HALF_UP), 'tiers' => $charged, 'schedule' => $schedule];
    }
}
