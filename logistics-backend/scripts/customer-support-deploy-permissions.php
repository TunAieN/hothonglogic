<?php

use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$root = dirname(__DIR__, 2);
$backup = json_decode(file_get_contents($root.'/.codex-artifacts/support-center-20261204/verified-backup.json'), true, flags: JSON_THROW_ON_ERROR);
if (! $backup['restore_verified'] || ! hash_equals(strtolower($backup['sha256']), hash_file('sha256', $backup['backup'])) || time() - strtotime($backup['created_at']) > 7200) {
    throw new LogicException('A recent verified backup and successful restore are required');
}
$identity = DB::selectOne('SELECT DATABASE() db, @@port port, CURRENT_USER() runtime_user');
if ($identity->db !== 'logistics_system' || (int) $identity->port !== 3310 || str_starts_with($identity->runtime_user, 'root@')) {
    throw new LogicException('Unexpected runtime connection');
}
$expected = ['shipping_staff' => ['support_cases.read', 'support_cases.update'], 'accountant' => ['support_cases.refund.reconcile']];
$report = DB::transaction(function () use ($expected, $backup, $identity) {
    $changes = [];
    foreach (config('support_center.roles') as $key => $permissions) {
        $role = Role::where('key', $key)->lockForUpdate()->first();
        if (! $role) {
            continue;
        }
        $before = $role->permissions ?? [];
        $added = array_values(array_diff(array_map(fn ($p) => 'support_cases.'.$p, $permissions), $before));
        if (array_diff($added, $expected[$key] ?? [])) {
            throw new LogicException('Unexpected permission change for '.$key);
        }
        if ($added) {
            $changes[$key] = ['id' => $role->id, 'before' => $before, 'added' => $added];
        }
    }
    if (Artisan::call('support-center:grant-permissions', ['--apply' => true]) !== 0) {
        throw new RuntimeException('Permission command failed');
    }
    foreach ($changes as $key => &$change) {
        $after = Role::findOrFail($change['id'])->permissions;
        if (array_diff($change['before'], $after) || array_diff($after, [...$change['before'], ...$change['added']])) {
            throw new LogicException('Non-additive role mutation');
        }
        $audit = AuditLog::create(['action' => 'support_permissions_deployed', 'entity_type' => Role::class, 'entity_id' => $change['id'], 'before_data' => ['permissions' => $change['before']], 'after_data' => ['permissions' => $after, 'backup_sha256' => $backup['sha256'], 'task' => 'customer-support-complete-20261205'], 'user_agent' => 'Authorized local Support Center deployment', 'created_at' => now()]);
        $change['audit_id'] = $audit->id;
        unset($change['before']);
    }
    unset($change);

    return ['identity' => $identity, 'restore_verified' => true, 'backup_sha256' => $backup['sha256'], 'changes' => $changes, 'migrations_run' => [], 'financial_mutations' => false, 'deployed_at' => gmdate('c')];
});
file_put_contents($root.'/docs/customer-support-complete-20261205/production-permissions.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
