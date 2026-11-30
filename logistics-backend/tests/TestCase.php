<?php

namespace Tests;

use App\Support\DatabaseSafetyGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = (string) config('database.default');
        DatabaseSafetyGuard::assertSafeTestDatabase(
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

        // Test writes are enabled only after the target has passed the same
        // allowlist used by the application bootstrap and destructive commands.
        config([
            'business.writes_enabled' => true,
            'business.financial_writes_enabled' => true,
        ]);
    }

    protected function assertApprovedMysqlTestConnection(): void
    {
        $this->assertSame('mysql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame(3311, (int) config('database.connections.mysql.port'));
        $this->assertSame('viettrung_qa_runner', config('database.connections.mysql.username'));
        $this->assertEmpty(config('database.connections.mysql.url'));

        // GitHub publishes the MySQL service's port 3306 on runner port 3311.
        $githubActions = getenv('GITHUB_ACTIONS') === 'true';
        $identity = DB::selectOne('SELECT CURRENT_USER() AS account, DATABASE() AS database_name, @@port AS server_port');
        $this->assertSame('logistics_system_test', $identity->database_name);
        $this->assertSame($githubActions ? 'viettrung_qa_runner@%' : 'viettrung_qa_runner@127.0.0.1', $identity->account);
        $this->assertSame($githubActions ? 3306 : 3311, (int) $identity->server_port);
    }
}
