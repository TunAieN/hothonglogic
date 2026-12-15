<?php

namespace Tests\Unit;

use App\Services\RateLimiting\LimiterUnavailable;
use App\Services\RateLimiting\RedisAdmission;
use App\Services\Redis\VerifiedConnection;
use PHPUnit\Framework\TestCase;

/** Boundary tests only. These do not certify real Redis correctness or availability. */
final class RedisAdmissionBoundaryTest extends TestCase
{
    public function test_unconfigured_store_fails_closed_before_a_connection(): void
    {
        $this->expectException(LimiterUnavailable::class);
        (new RedisAdmission(new VerifiedConnection([])))->admit([['key' => 'a', 'limit' => 60, 'seconds' => 60]]);
    }

    public function test_duplicate_joint_budget_fails_closed(): void
    {
        $limit = ['key' => 'a', 'limit' => 60, 'seconds' => 60];
        $this->expectException(LimiterUnavailable::class);
        (new RedisAdmission(new VerifiedConnection([])))->admit([$limit, $limit]);
    }

    public function test_fractional_or_unbounded_policy_cannot_reach_redis(): void
    {
        $this->expectException(LimiterUnavailable::class);
        (new RedisAdmission(new VerifiedConnection([])))->admit([['key' => 'a', 'limit' => 1.5, 'seconds' => 60]]);
    }

    public function test_refund_requires_original_reservation_format(): void
    {
        $this->expectException(LimiterUnavailable::class);
        (new RedisAdmission(new VerifiedConnection([])))->finish([['key' => 'a', 'limit' => 60, 'seconds' => 60]], 'not-a-ticket', true);
    }
}
