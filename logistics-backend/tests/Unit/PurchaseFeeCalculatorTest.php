<?php

namespace Tests\Unit;

use App\Services\Fees\PurchaseFeeCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PurchaseFeeCalculatorTest extends TestCase
{
    public static function thresholds(): array
    {
        return [[0, 0], [1000000, 30000], [2000000, 60000], [2000001, 50000], [20000000, 500000], [20000001, 400000], [100000000, 2000000], [100000001, 1000000], [150000000, 1500000]];
    }

    #[DataProvider('thresholds')]
    public function test_flat_tier_half_up(int $base, int $expected): void
    {
        $bands = array_map(fn ($b) => ['amount_from_vnd' => $b[0], 'amount_to_vnd' => $b[1], 'percentage' => $b[2]], [[0, 2000000, '3.0000'], [2000001, 20000000, '2.5000'], [20000001, 100000000, '2.0000'], [100000001, null, '1.0000']]);
        $this->assertSame($expected, (new PurchaseFeeCalculator)->calculate($base, $bands)['gross_amount_vnd']);
    }

    public function test_exact_half_is_rounded_up_and_no_float_overflow(): void
    {
        $calc = new PurchaseFeeCalculator;
        $this->assertSame(1, $calc->calculate(1, [['amount_from_vnd' => 0, 'amount_to_vnd' => null, 'percentage' => '50.0000']])['gross_amount_vnd']);
        $this->assertSame(9999999999999, $calc->calculate(9999999999999, [['amount_from_vnd' => 0, 'amount_to_vnd' => null, 'percentage' => '100.0000']])['gross_amount_vnd']);
    }
}
