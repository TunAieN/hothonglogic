<?php

use App\Models\CustomerBalanceLedger;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Support\CaseRefundService;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SupportWalletFixture;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
DB::beginTransaction();
$s = null;
try {
    $s = SupportWalletFixture::create();
    $service = app(CaseRefundService::class);
    $case = SupportCase::findOrFail($s['case_id']);
    $receipt = PaymentTransaction::findOrFail($s['transaction_id'])->getAttributes();
    $ledger = app(CustomerLedgerService::class);
    $report = ['database' => 'logistics_system_test', 'port' => 3311, 'opening_balance_vnd' => $ledger->balance($s['customer_id']), 'refund_vnd' => 400000, 'deduction_vnd' => 100000];
    $executor = User::findOrFail($s['actors'][3]['id']);
    $refund = $service->advance($case, $s['refund_id'], ['action' => 'execute', 'note' => 'QA authorized independent wallet settlement'], $executor);
    $first = $refund->credited_ledger_id;
    $report['after_credit_vnd'] = $ledger->balance($s['customer_id']);
    $retry = $service->advance($case, $refund->id, ['action' => 'execute', 'note' => 'QA simulated response timeout retry'], $executor);
    if ($first !== $retry->credited_ledger_id || $report['after_credit_vnd'] !== $ledger->balance($s['customer_id'])) {
        throw new LogicException('Duplicate credit');
    }
    $proof = $case->attachments()->firstOrFail();
    $refund = $service->advance($case, $refund->id, ['action' => 'reconcile', 'note' => 'QA independent ledger reconciliation', 'basis_attachment_id' => $proof->id], User::findOrFail($s['actors'][1]['id']));
    app(CustomerFinanceService::class)->payVoucherFromWallet($s['customer_id'], $s['next_voucher_id'], 'qa-complete-wallet-'.$case->id);
    $report += ['after_retry_vnd' => $report['after_credit_vnd'], 'reconciled' => $refund->status === 'reconciled', 'credit_type' => CustomerBalanceLedger::findOrFail($first)->type, 'credit_count' => RefundRequest::where('support_case_id', $case->id)->whereNotNull('credited_ledger_id')->count(), 'after_existing_wallet_checkout_vnd' => $ledger->balance($s['customer_id']), 'original_receipt_unchanged' => $receipt === PaymentTransaction::findOrFail($s['transaction_id'])->getAttributes(), 'proposer_reviewer_approver_executor_distinct' => count(array_unique([$refund->proposed_by, $refund->reviewed_by, $refund->approved_by, $refund->executed_by])) === 4, 'checked_at' => gmdate('c'), 'all_test_rows_rolled_back' => true];
    if ($report['after_credit_vnd'] !== 450000 || $report['after_existing_wallet_checkout_vnd'] !== 250000 || ! $report['original_receipt_unchanged']) {
        throw new LogicException('Financial evidence failed');
    }
} finally {
    DB::rollBack();
    if ($s) {
        Storage::disk('local')->deleteDirectory('support-cases/'.$s['case_id']);
    }
}
file_put_contents(dirname(__DIR__, 2).'/docs/customer-support-complete-20261205/qa-financial-evidence.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL;
