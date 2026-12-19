<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use DomainException;

/** Integer-only policy arithmetic. No provider, database or current tariff lookup. */
final class FinancialMath
{
    /** @return array<string|int, int> Stable largest-remainder allocation. */
    public function allocate(int $amount, array $remaining): array
    {
        return $this->distribute($amount, $remaining, true);
    }

    /** Split a stored shared charge by weights; weights are a basis, not a cap. */
    public function proportion(int $amount, array $weights): array
    {
        return $this->distribute($amount, $weights, false);
    }

    private function distribute(int $amount, array $remaining, bool $bounded): array
    {
        if ($amount < 0 || collect($remaining)->contains(fn ($v) => ! is_int($v) || $v < 0)) {
            throw new DomainException('Phân bổ yêu cầu số nguyên VND không âm.');
        }
        $total = BigInteger::zero();
        foreach ($remaining as $value) {
            $total = $total->plus($value);
        }
        if (($bounded && $total->isLessThan($amount)) || ($amount > 0 && $total->isZero())) {
            throw new DomainException('Không phân bổ vượt nghĩa vụ còn lại.');
        }
        $result = array_fill_keys(array_keys($remaining), 0);
        if ($amount === 0) {
            return $result;
        }
        $remainders = [];
        $assigned = 0;
        foreach ($remaining as $key => $weight) {
            [$quotient, $remainder] = BigInteger::of($amount)->multipliedBy($weight)->quotientAndRemainder($total);
            $result[$key] = $quotient->toInt();
            $assigned += $result[$key];
            $remainders[] = ['key' => $key, 'remainder' => $remainder];
        }
        usort($remainders, fn ($a, $b) => $b['remainder']->compareTo($a['remainder']) ?: strcmp((string) $a['key'], (string) $b['key']));
        foreach (array_slice($remainders, 0, $amount - $assigned) as $entry) {
            $result[$entry['key']]++;
        }

        return $result;
    }

    public function feeReduction(int $cumulativeEligibleGoods, string $lockedRate, int $originalFee, int $previousPolicyReductions, int $otherReductions, ?array $lockedSnapshot = null): array
    {
        foreach ([$cumulativeEligibleGoods, $originalFee, $previousPolicyReductions, $otherReductions] as $value) {
            if ($value < 0) {
                throw new DomainException('Cơ sở giảm phí không được âm.');
            }
        }
        $progressive = ($lockedSnapshot['calculation_method'] ?? '') === 'progressive_tier';
        if (! $progressive && (! preg_match('/\A\d+(?:\.\d{1,4})?\z/D', $lockedRate) || BigDecimal::of($lockedRate)->isGreaterThan(100))) {
            throw new DomainException('Tỷ lệ phí đã khóa không hợp lệ.');
        }
        if ($previousPolicyReductions + $otherReductions > $originalFee) {
            throw new DomainException('Lịch sử giảm phí vượt phí gốc, cần đối soát.');
        }
        // Remove the marginal slices from the top of the locked order, once cumulatively.
        $target = $progressive
            ? $originalFee - (new \App\Services\Fees\PurchaseFeeCalculator)->lockedProgressive(
                $lockedSnapshot['base_amount_vnd'] - $cumulativeEligibleGoods, $lockedSnapshot)
            : BigDecimal::of($cumulativeEligibleGoods)->multipliedBy($lockedRate)->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt();
        $available = $originalFee - $previousPolicyReductions - $otherReductions;
        $delta = min($available, max(0, $target - $previousPolicyReductions));

        return ['cumulative_target_vnd' => $target, 'previous_policy_reductions_vnd' => $previousPolicyReductions,
            'other_reductions_vnd' => $otherReductions, 'reduction_vnd' => $delta, 'remaining_fee_vnd' => $available - $delta,
            'locked_rate' => $progressive ? null : $lockedRate, 'rounding' => 'HALF_UP', 'method' => $progressive ? 'progressive_locked_difference' : 'cumulative_locked_rate'];
    }

    public function position(int $obligation, int $settled, int $released = 0): array
    {
        if (min($obligation, $settled, $released) < 0 || $released > $settled) {
            throw new DomainException('Vị thế tài chính không hợp lệ.');
        }
        $netSettled = $settled - $released;

        return ['obligation_vnd' => $obligation, 'net_settled_vnd' => $netSettled,
            'applied_vnd' => min($obligation, $netSettled), 'remaining_vnd' => max(0, $obligation - $netSettled),
            'excess_vnd' => max(0, $netSettled - $obligation)];
    }
}
