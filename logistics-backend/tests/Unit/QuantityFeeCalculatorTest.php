<?php

namespace Tests\Unit;

use App\Services\Fees\QuantityFeeCalculator;
use Database\Seeders\ConsignmentVasQaSeeder;
use DomainException;
use PHPUnit\Framework\TestCase;

class QuantityFeeCalculatorTest extends TestCase
{
    private function rules(): array
    {
        return ['combination' => 'sum', 'rounding_method' => 'HALF_UP', 'rounding_step' => '1', 'measurement_basis' => 'initial',
            'volumetric_divisor' => '6000', 'minimum_fee_vnd' => '0', 'fixed_fee_vnd' => '0',
            'components' => [['basis_unit' => 'item', 'method' => 'progressive', 'bands' => [
                ['from' => '0', 'to' => '10', 'unit_price_vnd' => '3000'], ['from' => '10', 'to' => '50', 'unit_price_vnd' => '2000'],
                ['from' => '50', 'to' => '100', 'unit_price_vnd' => '1500'], ['from' => '100', 'to' => null, 'unit_price_vnd' => '1000'],
            ]]]];
    }

    public function test_progressive_quantity_and_partial_execution_are_consistent(): void
    {
        $calc = new QuantityFeeCalculator;
        $rules = $this->rules();
        $this->assertSame(32000, $calc->calculate($rules, ['item' => '11'])['amount_vnd']);
        $first = $calc->calculate($rules, ['item' => '8']);
        $next = $calc->calculate($rules, ['item' => '43'], ['item' => '8']);
        $this->assertSame(111500, $first['amount_vnd'] + $next['amount_vnd']);
        $this->assertSame($calc->calculate($rules, ['item' => '51'])['amount_vnd'], $first['amount_vnd'] + $next['amount_vnd']);
        $previous = 0;
        for ($quantity = 1; $quantity <= 120; $quantity++) {
            $fee = $calc->calculate($rules, ['item' => $quantity])['amount_vnd'];
            $this->assertGreaterThan($previous, $fee);
            $previous = $fee;
        }
    }

    public function test_max_weight_volume_minimum_and_fixed_fee_do_not_double_charge(): void
    {
        $rules = $this->rules();
        $rules['combination'] = 'max';
        $rules['minimum_fee_vnd'] = '30000';
        $rules['fixed_fee_vnd'] = '5000';
        $rules['components'] = [
            ['basis_unit' => 'actual_kg', 'method' => 'flat_tier', 'bands' => [['from' => '0', 'to' => null, 'unit_price_vnd' => '10000']]],
            ['basis_unit' => 'm3', 'method' => 'flat_tier', 'bands' => [['from' => '0', 'to' => null, 'unit_price_vnd' => '1500000']]],
        ];
        $this->assertSame(155000, (new QuantityFeeCalculator)->calculate($rules, ['actual_kg' => '10', 'm3' => '0.1'])['amount_vnd']);
        $this->assertSame(30000, (new QuantityFeeCalculator)->calculate($rules, ['actual_kg' => '1', 'm3' => '0.001'])['amount_vnd']);
    }

    public function test_cm_dimensions_preserve_small_volume_and_decimal_weight(): void
    {
        $measurement = (new QuantityFeeCalculator)->measurements(['weight_kg' => '1.125', 'length_cm' => '10', 'width_cm' => '20', 'height_cm' => '30'], '6000');
        $this->assertSame('0.006000000', $measurement['m3']);
        $this->assertSame('1.000000000', $measurement['volumetric_kg']);
        $this->assertSame('1.125', $measurement['chargeable_kg']);
    }

    public function test_overlap_gaps_negative_prices_and_missing_measurements_are_rejected(): void
    {
        $calc = new QuantityFeeCalculator;
        foreach (['9', '11', '-1'] as $from) {
            $rules = $this->rules();
            $rules['components'][0]['bands'][1]['from'] = $from;
            try {
                $calc->validate($rules);
                $this->fail('Invalid bands accepted');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DomainException::class);
        $calc->calculate($this->rules(), []);
    }

    public function test_rounding_happens_only_after_combining_components(): void
    {
        $rules = $this->rules();
        $rules['components'] = [
            ['basis_unit' => 'actual_kg', 'method' => 'flat_tier', 'bands' => [['from' => '0', 'to' => null, 'unit_price_vnd' => '1']]],
            ['basis_unit' => 'm3', 'method' => 'flat_tier', 'bands' => [['from' => '0', 'to' => null, 'unit_price_vnd' => '1']]],
        ];
        $this->assertSame(1, (new QuantityFeeCalculator)->calculate($rules, ['actual_kg' => '0.4', 'm3' => '0.4'])['amount_vnd']);
    }

    public function test_partial_rounding_uses_cumulative_delta_and_fixed_only_needs_no_fake_quantity(): void
    {
        $rules = $this->rules();
        $rules['components'][0]['bands'] = [['from' => '0', 'to' => null, 'unit_price_vnd' => '0.5']];
        $calc = new QuantityFeeCalculator;
        $this->assertSame(1, $calc->calculate($rules, ['item' => '1'])['amount_vnd']);
        $this->assertSame(0, $calc->calculate($rules, ['item' => '1'], ['item' => '1'])['amount_vnd']);
        $rules['components'] = [];
        $rules['fixed_fee_vnd'] = '15000';
        $this->assertSame(15000, $calc->calculate($rules, [])['amount_vnd']);
    }

    public function test_master_prompt_progressive_example_totals_247000_for_reinforcement(): void
    {
        $rules = ConsignmentVasQaSeeder::rules();
        $calc = new QuantityFeeCalculator;
        $this->assertSame(40000, $calc->calculate($rules['INSPECTION'], ['item' => '15'])['amount_vnd']);
        $quantities = $calc->measurements(['weight_kg' => '5', 'length_cm' => '60', 'width_cm' => '50', 'height_cm' => '40'], '6000');
        $this->assertSame('0.120000000', $quantities['m3']);
        foreach (['WOOD_PACKING', 'SHOCK_PROTECTION'] as $code) {
            foreach ($rules[$code]['components'] as &$component) {
                $component['method'] = 'progressive';
            }
            unset($component);
        }
        $wood = $calc->calculate($rules['WOOD_PACKING'], $quantities);
        $shock = $calc->calculate($rules['SHOCK_PROTECTION'], $quantities);
        $this->assertSame(176000, $wood['amount_vnd']);
        $this->assertSame(71000, $shock['amount_vnd']);
        $this->assertSame(247000, $wood['amount_vnd'] + $shock['amount_vnd']);
    }
}
