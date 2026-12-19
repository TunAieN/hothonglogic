<?php

namespace App\Services\Orders;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class ConsignmentDeclaredMoney
{
    public const CNY_RULE = 'required|regex:/^\d{1,11}(?:\.\d{1,4})?$/D';
    public const VND_RULE = 'required|regex:/^\d{1,13}$/D';

    public static function multiply(string $unit, int $quantity): string
    {
        return (string) BigDecimal::of($unit)->multipliedBy($quantity)->stripTrailingZeros();
    }

    public static function project(object $row, array $metadata, int $quantity, ?int $allocation = null, int $previous = 0): array
    {
        $baseCny = $row->declared_currency === 'CNY' ? $row->declared_value : null;
        $baseVnd = $row->declared_currency === 'VND' ? $row->declared_value : null;
        $vnd = $metadata['declared_unit_vnd'] ?? null;
        $unit = static fn ($total, int $scale) => $total === null || $quantity < 1 ? null
            : (string) BigDecimal::of($total)->dividedBy($quantity, $scale, RoundingMode::HALF_UP)->stripTrailingZeros();
        $allocate = static function ($total) use ($quantity, $allocation, $previous): ?string {
            if ($total === null || $quantity < 1) return null;
            $amount = BigDecimal::of($total);
            if ($allocation === null) return (string) $amount->stripTrailingZeros();
            // Allocate the difference of cumulative portions to conserve the original total.
            $portion = static fn (int $count) => $amount->multipliedBy(min($quantity, $count))
                ->dividedBy($quantity, 4, RoundingMode::HALF_UP);
            return (string) $portion($previous + $allocation)->minus($portion($previous))->stripTrailingZeros();
        };

        return [
            'unit_cny' => $unit($baseCny, 4),
            'unit_vnd' => $vnd ?? $unit($baseVnd, 4),
            'total_cny' => $allocate($baseCny),
            'total_vnd' => $vnd !== null ? self::multiply($vnd, $allocation ?? $quantity) : $allocate($baseVnd),
        ];
    }
}
