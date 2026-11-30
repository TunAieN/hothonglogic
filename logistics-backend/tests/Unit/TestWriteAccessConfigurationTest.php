<?php

namespace Tests\Unit;

use App\Support\BusinessWriteGuard;
use LogicException;
use Tests\TestCase;

class TestWriteAccessConfigurationTest extends TestCase
{
    public function test_the_verified_test_harness_enables_business_and_financial_writes(): void
    {
        BusinessWriteGuard::assertEnabled('test.verified-business-write');
        BusinessWriteGuard::assertFinancialEnabled('test.verified-financial-write');

        $this->addToAssertionCount(2);
    }

    public function test_testing_environment_always_rechecks_the_approved_database_target(): void
    {
        $this->app->detectEnvironment(fn () => 'testing');
        $this->configureApprovedMysqlTarget();
        config(['database.connections.mysql.port' => 3310]);

        $this->expectException(LogicException::class);
        BusinessWriteGuard::assertEnabled('test.testing-server-target');
    }

    /**
     * @dataProvider unsafeTargets
     */
    public function test_changing_the_database_after_bootstrap_relocks_test_writes(
        int $port,
        string $database,
    ): void {
        $this->configureApprovedMysqlTarget();
        config([
            'database.connections.mysql.port' => $port,
            'database.connections.mysql.database' => $database,
        ]);

        $this->expectException(LogicException::class);
        BusinessWriteGuard::assertEnabled('test.changed-database-target');
    }

    private function configureApprovedMysqlTarget(): void
    {
        // The guard reads configuration only. No database connection is opened.
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'logistics_system_test',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 3311,
            'database.connections.mysql.username' => 'viettrung_qa_runner',
            'database.test_database_name' => 'logistics_system_test',
            'database.test_database_host' => '127.0.0.1',
            'database.test_database_port' => 3311,
            'database.test_database_username' => 'viettrung_qa_runner',
        ]);
        BusinessWriteGuard::assertEnabled('test.approved-database-target');
    }

    public static function unsafeTargets(): array
    {
        return [
            'production 3310' => [3310, 'logistics_system'],
            'Laragon 3306' => [3306, 'logistics_system_test'],
        ];
    }
}
