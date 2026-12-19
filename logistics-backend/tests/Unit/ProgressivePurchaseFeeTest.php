<?php

namespace Tests\Unit;

use App\Services\Fees\PurchaseFeeCalculator;
use App\Services\Finance\FinancialMath;
use PHPUnit\Framework\TestCase;

class ProgressivePurchaseFeeTest extends TestCase
{
    private const METHOD = 'progressive_tier';

    public function test_live_card_boundaries_and_monotonicity(): void
    {
        $card = json_decode(file_get_contents(__DIR__.'/../Fixtures/purchase-fee-v1.json'), true, 512, JSON_THROW_ON_ERROR);
        $bands = $card['details'];
        $calc = new PurchaseFeeCalculator;
        $inputs = [0, 1, 1000000, 1999999, 2000000, 2000001, 2100000, 3000000, 5000000, 99999999, 100000000, 100000001, 9000000000000];
        foreach ($bands as $band) {
            if ($band['amount_to_vnd'] !== null) {
                foreach ([-1, 0, 1] as $offset) {
                    $inputs[] = $band['amount_to_vnd'] + $offset;
                }
            }
        }
        for ($i = 0; $i < 2000; $i++) {
            $inputs[] = $i * 79199;
        }
        sort($inputs);
        $previous = 0;
        foreach (array_unique($inputs) as $base) {
            $fee = $calc->calculate($base, $bands, self::METHOD);
            $this->assertGreaterThanOrEqual($previous, $fee['gross_amount_vnd']);
            $this->assertSame($base, array_sum(array_column($fee['tiers'], 'portion_vnd')));
            $this->assertSame($fee['gross_amount_vnd'], array_sum(array_column($fee['tiers'], 'fee_vnd')));
            $previous = $fee['gross_amount_vnd'];
        }
        foreach ([0=>0, 1=>0, 1000000=>30000, 1999999=>60000, 2000000=>60000, 2000001=>60000,
            2100000=>62500, 3000000=>85000, 5000000=>135000, 19999999=>510000, 20000000=>510000,
            20000001=>510000, 99999999=>2110000, 100000000=>2110000, 100000001=>2110000] as $amount=>$expected) {
            $this->assertSame($expected, $calc->calculate($amount, $bands, self::METHOD)['gross_amount_vnd']);
        }
        $snapshot = $calc->calculate(5000000, $bands, self::METHOD);
        $math = new FinancialMath;
        $first = $math->feeReduction(3000000, '', 135000, 0, 0, $snapshot);
        $this->assertSame(75000, $first['reduction_vnd']);
        $this->assertSame(60000, $math->feeReduction(5000000, '', 135000, 75000, 0, $snapshot)['reduction_vnd']);
    }

    public function test_fractional_slices_round_only_at_total(): void
    {
        $bands = [['amount_from_vnd'=>0,'amount_to_vnd'=>1,'percentage'=>'24.9999'],
            ['amount_from_vnd'=>2,'amount_to_vnd'=>null,'percentage'=>'25.0001']];
        $fee = (new PurchaseFeeCalculator)->calculate(2, $bands, self::METHOD);
        $this->assertSame('0.500000', $fee['exact_total_vnd']);
        $this->assertSame(1, $fee['gross_amount_vnd']);
        $this->assertSame([0,1], array_column($fee['tiers'], 'fee_vnd'));
    }
}
