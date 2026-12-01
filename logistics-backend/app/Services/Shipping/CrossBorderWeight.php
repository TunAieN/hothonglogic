<?php

namespace App\Services\Shipping;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class CrossBorderWeight
{
    public static function kg(int|float|string|null $value): BigDecimal
    {
        return BigDecimal::of($value ?? 0)->toScale(3, RoundingMode::HALF_UP);
    }

    public static function volumetric(array $dimensions): BigDecimal
    {
        $length = BigDecimal::of($dimensions['actual_length'] ?? 0);
        $width = BigDecimal::of($dimensions['actual_width'] ?? 0);
        $height = BigDecimal::of($dimensions['actual_height'] ?? 0);
        if (! $length->isPositive() || ! $width->isPositive() || ! $height->isPositive()) {
            return self::kg(0);
        }

        return $length->multipliedBy($width)->multipliedBy($height)->dividedBy(6000, 3, RoundingMode::HALF_UP);
    }
}
