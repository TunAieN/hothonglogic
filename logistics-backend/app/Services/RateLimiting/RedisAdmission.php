<?php

namespace App\Services\RateLimiting;

use App\Services\Redis\VerifiedConnection;

final class RedisAdmission implements Admission
{
    public function __construct(private readonly VerifiedConnection $connection) {}

    public function admit(array $limits, bool $refundable = false): array
    {
        $ticket = $refundable ? bin2hex(random_bytes(16)) : '';
        $r = $this->execute('admit', $limits, $ticket);
        if (count($r) !== 5) throw new LimiterUnavailable('redis_invalid_response');

        return ['allowed' => (bool) $r[0], 'limit' => (int) $r[1], 'remaining' => (int) $r[2],
            'retry_after' => (int) $r[3], 'reset' => (int) $r[4], 'ticket' => $ticket ?: null,
            'lock_wait_ms' => 0, 'contentions' => 0, 'commit_retries' => 0];
    }

    public function finish(array $limits, string $ticket, bool $refund = false): void
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/D', $ticket)) throw new LimiterUnavailable('invalid_ticket');
        $this->execute($refund ? 'refund' : 'settle', $limits, $ticket);
    }

    public function clear(array $limits): void
    {
        $this->execute('clear', $limits, '');
    }

    private function execute(string $operation, array $limits, string $ticket): array
    {
        if (count($limits) < 1 || count($limits) > 8) throw new LimiterUnavailable('invalid_limits');
        $keys = []; $spec = [];
        foreach ($limits as $limit) {
            if (! is_string($limit['key'] ?? null) || $limit['key'] === '' || strlen($limit['key']) > 1024
                || ! is_int($limit['limit'] ?? null) || $limit['limit'] < 1 || $limit['limit'] > 1000000
                || ! is_int($limit['seconds'] ?? null) || $limit['seconds'] < 1 || $limit['seconds'] > 86400) {
                throw new LimiterUnavailable('invalid_limits');
            }
            $field = hash('sha256', $limit['key']);
            $keys[] = $field;
            $spec[] = ['field' => $field, 'limit' => $limit['limit'], 'seconds' => $limit['seconds']];
        }
        if (count(array_unique($keys)) !== count($keys)) throw new LimiterUnavailable('duplicate_limits');

        return $this->connection->evaluate(file_get_contents(__DIR__.'/admission-v2.lua'), ['ledger'],
            [$operation, $ticket, json_encode($spec, JSON_THROW_ON_ERROR)]);
    }
}
