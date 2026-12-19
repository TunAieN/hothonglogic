<?php

namespace App\Services\Shipping;

use App\Exceptions\CnPackageInputException;

final class ParcelDimensions
{
    public const AXES = ['actual_length', 'actual_width', 'actual_height'];

    public static function positive(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value > 0;
    }

    public static function complete(array $dimensions, string $weight = 'weight'): bool
    {
        foreach ([$weight, ...self::AXES] as $field) {
            if (! self::positive($dimensions[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public static function validateReceiving(array $dimensions): void
    {
        foreach (['weight' => 'Khối lượng', 'actual_length' => 'Chiều dài',
            'actual_width' => 'Chiều rộng', 'actual_height' => 'Chiều cao'] as $field => $label) {
            if (! self::positive($dimensions[$field] ?? null)) {
                throw new CnPackageInputException($label.' phải lớn hơn 0.', $field);
            }
        }
    }

    public static function cubicCentimetres(array $dimensions): float
    {
        return (float) $dimensions['actual_length'] * (float) $dimensions['actual_width'] * (float) $dimensions['actual_height'];
    }
}
