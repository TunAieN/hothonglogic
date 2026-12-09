<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Support\CancellationEligibility;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\CaseRefundService;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportPublicPlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SupportWalletSettlementTest extends TestCase
{
    use DatabaseTransactions;

    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::create(['code' => 'QA-WR-'.Str::random(10), 'name' => 'Wallet refund QA', 'phone' => '0900000000', 'status' => 'active']);
        $actors = [];
        $role = Role::create(['key' => 'qa_wr_'.Str::random(10), 'name' => 'QA refund', 'permissions' => ['all']]);
        foreach (range(1, 4) as $i) {
            $actors[] = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        }
        $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-WR-'.Str::random(12), 'status' => 'awaiting_deposit', 'total_amount' => 0]);
        $voucher = PaymentVoucher::create(['voucher_code' => 'QA-WR-'.Str::random(12), 'customer_id' => $customer->id, 'order_id' => $order->id, 'voucher_type' => 'deposit', 'status' => 'partial_paid', 'total_amount' => 600000, 'paid_amount' => 500000]);
        $transaction = PaymentTransaction::create(['transaction_code' => 'QA-WR-'.Str::random(12), 'payment_voucher_id' => $voucher->id, 'amount' => 500000, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'confirmed']);
        $case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'order', 'title' => 'QA wallet refund settlement', 'description' => 'Isolated real MySQL integration test.', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $actors[0], $customer->id, null);
        $evidence = $case->attachments()->create(['path' => 'qa/verified.pdf', 'name' => 'verified.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        DB::transaction(fn () => app(CustomerLedgerService::class)->credit($customer->id, 50000, 'deposit', 'QA opening balance'));
        $this->s = compact('customer', 'actors', 'order', 'voucher', 'transaction', 'case', 'evidence');
    }

    private function propose(array $overrides = [])
    {
        return app(CaseRefundService::class)->propose($this->s['case'], [
            'payment_transaction_id' => $this->s['transaction']->id, 'settlement_method' => 'wallet', 'source_type' => 'receipt',
            'amount_vnd' => 400000, 'deduction_vnd' => 100000, 'reason' => 'Verified refund with approved fees and evidence', 'idempotency_key' => (string) Str::uuid(), ...$overrides,
        ], $this->s['actors'][0]);
    }

    private function advance($refund, string $action, array $data = [], ?User $actor = null)
    {
        return app(CaseRefundService::class)->advance($this->s['case'], $refund->id, [
            'action' => $action, 'note' => 'Independently checked against original source', 'reviewed_eligible_vnd' => 400000,
            'basis_attachment_id' => $this->s['evidence']->id, ...$data,
        ], $actor ?? $this->s['actors'][match ($action) {
            'review' => 1, 'approve' => 2, 'execute' => 3, default => 1
        }]);
    }

    private function approved(array $overrides = [])
    {
        return $this->advance($this->advance($this->propose($overrides), 'review'), 'approve');
    }

    private function denied(callable $action, int $status = 422): void
    {
        try {
            $action();
            $this->fail('Expected a business rule rejection.');
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }

    public function test_bank_refund_credits_once_and_existing_wallet_checkout_spends_it(): void
    {
        $original = $this->s['transaction']->fresh()->getAttributes();
        $refund = $this->advance($this->approved(), 'execute');
        $this->assertSame(450000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->advance($refund, 'execute'); // timeout/retry
        $refund = $this->advance($refund, 'reconcile');
        $this->advance($refund, 'execute'); // delayed retry after reconciliation
        $this->assertSame(1, CustomerBalanceLedger::where('customer_id', $this->s['customer']->id)->where('type', 'refund')->count());
        $this->assertSame($original, $this->s['transaction']->fresh()->getAttributes());
        $this->assertSame('VT-RF-'.$refund->id, $refund->payment_reference);
        $this->assertSame(50000, $refund->settlement_snapshot['balance_before_vnd']);
        $this->assertSame(450000, $refund->settlement_snapshot['balance_after_vnd']);
        $next = PaymentVoucher::create(['voucher_code' => 'QA-NEXT-'.Str::random(12), 'customer_id' => $this->s['customer']->id, 'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'total_amount' => 200000, 'paid_amount' => 0]);
        app(CustomerFinanceService::class)->payVoucherFromWallet($this->s['customer']->id, $next->id, (string) Str::uuid());
        $this->assertSame(250000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertSame('paid', $next->fresh()->status);
        // A full settlement of a partial deposit can now complete the cancellation.
        $this->assertTrue(app(CancellationEligibility::class)->inspect($this->s['order']->fresh())['can_cancel']);
        $this->s['case']->update(['status' => 'pending_approval']);
        app(SupportCaseService::class)->cancelOrder($this->s['case'], $this->s['actors'][2], $this->s['case']->version, 'Verified partial deposit refund and approved fees.');
        $this->assertSame('cancelled', $this->s['order']->fresh()->status);
    }

    public function test_cskh_with_an_accidental_execute_permission_still_cannot_act_as_accountant(): void
    {
        $refund = $this->approved();
        $role = Role::create(['key' => 'qa_wrong_finance_'.Str::random(10), 'name' => 'QA role boundary '.Str::random(8), 'permissions' => ['support_cases.read', 'support_cases.cancel.read', 'support_cases.refund.execute', 'support_cases.refund.review']]);
        $cskh = User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'department' => 'customer_service']);
        $before = app(CustomerLedgerService::class)->balance($this->s['customer']->id);
        $this->denied(fn () => $this->advance($refund, 'review', [], $cskh), 403);
        $this->denied(fn () => $this->advance($refund, 'reverse', [], $cskh), 403);
        $this->denied(fn () => $this->advance($refund, 'execute', [], $cskh), 403);
        $this->assertSame($before, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertSame('approved', $refund->fresh()->status);
    }

    public function test_wallet_debit_source_must_match_customer_transaction_and_amount(): void
    {
        $this->s['transaction']->update(['payment_method' => 'customer_balance']);
        DB::transaction(function () {
            app(CustomerLedgerService::class)->credit($this->s['customer']->id, 500000, 'deposit', 'QA wallet funding');
            $this->s['debit'] = app(CustomerLedgerService::class)->debit($this->s['customer']->id, 500000, 'debit', 'QA source wallet payment', $this->s['voucher']->id, $this->s['transaction']->id);
        });
        $this->denied(fn () => $this->propose()); // cannot call a wallet debit a bank receipt
        $refund = $this->advance($this->approved(['source_type' => 'wallet', 'source_ledger_id' => $this->s['debit']->id]), 'execute');
        $this->assertSame('wallet_refund', CustomerBalanceLedger::findOrFail($refund->credited_ledger_id)->type);
        $this->advance($refund, 'reconcile');
        $this->assertSame(450000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertTrue(app(CancellationEligibility::class)->inspect($this->s['order']->fresh())['can_cancel']);
    }

    public function test_mixed_sources_have_separate_caps_but_share_customer_balance(): void
    {
        $first = $this->advance($this->approved(), 'execute');
        $this->advance($first, 'reconcile');
        $tx = PaymentTransaction::create(['transaction_code' => 'QA-MIX-'.Str::random(12), 'payment_voucher_id' => $this->s['voucher']->id, 'amount' => 100000, 'payment_method' => 'customer_balance', 'received_at' => now(), 'status' => 'confirmed']);
        $debit = DB::transaction(fn () => app(CustomerLedgerService::class)->debit($this->s['customer']->id, 100000, 'debit', 'QA mixed wallet payment', $this->s['voucher']->id, $tx->id));
        $refund = $this->propose(['source_type' => 'wallet', 'payment_transaction_id' => $tx->id, 'source_ledger_id' => $debit->id, 'amount_vnd' => 100000, 'deduction_vnd' => 0]);
        $refund = $this->advance($refund, 'review', ['reviewed_eligible_vnd' => 100000]);
        $refund = $this->advance($this->advance($refund, 'approve'), 'execute');
        $this->assertSame(450000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->denied(fn () => $this->propose(['settlement_method' => 'manual', 'amount_vnd' => 1, 'deduction_vnd' => 0]));
    }

    public static function refundAmounts(): array
    {
        return ['partial' => [100000, 0], 'full' => [500000, 0], 'deduct_once' => [400000, 100000]];
    }

    #[DataProvider('refundAmounts')]
    public function test_amounts_reserve_both_refund_and_deduction(int $amount, int $deduction): void
    {
        $refund = $this->propose(['amount_vnd' => $amount, 'deduction_vnd' => $deduction]);
        $refund = $this->advance($refund, 'review', ['reviewed_eligible_vnd' => 500000 - $deduction]);
        $this->advance($this->advance($refund, 'approve'), 'execute');
        $this->assertSame(50000 + $amount, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertSame(500000 - $amount - $deduction, app(CaseRefundService::class)->budget($this->s['transaction'])['available_vnd']);
    }

    public function test_same_idempotency_key_different_payload_is_conflict(): void
    {
        $key = (string) Str::uuid();
        $a = $this->propose(['idempotency_key' => $key]);
        $this->assertSame($a->id, $this->propose(['idempotency_key' => $key])->id);
        foreach ([['amount_vnd' => 399999], ['settlement_method' => 'manual'], ['deduction_vnd' => 0], ['source_type' => 'wallet']] as $change) {
            $this->denied(fn () => $this->propose(['idempotency_key' => $key, ...$change]), 409);
        }
    }

    public function test_foreign_customer_or_overpaid_receipt_cannot_fund_a_refund(): void
    {
        $other = Customer::create(['code' => 'QA-OTHER-'.Str::random(10), 'name' => 'Other QA', 'phone' => '0900000001', 'status' => 'active']);
        $this->s['voucher']->update(['customer_id' => $other->id]);
        $this->denied(fn () => $this->propose());
        $this->s['voucher']->update(['customer_id' => $this->s['customer']->id]);
        DB::transaction(fn () => app(CustomerLedgerService::class)->credit($this->s['customer']->id, 10000, 'credit', 'QA existing excess credit', $this->s['voucher']->id, $this->s['transaction']->id));
        $this->denied(fn () => $this->propose());
        $this->assertSame(0, app(CaseRefundService::class)->budget($this->s['transaction'])['available_vnd']);
    }

    public function test_budget_is_shared_with_manual_refund_and_other_cases(): void
    {
        $this->propose();
        $other = app(SupportCaseService::class)->create(['type' => 'refund', 'category' => 'payment', 'title' => 'Another support claim', 'description' => 'Same receipt must not be spent twice', 'order_id' => $this->s['order']->id, 'idempotency_key' => (string) Str::uuid()], $this->s['actors'][0], $this->s['customer']->id, null);
        $this->denied(fn () => app(CaseRefundService::class)->propose($other, ['payment_transaction_id' => $this->s['transaction']->id, 'settlement_method' => 'manual', 'amount_vnd' => 1, 'reason' => 'Another refund against the same receipt', 'idempotency_key' => (string) Str::uuid()], $this->s['actors'][0]));
        $this->assertSame(1, $this->s['case']->refunds()->count());
    }

    public function test_ledger_failure_rolls_back_settlement_and_notification(): void
    {
        $refund = $this->approved();
        $before = DB::table('customer_notifications')->count();
        CustomerBalanceLedger::creating(function ($entry) {
            if ($entry->type === 'refund') {
                throw new \RuntimeException('QA ledger failure');
            }
        });
        try {
            $this->advance($refund, 'execute');
            $this->fail('Expected ledger failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('QA ledger failure', $e->getMessage());
        } finally {
            CustomerBalanceLedger::flushEventListeners();
        }
        $this->assertSame('approved', $refund->fresh()->status);
        $this->assertNull($refund->fresh()->credited_ledger_id);
        $this->assertSame(50000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertSame($before, DB::table('customer_notifications')->count());
    }

    public function test_separation_of_duties_and_reconciliation_evidence(): void
    {
        $refund = $this->advance($this->propose(), 'review');
        // Ordinary employees retain the original separation rule; Super Admin has a separately audited policy.
        $ordinary = Role::create(['key'=>'qa_ordinary_refund_'.Str::random(10),'name'=>'Admin label without all','permissions'=>['support_cases.read','support_cases.cancel.read','support_cases.refund.read','support_cases.refund.approve']]);
        $this->s['actors'][0]->update(['role_id'=>$ordinary->id]);$this->s['actors'][0]->unsetRelation('role');
        $this->denied(fn () => $this->advance($refund, 'approve', [], $this->s['actors'][0]), 403);
        $refund = $this->advance($refund, 'approve');
        $this->denied(fn () => $this->advance($refund, 'execute', [], $this->s['actors'][2]), 403);
        $refund = $this->advance($refund, 'execute');
        $this->denied(fn () => $this->advance($refund, 'reconcile', [], $this->s['actors'][3]), 403);
        $ledger = CustomerBalanceLedger::findOrFail($refund->credited_ledger_id);
        // QA-only corruption demonstrates independent verification, never a production action.
        $ledger->update(['amount' => 399999]);
        $this->denied(fn () => $this->advance($refund, 'reconcile'));
    }

    public function test_approved_reversal_appends_a_debit_and_preserves_original_credit(): void
    {
        $refund = $this->advance($this->advance($this->approved(), 'execute'), 'reconcile');
        $credit = CustomerBalanceLedger::findOrFail($refund->credited_ledger_id)->getAttributes();
        $this->s['case']->update(['status' => 'closed']);
        $refund = $this->advance($refund, 'request_reversal', [], $this->s['actors'][0]);
        $this->assertSame('verifying', $this->s['case']->fresh()->status);
        $this->denied(fn () => $this->advance($refund, 'approve_reversal', [], $this->s['actors'][0]), 403);
        $refund = $this->advance($refund, 'approve_reversal', [], $this->s['actors'][2]);
        $refund = $this->advance($refund, 'reverse', [], $this->s['actors'][3]);
        $this->advance($refund, 'reverse', [], $this->s['actors'][3]);
        $this->assertSame(50000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertSame($credit, CustomerBalanceLedger::findOrFail($refund->credited_ledger_id)->getAttributes());
        $this->assertNotNull($refund->reversal_ledger_id);
        $this->assertFalse(app(CancellationEligibility::class)->inspect($this->s['order'])['can_cancel']);
    }

    public function test_reversal_refuses_to_overdraw_money_already_spent(): void
    {
        $refund = $this->advance($this->advance($this->approved(), 'execute'), 'reconcile');
        $refund = $this->advance($refund, 'request_reversal', [], $this->s['actors'][0]);
        $refund = $this->advance($refund, 'approve_reversal', [], $this->s['actors'][2]);
        DB::transaction(fn () => app(CustomerLedgerService::class)->debit($this->s['customer']->id, 300000, 'debit', 'QA spent wallet balance'));
        $this->denied(fn () => $this->advance($refund, 'reverse', [], $this->s['actors'][3]));
        $this->assertNull($refund->fresh()->reversal_ledger_id);
        $this->assertSame(150000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
    }

    public function test_compensation_uses_approved_award_without_fabricating_receipt(): void
    {
        $handling = app(CaseHandlingService::class);
        $resolution = $handling->resolution($this->s['case'], ['action' => 'propose', 'version' => 0, 'root_cause' => 'damage', 'responsible_party' => 'carrier', 'plan' => 'compensate', 'findings' => 'Verified damaged goods and approved cost budget', 'compensation_limit_vnd' => 400000, 'evidence_attachment_id' => $this->s['evidence']->id], $this->s['actors'][0]);
        $this->denied(fn () => $this->propose(['source_type' => 'compensation', 'payment_transaction_id' => null, 'resolution_id' => $resolution->id, 'deduction_vnd' => 0]));
        $handling->resolution($this->s['case'], ['action' => 'approve', 'version' => $resolution->version], $this->s['actors'][2]);
        $refund = $this->advance($this->approved(['source_type' => 'compensation', 'payment_transaction_id' => null, 'resolution_id' => $resolution->id, 'deduction_vnd' => 0]), 'execute');
        $this->advance($refund, 'reconcile');
        $this->assertNull($refund->payment_transaction_id);
        $this->assertSame('compensation', CustomerBalanceLedger::findOrFail($refund->credited_ledger_id)->type);
        $this->assertSame(450000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->denied(fn () => $this->propose(['source_type' => 'compensation', 'payment_transaction_id' => null, 'resolution_id' => $resolution->id, 'amount_vnd' => 1, 'deduction_vnd' => 0]));
    }

    public function test_public_plan_locks_approved_financial_amount_and_acceptance_survives_posting_but_not_amount_changes(): void
    {
        $case = $this->s['case'];
        app(SupportCaseService::class)->update($case, ['version' => $case->version, 'status' => 'verifying', 'assigned_to' => $this->s['actors'][0]->id], $this->s['actors'][0]);
        $refund = $this->approved();
        $plans = app(SupportPublicPlan::class);
        $plan = $plans->publish($case, ['version' => $case->fresh()->version, 'summary' => 'Approved QA refund with independently checked deduction', 'requires_acceptance' => false, 'idempotency_key' => (string) Str::uuid()], $this->s['actors'][0]);
        $this->assertSame(400000, $plan['approved_refund_vnd']);
        $this->assertSame(100000, $plan['deduction_vnd']);
        $this->advance($refund, 'execute');
        $this->assertSame('published', $plans->current($case)['state']);
        $refund->refresh()->update(['amount_vnd' => 399999]); // Simulates a changed approved source in the isolated test transaction.
        $this->assertSame('outdated', $plans->current($case)['state']);
        $this->denied(fn () => $plans->assertAccepted($case));
    }

    public function test_required_subtasks_block_completion_until_evidence_and_result_are_saved(): void
    {
        $handling = app(CaseHandlingService::class);
        $case = $this->s['case'];
        $a = $handling->work($case, ['idempotency_key' => (string) Str::uuid(), 'kind' => 'shop_verification', 'title' => 'Ask shop to reship missing SKU', 'department' => 'sales'], $this->s['actors'][0]);
        $b = $handling->work($case, ['idempotency_key' => (string) Str::uuid(), 'kind' => 'partner_claim', 'title' => 'Investigate transport responsibility', 'department' => 'operations'], $this->s['actors'][0]);
        $this->denied(fn () => $handling->assertCompletable($case, 'resolved'));
        $this->denied(fn () => $handling->work($case, ['version' => $a->version, 'status' => 'completed'], $this->s['actors'][0], $a->id));
        foreach ([$a, $b] as $work) {
            $handling->work($case, ['version' => $work->version, 'status' => 'completed', 'result' => 'Verified source and response evidence', 'evidence_attachment_id' => $this->s['evidence']->id], $this->s['actors'][0], $work->id);
        }
        $handling->assertCompletable($case, 'resolved');
        $this->assertSame(2, DB::table('case_work_items')->where('support_case_id', $case->id)->count());
    }

    public function test_customer_sees_credit_reference_but_no_internal_findings_or_balance_snapshot(): void
    {
        $refund = $this->advance($this->approved(), 'execute');
        $account = CustomerAccount::create(['customer_id' => $this->s['customer']->id, 'email' => Str::uuid().'@example.test', 'phone_e164' => '+849'.random_int(10000000, 99999999), 'password' => 'QA-test-password', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
        $response = $this->getJson('/customer-portal/support-cases/'.$this->s['case']->id)->assertOk();
        $response->assertJsonPath('case.refunds.0.payment_reference', $refund->payment_reference)->assertJsonPath('case.refunds.0.credited_ledger_id', $refund->credited_ledger_id);
        $this->assertArrayNotHasKey('settlement_snapshot', $response->json('case.refunds.0'));
        $this->assertArrayNotHasKey('work_items', $response->json('case'));
        $this->assertArrayNotHasKey('resolution', $response->json('case'));
        $ledger = $this->getJson('/customer-portal/finance/ledger')->assertOk();
        $ledger->assertJsonPath('data.0.refund_reference', $refund->payment_reference)->assertJsonPath('data.0.support_case_id', $this->s['case']->id);
    }

    public function test_wallet_credit_applied_to_a_voucher_without_bank_transaction_is_refunded_from_its_original_debit(): void
    {
        $voucher = PaymentVoucher::create(['voucher_code' => 'QA-APPLIED-'.Str::random(12), 'customer_id' => $this->s['customer']->id, 'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'total_amount' => 100000, 'customer_credit_applied' => 400000, 'paid_amount' => 0]);
        $voucher->items()->create(['item_type' => 'customer_credit', 'description' => 'QA applied wallet credit', 'quantity' => 1, 'unit_price' => -400000, 'amount' => -400000]);
        $debit = DB::transaction(function () use ($voucher) {
            app(CustomerLedgerService::class)->credit($this->s['customer']->id, 400000, 'deposit', 'QA funding applied balance');

            return app(CustomerLedgerService::class)->debit($this->s['customer']->id, 400000, 'debit', 'QA applied customer credit', $voucher->id);
        });
        // A customer-level case can settle a shipping voucher containing several orders.
        $this->s['case']->update(['order_id' => null]);
        $refund = $this->approved(['source_type' => 'wallet', 'payment_transaction_id' => null, 'source_ledger_id' => $debit->id, 'deduction_vnd' => 0]);
        $refund = $this->advance($refund, 'execute');
        $this->advance($refund, 'reconcile');
        $this->assertSame(450000, app(CustomerLedgerService::class)->balance($this->s['customer']->id));
        $this->assertSame(0, $voucher->transactions()->count());
        $this->denied(fn () => $this->propose(['source_type' => 'wallet', 'payment_transaction_id' => null, 'source_ledger_id' => $debit->id, 'amount_vnd' => 1, 'deduction_vnd' => 0]));
    }

    public static function shopDecisions(): array
    {
        return ['shop_accepts' => [true], 'shop_refuses' => [false]];
    }

    #[DataProvider('shopDecisions')]
    public function test_purchased_order_requires_shop_acceptance_and_source_cancellation(bool $accepted): void
    {
        $this->s['order']->update(['status' => 'purchasing']);
        $purchase = TaobaoPurchaseOrder::create(['order_id' => $this->s['order']->id, 'platform' => 'taobao', 'external_order_code' => 'QA-SHOP-'.Str::random(12), 'status' => 'confirmed', 'created_by' => $this->s['actors'][0]->id]);
        $this->assertFalse(app(CancellationEligibility::class)->inspect($this->s['order'])['can_cancel']);
        $handling = app(CaseHandlingService::class);
        app(SupportCaseService::class)->update($this->s['case'], ['version' => $this->s['case']->fresh()->version, 'status' => 'verifying', 'assigned_to' => $this->s['actors'][0]->id], $this->s['actors'][0]);
        $shopWork = $handling->work($this->s['case'], ['kind' => 'shop_verification', 'department' => 'sales', 'title' => 'Verify actual shop acceptance or refusal', 'idempotency_key' => (string) Str::uuid()], $this->s['actors'][0]);
        $handling->work($this->s['case'], ['version' => $shopWork->version, 'status' => 'completed', 'result' => 'Shop result checked against original correspondence', 'evidence_attachment_id' => $this->s['evidence']->id], $this->s['actors'][0], $shopWork->id);
        $resolution = $handling->resolution($this->s['case'], ['action' => 'propose', 'version' => 0, 'root_cause' => $accepted ? 'shop_cancel_accepted' : 'shop_cancel_rejected', 'responsible_party' => 'shop', 'plan' => 'cancel', 'findings' => 'QA shop decision verified before purchase cancellation', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $this->s['evidence']->id], $this->s['actors'][0]);
        $handling->resolution($this->s['case'], ['action' => 'approve', 'version' => $resolution->version], $this->s['actors'][2]);
        $this->advance($this->advance($this->approved(), 'execute'), 'reconcile');
        $this->denied(fn () => $handling->resolution($this->s['case'], ['action' => 'propose', 'version' => $resolution->version + 1], $this->s['actors'][0]));
        $this->assertSame($accepted, app(CancellationEligibility::class)->inspect($this->s['order'])['can_cancel']);
        $this->s['case']->refresh()->update(['status' => 'pending_approval']);
        $action = fn () => app(SupportCaseService::class)->cancelOrder($this->s['case'], $this->s['actors'][2], $this->s['case']->version, 'QA shop decision and finance verified.');
        if ($accepted) {
            $action();
            $this->assertSame('cancelled', $purchase->fresh()->status);
            $this->assertSame('cancelled', $this->s['order']->fresh()->status);
        } else {
            $this->denied($action);
            $this->assertSame('confirmed', $purchase->fresh()->status);
        }
    }
}
