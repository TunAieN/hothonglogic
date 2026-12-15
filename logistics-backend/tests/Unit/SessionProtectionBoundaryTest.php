<?php

namespace Tests\Unit;

use App\Services\Sessions\SessionProtectionUnavailable;
use App\Services\Sessions\ProtectedSessionManager;
use App\Services\Sessions\RevocationFileHandler;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

/** Lifecycle wiring/fail-closed checks only; no claim of real Redis race acceptance. */
final class SessionProtectionBoundaryTest extends TestCase
{
    private function manager(string $driver = 'file'): ProtectedSessionManager
    {
        $app = new Container;
        $app->instance('config', new Repository([
            'session' => ['driver' => $driver, 'lifetime' => 120, 'files' => sys_get_temp_dir(), 'cookie' => 'vto_boundary'],
            'security_redis' => ['sessions' => []],
        ]));
        $app->instance('files', new Filesystem);
        return new ProtectedSessionManager($app);
    }

    public function test_file_persistence_is_wrapped_at_handler_boundary(): void
    {
        $store = $this->manager()->driver();
        $this->assertInstanceOf(RevocationFileHandler::class, $store->getHandler());
    }

    public function test_opt_in_cannot_silently_bypass_protection_with_another_driver(): void
    {
        $this->expectException(SessionProtectionUnavailable::class);
        $this->manager('array')->driver();
    }

    public function test_unconfigured_revocation_store_prevents_session_start(): void
    {
        $this->expectException(SessionProtectionUnavailable::class);
        $this->manager()->driver()->start();
    }

    public function test_anonymous_reset_cannot_grant_a_session_containing_authentication(): void
    {
        $handler = $this->manager()->driver()->getHandler();
        $this->expectException(SessionProtectionUnavailable::class);
        $handler->afterAnonymousReset(str_repeat('a', 40), ['_token' => str_repeat('b', 40), 'login_customer_guard' => 123]);
    }
}
