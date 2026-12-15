<?php

namespace App\Services\Sessions;

use App\Services\Redis\VerifiedConnection;
use SessionHandlerInterface;

/** File persistence remains unchanged; a separate durable allowlist gates its contents. */
final class RevocationFileHandler implements SessionHandlerInterface
{
    private ?string $source = null;
    private ?string $fresh = null;
    private bool $rejectedExistingSession = false;

    public function __construct(private readonly SessionHandlerInterface $files, private readonly VerifiedConnection $connection, private readonly int $lifetimeSeconds = 7200) {}

    /** Only a controller that has just verified credentials/password may establish a new lineage. */
    public function afterCredentials(string $id): void
    {
        $this->fresh = $this->digest($id);
    }

    /** Only a flushed, newly generated session with a fresh CSRF token can start anonymously. */
    public function afterAnonymousReset(string $id, array $attributes): void
    {
        if (array_keys($attributes) !== ['_token'] || ! is_string($attributes['_token']) || strlen($attributes['_token']) !== 40) {
            throw new SessionProtectionUnavailable('anonymous_reset_not_empty');
        }
        $this->fresh = $this->digest($id);
    }

    public function needsAnonymousRotation(): bool
    {
        return $this->rejectedExistingSession;
    }

    /** Recheck at the authorization boundary, after a possibly delayed session read. */
    public function isCurrent(string $id): bool
    {
        return $this->operation('read', $this->digest($id))[0] === 1;
    }

    public function open(string $path, string $name): bool { return $this->files->open($path, $name); }
    public function close(): bool { return $this->files->close(); }
    public function gc(int $max_lifetime): int|false { return $this->files->gc($max_lifetime); }

    public function read(string $id): string|false
    {
        // Reset request-local lineage when Laravel starts the store again (long-lived test workers).
        $this->source = $this->digest($id);
        $this->fresh = null;
        $this->rejectedExistingSession = false;
        $data = $this->files->read($id);
        $r = $this->operation('read', $this->source, '', $data !== '' && $data !== false);
        $this->rejectedExistingSession = ($r[1] ?? 0) === 1;
        return $r[0] === 1 ? $data : '';
    }

    public function write(string $id, string $data): bool
    {
        $target = $this->digest($id);
        $r = $this->operation('write', $target, $this->source ?? '', false, $this->fresh === $target);
        // A late writer is discarded. Even if logout occurs immediately after this check,
        // a resulting stale file cannot authenticate: read() requires an active registry entry.
        if ($r[0] !== 1) return true;
        return $this->files->write($id, $data);
    }

    public function destroy(string $id): bool
    {
        // Revoke BEFORE deleting. Failure aborts logout; never report successful revocation.
        $this->operation('revoke', $this->digest($id));
        return $this->files->destroy($id);
    }

    private function digest(string $id): string
    {
        if (! preg_match('/\A[a-zA-Z0-9]{40}\z/D', $id)) throw new \RuntimeException('Invalid session identifier.');
        return hash('sha256', $id);
    }

    private function operation(string $op, string $target, string $source = '', bool $hasFile = false, bool $fresh = false): array
    {
        return $this->connection->evaluate(file_get_contents(__DIR__.'/revocation-v2.lua'), ['registry'],
            [$op, $target, $source, $hasFile ? '1' : '0', $fresh ? '1' : '0', (string) $this->lifetimeSeconds]);
    }
}
