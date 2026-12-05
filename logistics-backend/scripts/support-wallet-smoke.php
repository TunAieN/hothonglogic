<?php

use App\Http\Controllers\CustomerFinanceController;
use App\Http\Controllers\SupportCaseController;
use App\Models\CustomerAccount;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Support\CancellationEligibility;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$identity = DB::selectOne('SELECT DATABASE() db, @@port port, CURRENT_USER() account');
if ($identity->db !== 'logistics_system' || (int) $identity->port !== 3310) {
    throw new LogicException('Expected the production read-only smoke target');
}
DB::statement('SET TRANSACTION READ ONLY');
DB::beginTransaction();
try {
    $admin = User::with('role')->where('status', 'active')->get()->first(fn ($user) => app(PermissionService::class)->allows($user, 'support_cases.read') && app(PermissionService::class)->allows($user, 'support_cases.update'));
    if (! $admin) {
        throw new LogicException('No existing support operator for read-only controller smoke');
    }
    $request = Request::create('/api/support-cases', 'GET');
    $request->setUserResolver(fn () => $admin);
    $controller = app(SupportCaseController::class);
    $index = $controller->index($request);
    $list = $index->getData(true);
    $detailStatus = null;
    if ($case = $list['data'][0] ?? null) {
        $detailStatus = $controller->show($request, $case['id'], app(CancellationEligibility::class))->getStatusCode();
    }
    $customer = CustomerAccount::where('status', 'active')->first();
    $customerList = $customerLedger = null;
    if ($customer) {
        $request = Request::create('/customer-portal/support-cases', 'GET');
        $request->setUserResolver(fn () => $customer);
        $customerList = $controller->index($request)->getStatusCode();
        $customerLedger = app(CustomerFinanceController::class)->ledger($request)->getStatusCode();
    }
    $report = ['identity' => $identity, 'transaction_read_only' => true, 'admin_index_status' => $index->getStatusCode(), 'admin_detail_status' => $detailStatus,
        'customer_index_status' => $customerList, 'customer_ledger_status' => $customerLedger,
        'migration_85_applied' => DB::table('migrations')->where('migration', '2026_12_04_000085_complete_support_wallet_settlements')->exists(),
        'migration_86_applied' => DB::table('migrations')->where('migration', '2026_12_04_000086_extend_support_item_discrepancies')->exists(),
        'item_damage_column' => Schema::hasColumn('vn_package_items', 'damaged_quantity'),
        'wallet_credit_column' => Schema::hasColumn('refund_requests', 'credited_ledger_id'), 'work_table' => Schema::hasTable('case_work_items'),
        'production_refund_count' => DB::table('refund_requests')->count(), 'production_ledger_rows' => DB::table('customer_balance_ledgers')->count(), 'checked_at' => gmdate('c')];
    file_put_contents(dirname(__DIR__, 2).'/docs/support-center-20261204/production-smoke.json', json_encode($report, JSON_PRETTY_PRINT));
    echo json_encode($report, JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    DB::rollBack();
}
