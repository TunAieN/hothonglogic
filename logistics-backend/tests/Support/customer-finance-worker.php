<?php

// Independent CLI process: never an HTTP entry point or an operating database worker.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
putenv('APP_ENV=testing');
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    $connection = Illuminate\Support\Facades\DB::connection();
    App\Support\DatabaseSafetyGuard::assertSafeTestDatabase(
        config('database.default'), $connection->getDatabaseName(), config('database.test_database_name'),
        $connection->getConfig('host'), $connection->getConfig('port'), config('database.test_database_host'),
        config('database.test_database_port'), $connection->getConfig('username'), config('database.test_database_username'),
    );
    $identity = $connection->selectOne('SELECT DATABASE() db,@@port port,CURRENT_USER() account');
    if ($identity->db !== 'logistics_system_test' || (int) $identity->port !== 3311 || $identity->account !== 'viettrung_qa_runner@127.0.0.1') throw new RuntimeException('Physical QA gate failed');
    $directory = realpath($argv[1]);
    $allowed = realpath(storage_path('framework/testing'));
    if (! $directory || ! $allowed || ! str_starts_with($directory, $allowed.DIRECTORY_SEPARATOR) || ! str_starts_with(basename($directory), 'customer-finance-')) throw new RuntimeException('Worker directory is not owned QA storage');
    $index = (int) $argv[2];$eventId = (int) $argv[3];
    $settings = json_decode(file_get_contents($directory.'/config.json'), true, 512, JSON_THROW_ON_ERROR);
    if (! in_array($eventId, $settings['event_ids'], true)) throw new RuntimeException('Event ownership mismatch');
    $event = App\Models\SepayWebhookEvent::findOrFail($eventId);
    if (($event->payload['fixture'] ?? null) !== 'mysql-concurrency') throw new RuntimeException('Not a concurrency fixture');
    config(['sepay.verified_accounts' => $settings['verified_accounts'], 'business.writes_enabled' => true, 'business.financial_writes_enabled' => true]);
    Illuminate\Support\Facades\Http::preventStrayRequests();
    file_put_contents($directory.'/'.$index.'.ready', 'ready');
    $deadline = microtime(true) + 20;
    while (! is_file($directory.'/release')) { if (microtime(true) > $deadline) throw new RuntimeException('Barrier timed out'); usleep(1000); }
    $started = microtime(true);
    app(App\Services\Payments\SepayWebhookService::class)->processEvent($eventId, true);
    echo json_encode(['started' => $started, 'finished' => microtime(true)], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage());exit(1);
}
