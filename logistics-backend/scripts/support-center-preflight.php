<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
$identity = $db->selectOne('SELECT DATABASE() db, @@port port, @@server_uuid uuid, CURRENT_USER() account');
$tables = $db->select('SHOW TABLE STATUS');
$counts = [];
foreach ($tables as $table) {
    $counts[$table->Name] = ['rows' => $db->table($table->Name)->count(), 'engine' => $table->Engine];
}
echo json_encode([
    'identity' => $identity, 'tables' => $counts,
    'migrations' => $db->table('migrations')->orderBy('id')->pluck('migration'),
    'roles' => $db->table('roles')->select('id', 'key', 'permissions')->get(),
    'flags' => ['business' => config('business.writes_enabled'), 'financial' => config('business.financial_writes_enabled')],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
