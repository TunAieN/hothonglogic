<?php

use App\Support\DatabaseSafetyGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

// Applies only this module's additive migration to the allowlisted QA database.
require __DIR__.'/../vendor/autoload.php';
foreach ([
    'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.qa.php',
    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3311',
    'DB_DATABASE' => 'logistics_system_test', 'DB_USERNAME' => 'viettrung_qa_runner',
    'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1',
    'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner',
] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
$connection = config('database.default');
DatabaseSafetyGuard::assertSafeTestDatabase(
    $connection, config("database.connections.$connection.database"), config('database.test_database_name'),
    config("database.connections.$connection.host"), config("database.connections.$connection.port"),
    config('database.test_database_host'), config('database.test_database_port'),
    config("database.connections.$connection.username"), config('database.test_database_username'),
);
if ($connection !== 'mysql' || config('database.connections.mysql.database') !== 'logistics_system_test') {
    throw new LogicException('Expected the isolated MySQL QA database.');
}
$result = Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_02_000072_create_support_center.php', 'database/migrations/2026_12_02_000073_complete_support_center_links.php', 'database/migrations/2026_12_04_000085_complete_support_wallet_settlements.php', 'database/migrations/2026_12_04_000086_extend_support_item_discrepancies.php'], '--force' => true]);
echo Artisan::output();
exit($result);
