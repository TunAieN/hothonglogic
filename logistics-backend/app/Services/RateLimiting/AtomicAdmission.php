<?php

namespace App\Services\RateLimiting;

use Closure;

/** File-driver-independent admission. Never use these keys through Laravel RateLimiter. */
final class AtomicAdmission implements Admission
{
    private int $contentions = 0;
    private int $commitRetries = 0;
    public function __construct(
        private readonly string $root,
        private readonly string $namespace,
        private readonly int $timeoutMs = 1000,
        private readonly int $maxKeysPerBucket = 256,
        private readonly ?Closure $clock = null,
    ) {}

    /** All requested keys are locked in digest order; no resolver/controller runs under a lock. */
    public function admit(array $limits, bool $refundable = false): array
    {
        $retryBefore = $this->commitRetries;
        return $this->locked($limits, function (array $entries, float $waitMs, int $contentions) use ($refundable, $retryBefore): array {
            $now = $this->now();$states = [];$blocked = null;
            foreach ($entries as $hash => $entry) {
                $state = $this->read($entry['path'], $entry['seconds'], $now);
                $states[$hash] = $state;
                if ($state['used'] >= $entry['limit'] && ($blocked === null || $state['expires'] > $blocked['expires'])) {
                    $blocked = ['limit' => $entry['limit'], 'expires' => $state['expires']];
                }
            }
            if ($blocked !== null) {
                return ['allowed' => false, 'limit' => $blocked['limit'], 'remaining' => 0, 'retry_after' => max(1, $blocked['expires'] - $now), 'reset' => $blocked['expires'], 'lock_wait_ms' => $waitMs, 'contentions' => $contentions];
            }
            $ticket = $refundable ? bin2hex(random_bytes(16)) : null;$remaining = PHP_INT_MAX;$selectedLimit = 0;$reset = 0;
            foreach ($entries as $hash => $entry) {
                $state = $states[$hash];$state['used']++;
                if ($ticket !== null) $state['pending'][$ticket] = true;
                $this->write($entry['path'], $state);
                if ($entry['limit'] - $state['used'] < $remaining) {
                    $remaining = $entry['limit'] - $state['used'];$selectedLimit = $entry['limit'];$reset = $state['expires'];
                }
            }
            // A crash/failed multi-key commit can consume reservations, never admit extra requests.
            return ['allowed' => true, 'limit' => $selectedLimit, 'remaining' => $remaining, 'retry_after' => 0, 'reset' => $reset, 'ticket' => $ticket, 'lock_wait_ms' => $waitMs, 'contentions' => $contentions, 'commit_retries' => $this->commitRetries - $retryBefore];
        });
    }

    /** Refund only this exact in-flight login reservation, at most once, in its original window. */
    public function finish(array $limits, string $ticket, bool $refund = false): void
    {
        $this->locked($limits, function (array $entries) use ($ticket, $refund): void {
            foreach ($entries as $entry) {
                $state = $this->read($entry['path'], $entry['seconds'], $this->now());
                if (! isset($state['pending'][$ticket])) continue;
                unset($state['pending'][$ticket]);
                if ($refund) $state['used']--;
                $this->write($entry['path'], $state);
            }
        });
    }

    /** Explicit success reset, using the same locks. Does not remove lock/state files. */
    public function clear(array $limits): void
    {
        $this->locked($limits, function (array $entries): void {
            foreach ($entries as $entry) {
                $state = $this->read($entry['path'], $entry['seconds'], $this->now());
                $state['used'] = 0;$state['pending'] = [];$state['expires'] = $this->now();
                $this->write($entry['path'], $state);
            }
        });
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    private function locked(array $limits, Closure $work): mixed
    {
        if (! $limits || count($limits) > 8 || $this->timeoutMs < 1 || $this->maxKeysPerBucket < 1) throw new LimiterUnavailable('invalid_configuration');
        $entries = [];
        foreach ($limits as $limit) {
            if (! is_string($limit['key'] ?? null) || ! is_int($limit['limit'] ?? null) || $limit['limit'] < 1 || ! is_int($limit['seconds'] ?? null) || $limit['seconds'] < 1) throw new LimiterUnavailable('invalid_configuration');
            $hash = hash('sha256', $this->namespace."\0".$limit['key']);
            if (isset($entries[$hash])) throw new LimiterUnavailable('duplicate_quota_key');
            $entries[$hash] = $limit + ['path' => $this->root.'/'.substr($hash, 0, 2).'/'.$hash.'.json'];
        }
        ksort($entries);$handles = [];$started = hrtime(true);$beforeContentions = $this->contentions;$deadline = $started + $this->timeoutMs * 1000000;
        try {
            foreach ($entries as $entry) {
                $lockPath = substr($entry['path'], 0, -5).'.lock';
                $this->register($lockPath, $deadline);
                $handle = @fopen($lockPath, 'r+b');
                if ($handle === false) throw new LimiterUnavailable('lock_open_failed');
                $handles[] = $handle;$this->acquire($handle, $deadline);
            }
            return $work($entries, (hrtime(true) - $started) / 1e6, $this->contentions - $beforeContentions);
        } finally {
            foreach (array_reverse($handles) as $handle) { @flock($handle, LOCK_UN);fclose($handle); }
            // Yield after releasing handles: a tight worker loop must not starve waiting threads.
            if ($handles) usleep(4000);
        }
    }

    private function register(string $path, int $deadline): void
    {
        clearstatcache(true, $path);
        if (is_file($path)) return;
        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) throw new LimiterUnavailable('directory_unavailable');
        // Only NEW key registration uses a bucket mutex. Existing admissions never share it.
        $registry = @fopen($directory.'/.registry.lock', 'c+b');
        if ($registry === false) throw new LimiterUnavailable('registry_unavailable');
        try {
            $this->acquire($registry, $deadline);clearstatcache(true, $path);
            if (is_file($path)) return;
            $files = glob($directory.'/*.lock');
            if ($files === false || count(array_filter($files, fn ($file) => basename($file) !== '.registry.lock')) >= $this->maxKeysPerBucket) throw new LimiterUnavailable('key_capacity_exhausted');
            $handle = @fopen($path, 'x+b');
            if ($handle === false) throw new LimiterUnavailable('key_registration_failed');
            fclose($handle);
        } finally { @flock($registry, LOCK_UN);fclose($registry); }
    }

    private function acquire($handle, int $deadline): void
    {
        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) return;
            $this->contentions++;
            if (hrtime(true) >= $deadline) throw new LimiterUnavailable('lock_timeout');
            usleep(random_int(1000, 3000));
        } while (true);
    }

    private function read(string $path, int $seconds, int $now): array
    {
        clearstatcache(true, $path);
        if (! file_exists($path)) return ['v' => 1, 'used' => 0, 'expires' => $now + $seconds, 'seconds' => $seconds, 'pending' => []];
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new LimiterUnavailable('state_read_failed');
        try { $raw = stream_get_contents($handle, 65537); } finally { fclose($handle); }
        $state = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true) : null;
        if (! is_array($state) || ($state['v'] ?? null) !== 1 || ! is_int($state['used'] ?? null) || $state['used'] < 0 || ! is_int($state['expires'] ?? null) || ($state['seconds'] ?? null) !== $seconds || ! is_array($state['pending'] ?? null) || count($state['pending']) > $state['used']) throw new LimiterUnavailable('state_corrupt');
        foreach ($state['pending'] as $ticket => $value) if (! preg_match('/^[a-f0-9]{32}$/', $ticket) || $value !== true) throw new LimiterUnavailable('state_corrupt');
        if ($now >= $state['expires']) return ['v' => 1, 'used' => 0, 'expires' => $now + $seconds, 'seconds' => $seconds, 'pending' => []];
        return $state;
    }

    private function write(string $path, array $state): void
    {
        $raw = json_encode($state, JSON_THROW_ON_ERROR);
        if (strlen($raw) > 65536) throw new LimiterUnavailable('state_capacity_exhausted');
        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';$handle = @fopen($temporary, 'x+b');
        if ($handle === false) throw new LimiterUnavailable('state_write_failed');
        try {
            if (@fwrite($handle, $raw) !== strlen($raw) || ! @fflush($handle) || ! @fsync($handle)) throw new LimiterUnavailable('state_write_failed');
        } catch (\Throwable $error) { fclose($handle);@unlink($temporary);throw $error; }
        fclose($handle);
        // Windows AV/indexers may briefly hold the destination without FILE_SHARE_DELETE.
        // Keep the quota lock; never unlink the existing state or admit before a successful rename.
        $deadline = hrtime(true) + min(250, $this->timeoutMs) * 1000000;
        do {
            if (@rename($temporary, $path)) return;
            $this->commitRetries++;
            if (hrtime(true) >= $deadline) { @unlink($temporary);throw new LimiterUnavailable('state_commit_failed'); }
            usleep(5000);
        } while (true);
    }
}
