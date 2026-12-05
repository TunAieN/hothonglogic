<?php

use App\Support\DatabaseSafetyGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.qa.php',
    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3311',
    'DB_DATABASE' => 'logistics_system_test', 'DB_USERNAME' => 'viettrung_qa_runner',
    'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1',
    'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner'] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'),
    config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'),
    config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
$identity = DB::selectOne('SELECT DATABASE() db, @@port port, CURRENT_USER() account');
if ($identity->db !== 'logistics_system_test' || (int) $identity->port !== 3311 || $identity->account !== 'viettrung_qa_runner@127.0.0.1') {
    throw new LogicException('QA database identity mismatch.');
}
$result = Artisan::call('migrate', ['--path' => 'database/migrations/2026_12_03_000084_create_exchange_rate_sync_tables.php', '--force' => true]);
echo Artisan::output();
exit($result);
