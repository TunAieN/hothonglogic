<?php
namespace Tests\Unit;

use App\Services\Fees\QuantityFeeCalculator;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ValueAddedBaseIncrementTest extends TestCase
{
    private function tariff(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/vas-base-increment-proposals.json'), true, flags: JSON_THROW_ON_ERROR)[$name];
    }

    public function test_weight_steps_round_up_without_double_charging(): void
    {
        $calculator = new QuantityFeeCalculator;
        foreach ([['0.001', 70000], ['1', 70000], ['1.000001', 73500], ['2', 73500], ['2.1', 77000]] as [$quantity, $fee]) {
            $this->assertSame($fee, $calculator->calculate($this->tariff('WOOD_PACKING_KG'), ['actual_kg' => $quantity])['amount_vnd']);
        }
        foreach ([['1', 28160], ['1.001', 33440], ['3', 38720]] as [$quantity, $fee]) {
            $this->assertSame($fee, $calculator->calculate($this->tariff('SHOCK_PROTECTION_KG'), ['chargeable_kg' => $quantity])['amount_vnd']);
        }
    }

    public function test_volume_boundaries_and_fractional_steps(): void
    {
        $calculator = new QuantityFeeCalculator;
        foreach ([['0.001', 70000], ['0.01', 70000], ['0.010001', 85000], ['0.02', 85000],
            ['0.1', 205000], ['0.100001', 255000], ['0.2', 255000], ['1', 655000],
            ['1.000001', 1310000], ['2', 1310000], ['1000', 655000000]] as [$quantity, $fee]) {
            $this->assertSame($fee, $calculator->calculate($this->tariff('WOOD_PACKING_M3'), ['m3' => $quantity])['amount_vnd']);
        }
        $this->expectException(DomainException::class);
        $calculator->calculate($this->tariff('WOOD_PACKING_M3'), ['m3' => '1000.000001']);
    }

    public function test_bulky_shock_uses_configured_divisor(): void
    {
        $calculator = new QuantityFeeCalculator;
        $rules = $this->tariff('SHOCK_PROTECTION_KG');
        $values = $calculator->measurements(['weight_kg' => '1', 'length_cm' => '60', 'width_cm' => '40', 'height_cm' => '30'], $rules['volumetric_divisor']);
        $this->assertSame('12.000000000', $values['chargeable_kg']);
        $this->assertSame(86240, $calculator->calculate($rules, $values)['amount_vnd']);
    }

    public function test_conflicting_methods_are_rejected(): void
    {
        $rules = $this->tariff('WOOD_PACKING_KG');
        $rules['components'][] = $this->tariff('WOOD_PACKING_M3')['components'][0];
        $this->expectException(DomainException::class);
        (new QuantityFeeCalculator)->calculate($rules, ['actual_kg' => '2', 'm3' => '0.2']);
    }

    public function test_approved_wood_max_keeps_both_calculations_without_adding_them(): void
    {
        $rules = $this->tariff('WOOD_PACKING_KG');
        $rules['components'][] = $this->tariff('WOOD_PACKING_M3')['components'][0];
        $rules['pricing_policy'] = 'wood_max_kg_m3_v1';
        $calculator = new QuantityFeeCalculator;
        foreach ([['3', '0.006', 77000], ['3', '0.2', 255000], ['1.01', '0.010001', 85000]] as [$kg, $m3, $expected]) {
            $quote = $calculator->calculate($rules, ['actual_kg' => $kg, 'm3' => $m3]);
            $this->assertCount(2, $quote['components']);
            $this->assertSame($expected, $quote['amount_vnd']);
            $this->assertSame($expected, max(array_map(fn ($row) => (int) $row['amount_vnd'], $quote['components'])));
        }
        $rules['combination'] = 'sum';
        $this->expectException(DomainException::class);
        $calculator->calculate($rules, ['actual_kg' => '3', 'm3' => '0.2']);
    }
}
