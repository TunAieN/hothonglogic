<?php

namespace App\Services\Redis;

use App\Services\RateLimiting\LimiterUnavailable;
use Predis\Client;
use Throwable;

/** Dedicated standalone client. No persistent socket, cluster, failover or implicit retry. */
final class VerifiedConnection
{
    private ?Client $client = null;
    private int $evaluations = 0;
    private int $connections = 0;

    public function __construct(private readonly array $settings, private readonly bool $sessionStore = false) {}

    public function evaluate(string $script, array $keys, array $arguments): array
    {
        try {
            foreach (['host', 'port', 'username', 'password', 'namespace', 'epoch', 'run_id'] as $required) {
                if (! isset($this->settings[$required]) || $this->settings[$required] === '') {
                    throw new \RuntimeException('Unconfigured connection');
                }
            }
            $prefix = 'vto:'.$this->settings['namespace'].':';
            if (! preg_match('/\A[a-zA-Z0-9_-]{8,80}\z/D', $this->settings['namespace'])) {
                throw new \RuntimeException('Invalid namespace');
            }
            if ($this->client === null) $this->connections++;
            $this->client ??= new Client([
                'scheme' => 'tcp', 'host' => $this->settings['host'], 'port' => (int) $this->settings['port'],
                'username' => $this->settings['username'], 'password' => $this->settings['password'],
                // Fresh dedicated standalone sockets start in DB0; omit SELECT to keep ACL minimal.
                'timeout' => 0.5, 'read_write_timeout' => 1.0, 'persistent' => false,
            ], ['exceptions' => true]);
            // The server identity and readiness checks execute in the SAME script as the mutation.
            // Restart, missing sentinel, unknown outcomes and every transport/server failure reject.
            $guard = <<<'LUA'
local info = redis.call('INFO', 'server')
local run = string.match(info, 'run_id:([^\r\n]+)')
if run ~= ARGV[1] or redis.call('GET', KEYS[1]) ~= ARGV[2] then
    return redis.error_reply('VTO_NOT_READY')
end
LUA;
            $this->evaluations++;
            $result = $this->client->executeRaw([
                'EVAL', $guard."\n".$script, (string) (count($keys) + 1),
                $prefix.'ready', ...array_map(fn ($key) => $prefix.$key, $keys),
                $this->settings['run_id'], $this->settings['epoch'], ...$arguments,
            ]);
            if (! is_array($result)) throw new \RuntimeException('Invalid script response');
            return $result;
        } catch (Throwable $e) {
            // Do not log exception text: connection exceptions may include credentials/addresses.
            $this->client = null;
            throw $this->sessionStore
                ? new \App\Services\Sessions\SessionProtectionUnavailable('redis_operation_unconfirmed')
                : new LimiterUnavailable('redis_operation_unconfirmed');
        }
    }
}
