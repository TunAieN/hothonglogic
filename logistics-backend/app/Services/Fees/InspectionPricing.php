<?php

namespace App\Services\Fees;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class InspectionPricing
{
    public function calculate(array $rules, array $quantities, int $previousQuantity, int $scopeQuantity): array
    {
        $performed = (int) $quantities['item'];
        abort_unless($scopeQuantity > 0 && $performed > 0 && $previousQuantity >= 0 && $previousQuantity + $performed <= $scopeQuantity, 409, 'Số lượng kiểm đếm vượt phạm vi đã chấp thuận.');
        $scopePricing = BigDecimal::of($rules['minimum_fee_vnd'])->isPositive() || BigDecimal::of($rules['fixed_fee_vnd'])->isPositive()
            || collect($rules['components'])->contains(fn ($c) => $c['method'] === 'flat_tier');
        $calculator = app(QuantityFeeCalculator::class);
        if (! $scopePricing) return $calculator->calculate($rules, $quantities, ['item' => (string) $previousQuantity]);
        abort_unless(count($rules['components']) === 1 && $rules['components'][0]['basis_unit'] === 'item', 422, 'Kiểm đếm toàn phạm vi cần cơ sở số lượng sản phẩm duy nhất.');
        $quote = $calculator->calculate($rules, ['item' => (string) $scopeQuantity]);
        $full = $quote['amount_vnd'];
        $previous = BigDecimal::of($full)->multipliedBy($previousQuantity)->dividedBy($scopeQuantity, 0, RoundingMode::HALF_UP)->toInt();
        $cumulative = BigDecimal::of($full)->multipliedBy($previousQuantity + $performed)->dividedBy($scopeQuantity, 0, RoundingMode::HALF_UP)->toInt();
        $quote['amount_vnd'] = $cumulative - $previous;
        $quote['scope_allocation'] = ['quantity' => $scopeQuantity, 'full_amount_vnd' => $full, 'previous_quantity' => $previousQuantity,
            'performed_quantity' => $performed, 'method' => 'cumulative_proportion_half_up'];
        return $quote;
    }
}
