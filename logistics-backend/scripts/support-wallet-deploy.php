<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Use the approved deployment account for this process only. Never cache it.
config(['database.connections.mysql.username' => getenv('SUPPORT_DEPLOY_USER'), 'database.connections.mysql.password' => getenv('SUPPORT_DEPLOY_PASSWORD')]);
DB::purge('mysql');
$identity = DB::selectOne('SELECT DATABASE() db, @@port port, @@server_uuid uuid, CURRENT_USER() account');
if ($identity->db !== 'logistics_system' || (int) $identity->port !== 3310 || $identity->uuid !== '38314517-e061-11f1-9329-b44506abce66' || ! str_starts_with($identity->account, 'viettrung_migrator@')) {
    throw new LogicException('Production deployment identity mismatch');
}
$root = dirname(__DIR__, 2).'/.codex-artifacts/support-center-20261204';
$manifest = json_decode(file_get_contents($root.'/verified-backup.json'), true, flags: JSON_THROW_ON_ERROR);
if (($manifest['restore_verified'] ?? false) !== true || strtoupper(hash_file('sha256', $manifest['backup'])) !== $manifest['sha256']) {
    throw new LogicException('A verified and intact backup is required');
}
$inspection = in_array('--item-inspection', $argv, true);
$suffix = $inspection ? '-inspection' : '';
$path = $inspection ? 'database/migrations/2026_12_04_000086_extend_support_item_discrepancies.php' : 'database/migrations/2026_12_04_000085_complete_support_wallet_settlements.php';
$migration = basename($path, '.php');
foreach (['2026_12_02_000072_create_support_center', '2026_12_02_000073_complete_support_center_links'] as $prerequisite) {
    if (! DB::table('migrations')->where('migration', $prerequisite)->exists()) {
        throw new LogicException('Missing prerequisite: '.$prerequisite);
    }
}
if (! in_array('--apply', $argv, true)) {
    Artisan::call('migrate', ['--path' => $path, '--pretend' => true, '--force' => true]);
    file_put_contents(dirname(__DIR__, 2).'/docs/support-center-20261204/migration'.$suffix.'-preview.txt', Artisan::output());
    echo Artisan::output();
    exit;
}
if (DB::table('migrations')->where('migration', $migration)->exists()) {
    echo 'Migration already applied; no action.'.PHP_EOL;
    exit;
}
if ($inspection && (! DB::table('migrations')->where('migration', '2026_12_04_000085_complete_support_wallet_settlements')->exists() || Schema::hasColumn('vn_package_items', 'damaged_quantity'))) {
    throw new LogicException('Inspection migration prerequisites or partial schema mismatch');
}
if (! $inspection && (Schema::hasTable('case_work_items') || Schema::hasTable('case_resolutions') || Schema::hasColumn('refund_requests', 'settlement_method'))) {
    throw new LogicException('Partial schema detected; inspect before continuing');
}
$columns = $before = [];
$fingerprint = function (string $table, array $fields): array {
    $rows = DB::table($table)->select($fields)->get()->map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->all();
    sort($rows, SORT_STRING);

    return ['rows' => count($rows), 'sha256' => hash('sha256', implode("\n", $rows))];
};
// Hash every pre-existing column, including financial history and role grants.
foreach (DB::select('SHOW TABLES') as $record) {
    $table = array_values((array) $record)[0];
    if ($table === 'migrations') {
        continue;
    }
    $columns[$table] = Schema::getColumnListing($table);
    $before[$table] = $fingerprint($table, $columns[$table]);
}
file_put_contents($root.'/production-before'.$suffix.'.json', json_encode(['identity' => $identity, 'columns' => $columns, 'fingerprints' => $before], JSON_PRETTY_PRINT));
DB::statement('SET SESSION lock_wait_timeout=15');
$exit = Artisan::call('migrate', ['--path' => $path, '--force' => true]);
echo Artisan::output();
if ($exit !== 0) {
    throw new RuntimeException('Migration failed; retain backup and inspect additive schema');
}
$after = $changed = [];
foreach ($columns as $table => $fields) {
    $after[$table] = $fingerprint($table, $fields);
    if ($after[$table] !== $before[$table]) {
        $changed[] = $table;
    }
}
$result = ['identity' => $identity, 'migration' => $migration, 'backup_sha256' => $manifest['sha256'], 'preexisting_tables_verified' => count($before), 'changed_preexisting_tables' => $changed,
    'new_table_counts' => ['case_work_items' => DB::table('case_work_items')->count(), 'case_resolutions' => DB::table('case_resolutions')->count()],
    'executed_at' => gmdate('c'), 'before' => $before, 'after' => $after];
file_put_contents($root.'/production-deployment'.$suffix.'.json', json_encode($result, JSON_PRETTY_PRINT));
file_put_contents(dirname(__DIR__, 2).'/docs/support-center-20261204/deployment'.$suffix.'-result.json', json_encode($result, JSON_PRETTY_PRINT));
if ($changed) {
    throw new RuntimeException('Pre-existing data changed during the deployment; review fingerprints. No automatic rollback performed.');
}
echo 'Verified all '.count($before).' existing tables unchanged; no financial DML executed.'.PHP_EOL;
