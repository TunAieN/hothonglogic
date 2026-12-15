<?php

namespace Tests\Unit;

use App\Services\Finance\FinancialMath;
use DomainException;
use PHPUnit\Framework\TestCase;

class FinancialMathTest extends TestCase
{
    public function test_required_partial_payment_and_final_residual_match_exactly(): void
    {
        $math = new FinancialMath;
        $remaining = ['goods' => 540000, 'purchase_fee' => 54000, 'shipping' => 150000];
        $first = $math->allocate(200000, $remaining);
        $this->assertSame(['goods' => 145161, 'purchase_fee' => 14516, 'shipping' => 40323], $first);
        foreach ($first as $key => $amount) {
            $remaining[$key] -= $amount;
        }
        $second = $math->allocate(200000, $remaining);
        foreach ($second as $key => $amount) {
            $remaining[$key] -= $amount;
        }
        $final = $math->allocate(344000, $remaining);
        foreach ($final as $key => $amount) {
            $this->assertSame(['goods' => 540000, 'purchase_fee' => 54000, 'shipping' => 150000][$key], $first[$key] + $second[$key] + $amount);
        }
    }

    public function test_rounding_ties_are_stable_independent_of_input_order(): void
    {
        $math = new FinancialMath;
        $this->assertSame(['b' => 0, 'a' => 1], $math->allocate(1, ['b' => 1, 'a' => 1]));
        $this->assertSame(['a' => 1, 'b' => 0], $math->allocate(1, ['a' => 1, 'b' => 1]));
        $this->assertSame(['zero' => 0], $math->allocate(0, ['zero' => 0]));
    }

    public function test_allocation_product_does_not_overflow_machine_integer(): void
    {
        $values = (new FinancialMath)->allocate(9999999999999, ['a' => 7000000000000, 'b' => 5000000000000]);
        $this->assertSame(9999999999999, array_sum($values));
        $this->assertLessThanOrEqual(7000000000000, $values['a']);
        $this->assertLessThanOrEqual(5000000000000, $values['b']);
    }

    public function test_locked_rate_does_not_reprice_at_tier_boundary(): void
    {
        $result = (new FinancialMath)->feeReduction(200000, '2.5000', 52500, 0, 0);
        $this->assertSame(5000, $result['reduction_vnd']);
        $this->assertSame(47500, $result['remaining_fee_vnd']);
        $this->assertSame(25000, (new FinancialMath)->feeReduction(1000000, '2.5000', 125000, 0, 0)['reduction_vnd']);
    }

    public function test_many_refunds_use_cumulative_rounding_and_discount_never_increases_cap(): void
    {
        $math = new FinancialMath;
        $previous = 0;
        foreach (range(1, 100) as $goods) {
            $r = $math->feeReduction($goods, '3.0000', 3, $previous, 0);
            $previous += $r['reduction_vnd'];
        }
        $this->assertSame(3, $previous);
        $this->assertSame(10000, $math->feeReduction(1000000, '2.5000', 125000, 0, 115000)['reduction_vnd']);
        $this->assertSame(0, $math->feeReduction(2000000, '2.5000', 125000, 10000, 115000)['reduction_vnd']);
    }

    public function test_required_cases_and_release_do_not_recreate_refund_or_debt(): void
    {
        $math = new FinancialMath;
        $this->assertSame(435000, $math->position(1695000, 1260000)['remaining_vnd']);
        $this->assertSame(235000, $math->position(1695000, 1460000)['remaining_vnd']);
        $this->assertSame(309000, $math->position(1695000, 2004000)['excess_vnd']);
        $settled = $math->position(1695000, 2004000, 309000);
        $this->assertSame(0, $settled['remaining_vnd']);
        $this->assertSame(0, $settled['excess_vnd']);
    }

    public function test_over_allocation_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        (new FinancialMath)->allocate(2, ['one' => 1]);
    }

    public function test_shared_charge_weights_are_not_an_unrelated_goods_value_cap(): void
    {
        $this->assertSame(['a'=>200,'b'=>400],(new FinancialMath)->proportion(600,['a'=>1,'b'=>2]));
    }
}
