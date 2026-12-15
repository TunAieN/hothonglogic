<?php

namespace App\Providers;

use App\Models\Order;
use App\Models\VipTier;
use App\Services\Customers\CustomerVipReadContext;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use App\Observers\OrderObserver;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\RateLimiting\Admission::class, fn () => new \App\Services\RateLimiting\RedisAdmission(
            new \App\Services\Redis\VerifiedConnection((array) config('security_redis.limiter')),
        ));
        $this->app->extend('session', fn ($manager, $app) => config('security_redis.session_protection')
            ? new \App\Services\Sessions\ProtectedSessionManager($app) : $manager);
        $this->app->extend(\Illuminate\Session\Middleware\StartSession::class, fn ($middleware, $app) => config('security_redis.session_protection')
            ? new \App\Http\Middleware\ProtectedStartSession($app->make(\Illuminate\Session\SessionManager::class), fn () => $app->make(\Illuminate\Contracts\Cache\Factory::class))
            : $middleware);
        // Preserve Laravel's middleware class contract (including existing test bindings).
        // The adapter delegates unchanged to Laravel unless the candidate is explicitly enabled.
        $this->app->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, fn ($app) => new \App\Http\Middleware\AtomicThrottleRequests(
            $app->make(\Illuminate\Cache\RateLimiter::class),
        ));
        $this->app->bind(\App\Services\RateLimiting\AtomicAdmission::class, fn () => new \App\Services\RateLimiting\AtomicAdmission(
            (string) config('rate_limiting.path'),
            json_encode([config('app.env'), config('rate_limiting.policy_version')], JSON_THROW_ON_ERROR),
            (int) config('rate_limiting.lock_timeout_ms'),
            (int) config('rate_limiting.max_keys_per_bucket'),
        ));
        $this->app->scoped(CustomerVipReadContext::class);
        $this->app->rebinding('request', function ($app): void {
            $app->forgetInstance(CustomerVipReadContext::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $invalidateVipReads = function (): void {
            if ($this->app->resolved(CustomerVipReadContext::class)) {
                $this->app->make(CustomerVipReadContext::class)->invalidate();
            }
        };
        VipTier::saved($invalidateVipReads);
        VipTier::deleted($invalidateVipReads);
        Event::listen(TransactionCommitted::class, $invalidateVipReads);
        Event::listen(TransactionRolledBack::class, $invalidateVipReads);

        Order::observe(OrderObserver::class);
        \App\Models\CnPackage::observe(\App\Observers\WarehouseSupportObserver::class);
        \App\Models\VnPackage::observe(\App\Observers\WarehouseSupportObserver::class);
        \App\Models\VnBatchReceipt::observe(\App\Observers\WarehouseSupportObserver::class);
        $connection = (string) config('database.default');
        $database = config("database.connections.{$connection}.database");
        $expectedDatabase = config('database.test_database_name');
        $host = config("database.connections.{$connection}.host");
        $port = config("database.connections.{$connection}.port");
        $expectedHost = config('database.test_database_host');
        $expectedPort = config('database.test_database_port');
        $username = config("database.connections.{$connection}.username");
        $expectedUsername = config('database.test_database_username');

        // APP_ENV=testing alone is not proof that a database target is safe. Composer
        // package discovery may legitimately boot Laravel with that environment, but
        // it neither needs nor opens a database connection. The PHPUnit process is the
        // boundary at which every test bootstrap must validate its configured target.
        if ($this->app->runningUnitTests() && defined('PHPUNIT_COMPOSER_INSTALL')) {
            DatabaseSafetyGuard::assertSafeTestDatabase(
                $connection,
                $database,
                $expectedDatabase,
                $host,
                $port,
                $expectedHost,
                $expectedPort,
                $username,
                $expectedUsername,
            );
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            $command = strtok($event->command, ' ') ?: $event->command;
            $connection = (string) config('database.default');
            DatabaseSafetyGuard::assertDestructiveCommandAllowed(
                $command,
                $connection,
                config("database.connections.{$connection}.database"),
                config('database.test_database_name'),
                config("database.connections.{$connection}.host"),
                config("database.connections.{$connection}.port"),
                config('database.test_database_host'),
                config('database.test_database_port'),
                config("database.connections.{$connection}.username"),
                config('database.test_database_username'),
            );
        });
    }
}
