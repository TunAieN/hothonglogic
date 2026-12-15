<?php

namespace Tests\Unit;

use App\Services\RateLimiting\AtomicAdmission;
use App\Services\RateLimiting\LimiterUnavailable;
use PHPUnit\Framework\TestCase;

class AtomicAdmissionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/viettrung-limiter-test-'.bin2hex(random_bytes(10));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($this->directory);
    }

    private function limits(string $key = 'actor', int $limit = 60): array
    {
        return [['key' => $key, 'limit' => $limit, 'seconds' => 60]];
    }

    private function file(string $key, string $extension): string
    {
        $hash = hash('sha256', "test\0".$key);
        return $this->directory.'/'.substr($hash, 0, 2).'/'.$hash.'.'.$extension;
    }

    public function test_exact_fixed_window_and_retry_without_sliding_expiry(): void
    {
        $now = 1000;$service = new AtomicAdmission($this->directory, 'test', clock: function () use (&$now) { return $now; });
        for ($i = 0; $i < 60; $i++) $this->assertTrue($service->admit($this->limits())['allowed']);
        $now += 20;$denied = $service->admit($this->limits());
        $this->assertFalse($denied['allowed']);$this->assertSame(40, $denied['retry_after']);$this->assertSame(1060, $denied['reset']);
        $now = 1060;$fresh = $service->admit($this->limits());$this->assertTrue($fresh['allowed']);$this->assertSame(59, $fresh['remaining']);$this->assertSame(1120, $fresh['reset']);
    }

    public function test_rejected_multi_key_admission_does_not_charge_other_keys(): void
    {
        $service = new AtomicAdmission($this->directory, 'test');$service->admit($this->limits('full', 1));
        $this->assertFalse($service->admit([...$this->limits('empty', 1), ...$this->limits('full', 1)])['allowed']);
        $this->assertTrue($service->admit($this->limits('empty', 1))['allowed']);
    }

    public function test_corrupt_expired_record_never_becomes_a_fresh_budget(): void
    {
        $service = new AtomicAdmission($this->directory, 'test');$service->admit($this->limits());
        file_put_contents($this->file('actor', 'json'), '{"expires":1,"used":"broken"}');
        $this->expectException(LimiterUnavailable::class);$this->expectExceptionMessage('Rate limiter unavailable.');$service->admit($this->limits());
    }

    public function test_lock_timeout_is_bounded_and_other_keys_are_not_globally_locked(): void
    {
        $service = new AtomicAdmission($this->directory, 'test', 40);$service->admit($this->limits());
        $handle = fopen($this->file('actor', 'lock'), 'r+b');flock($handle, LOCK_EX);
        try {
            $this->assertTrue($service->admit($this->limits('other'))['allowed']);$started = hrtime(true);
            try { $service->admit($this->limits());$this->fail('Must not fail open'); } catch (LimiterUnavailable $error) { $this->assertSame('lock_timeout', $error->reason); }
            $this->assertLessThan(250, (hrtime(true) - $started) / 1e6);
        } finally { flock($handle, LOCK_UN);fclose($handle); }
        $this->assertTrue($service->admit($this->limits())['allowed']);
    }

    public function test_storage_failure_does_not_allow_requests(): void
    {
        file_put_contents($this->directory.'/file', 'not a directory');$service = new AtomicAdmission($this->directory.'/file', 'test');
        $this->expectException(LimiterUnavailable::class);$service->admit($this->limits());
    }

    public function test_login_reservations_refund_once_clear_and_do_not_refund_a_new_window(): void
    {
        $now = 1000;$service = new AtomicAdmission($this->directory, 'test', clock: function () use (&$now) { return $now; });$limits = $this->limits('login', 5);
        $reservation = $service->admit($limits, true);$service->finish($limits, $reservation['ticket'], true);$service->finish($limits, $reservation['ticket'], true);
        $this->assertSame(4, $service->admit($limits)['remaining']);
        $old = $service->admit($limits, true);$now = 1060;$this->assertSame(4, $service->admit($limits)['remaining']);$service->finish($limits, $old['ticket'], true);
        $this->assertSame(3, $service->admit($limits)['remaining']);$now = 1070;$service->clear($limits);$this->assertSame(4, $service->admit($limits)['remaining']);$this->assertSame(1130, $service->admit($limits)['reset']);
    }

    public function test_namespace_and_guard_keys_do_not_collide(): void
    {
        $one = new AtomicAdmission($this->directory, 'test');$two = new AtomicAdmission($this->directory, 'other-environment');
        foreach (['actor:api:1', 'actor:customer:1', 'ip:1', 'route:1'] as $key) $this->assertTrue($one->admit($this->limits($key, 1))['allowed']);
        $this->assertFalse($one->admit($this->limits('actor:api:1', 1))['allowed']);$this->assertTrue($two->admit($this->limits('actor:api:1', 1))['allowed']);
    }

    public function test_stable_lock_growth_is_bounded_and_existing_key_still_works(): void
    {
        $service = new AtomicAdmission($this->directory, 'test', maxKeysPerBucket: 1);$first = 'first';$prefix = substr(hash('sha256', "test\0".$first), 0, 2);
        for ($i = 0; ; $i++) if (substr(hash('sha256', "test\0second".$i), 0, 2) === $prefix) break;
        $service->admit($this->limits($first));
        try { $service->admit($this->limits('second'.$i));$this->fail('Capacity must fail closed'); } catch (LimiterUnavailable $error) { $this->assertSame('key_capacity_exhausted', $error->reason); }
        $this->assertTrue($service->admit($this->limits($first))['allowed']);$this->assertFileExists($this->file($first, 'lock'));
    }
}
