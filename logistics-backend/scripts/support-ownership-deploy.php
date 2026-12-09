<?php

// Operator-only additive deployment. Credentials are process-scoped, never logged.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$runtime = DB::selectOne('SELECT DATABASE() db, @@port port, @@server_uuid uuid, CURRENT_USER() account');
if ($runtime->db !== 'logistics_system' || (int) $runtime->port !== 3310 || $runtime->uuid !== '38314517-e061-11f1-9329-b44506abce66' || ! str_starts_with($runtime->account, 'viettrung_app@')) {
    throw new LogicException('Production runtime identity mismatch');
}
$normal = config('database.connections.mysql');
$root = dirname(__DIR__, 2).'/.codex-artifacts/support-master-20261205';
$manifest = json_decode(file_get_contents(dirname(__DIR__, 2).'/.codex-artifacts/support-center-20261204/verified-backup.json'), true, flags: JSON_THROW_ON_ERROR);
if (($manifest['restore_verified'] ?? false) !== true || strtoupper(hash_file('sha256', $manifest['backup'])) !== $manifest['sha256'] || time() - strtotime($manifest['created_at']) > 7200) {
    throw new LogicException('A fresh, verified and intact backup is required');
}
if (! getenv('SUPPORT_DEPLOY_USER') || ! getenv('SUPPORT_DEPLOY_PASSWORD')) {
    throw new LogicException('Missing approved process-scoped migration credentials');
}
try {
    config(['database.connections.mysql.username' => getenv('SUPPORT_DEPLOY_USER'), 'database.connections.mysql.password' => getenv('SUPPORT_DEPLOY_PASSWORD')]);
    DB::purge('mysql');
    $identity = DB::selectOne('SELECT DATABASE() db, @@port port, @@server_uuid uuid, CURRENT_USER() account');
    if ($identity->db !== $runtime->db || $identity->port !== $runtime->port || $identity->uuid !== $runtime->uuid || ! str_starts_with($identity->account, 'viettrung_migrator@')) {
        throw new LogicException('Approved migration identity mismatch');
    }
    $path = 'database/migrations/2026_12_05_000087_add_order_purchase_ownership.php';
    $migration = basename($path, '.php');
    if (DB::table('migrations')->where('migration', $migration)->exists()) {
        echo "Migration already applied. No DML executed.\n";
    } else {
        if (Schema::hasTable('order_purchase_assignments') || ! DB::table('migrations')->where('migration', '2026_12_04_000086_extend_support_item_discrepancies')->exists()) {
            throw new LogicException('Partial schema or missing prerequisite; stop for inspection');
        }
        $tables = $before = [];
        $fingerprint = function (string $table): array {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);

            return ['rows' => count($rows), 'sha256' => hash('sha256', implode("\n", $rows))];
        };
        foreach (DB::select('SHOW TABLES') as $record) {
            $table = array_values((array) $record)[0];
            if ($table !== 'migrations') {
                $tables[] = $table;
                $before[$table] = $fingerprint($table);
            }
        }
        $migrationsBefore = DB::table('migrations')->pluck('migration')->all();
        Artisan::call('migrate', ['--path' => $path, '--pretend' => true, '--force' => true]);
        file_put_contents($root.'/migration-preview.txt', Artisan::output());
        if (! in_array('--apply', $argv, true)) {
            echo Artisan::output();
        } else {
            DB::statement('SET SESSION lock_wait_timeout=15');
            $exit = Artisan::call('migrate', ['--path' => $path, '--force' => true]);
            echo Artisan::output();
            if ($exit !== 0) {
                throw new RuntimeException('Migration failed; retain additive schema and inspect');
            }
            $after = [];
            foreach ($tables as $table) {
                $after[$table] = $fingerprint($table);
            }
            $changed = array_values(array_filter($tables, fn ($table) => $before[$table] !== $after[$table]));
            $added = array_values(array_diff(DB::table('migrations')->pluck('migration')->all(), $migrationsBefore));
            $schema = DB::selectOne('SHOW CREATE TABLE order_purchase_assignments');
            $result = ['runtime' => $runtime, 'migration_account' => $identity->account, 'backup_sha256' => $manifest['sha256'], 'added_migrations' => $added, 'preexisting_tables_verified' => count($tables), 'changed_preexisting_tables' => $changed, 'assignment_count' => DB::table('order_purchase_assignments')->count(), 'schema' => $schema, 'before' => $before, 'after' => $after, 'executed_at' => date('c')];
            file_put_contents($root.'/production-deployment.json', json_encode($result, JSON_PRETTY_PRINT));
            if ($changed || $added !== [$migration] || $result['assignment_count'] !== 0) {
                throw new RuntimeException('Deployment verification mismatch; inspect fingerprints, no automatic rollback');
            }
            echo 'Verified '.count($tables)." existing tables unchanged; no business DML and no ownership backfill.\n";
        }
    }
} finally {
    config(['database.connections.mysql' => $normal]);
    DB::purge('mysql');
    $restored = DB::selectOne('SELECT CURRENT_USER() account');
    if ($restored->account !== $runtime->account) {
        throw new LogicException('Runtime identity restore failed');
    }
    echo "Runtime account restored and verified.\n";
}
