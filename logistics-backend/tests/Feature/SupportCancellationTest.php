<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerPaymentIntent;
use App\Models\DeliveryAddress;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\PaymentCollectionService;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Reports\RevenueReportService;
use App\Services\Support\CancellationEligibility;
use App\Services\Support\CaseRefundService;
use App\Services\Support\SupportCaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SupportCancellationTest extends TestCase
{
    use DatabaseTransactions;

    private function actor(array $permissions = ['all']): User
    {
        $role = Role::create(['key' => 'qa_cancel_'.Str::random(12), 'name' => 'Cancellation QA '.Str::random(12), 'permissions' => $permissions]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function scenario(int $paid = 50000): array
    {
        $this->assertApprovedMysqlTestConnection();
        $actor = $this->actor();
        $customer = Customer::create(['code' => 'QA-CANCEL-'.Str::random(12), 'name' => 'QA cancellation', 'phone' => '0900000000', 'status' => 'active']);
        $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-CANCEL-'.Str::random(12), 'status' => $paid === 100000 ? 'deposited' : 'awaiting_deposit', 'total_amount' => 0, 'deposit_amount_vnd' => 100000, 'deposit_paid_amount_vnd' => $paid, 'deposit_remaining_amount_vnd' => 100000 - $paid]);
        $voucher = PaymentVoucher::create(['voucher_code' => 'QA-CANCEL-'.Str::random(12), 'customer_id' => $customer->id, 'order_id' => $order->id, 'voucher_type' => 'deposit', 'status' => $paid === 100000 ? 'paid' : ($paid ? 'partial_paid' : 'waiting_payment'), 'total_amount' => 100000, 'paid_amount' => $paid]);
        $receipt = $paid ? PaymentTransaction::create(['transaction_code' => 'QA-CANCEL-'.Str::random(12), 'payment_voucher_id' => $voucher->id, 'amount' => $paid, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'confirmed']) : null;
        $case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'order', 'title' => 'QA cancel after settlement', 'description' => 'QA transaction only', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $actor, $customer->id, null);
        $case->update(['status' => 'pending_approval']);

        return compact('actor', 'customer', 'order', 'voucher', 'receipt', 'case');
    }

    private function refund(array $s, int $amount, int $deduction = 0, string $stop = 'reconcile'): RefundRequest
    {
        $service = app(CaseRefundService::class);
        $basis = $s['case']->attachments()->create(['path' => 'qa/basis.pdf', 'name' => 'basis.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $refund = $service->propose($s['case'], ['payment_transaction_id' => $s['receipt']->id, 'amount_vnd' => $amount, 'deduction_vnd' => $deduction, 'reason' => 'QA verified settlement with approved deductions', 'idempotency_key' => (string) Str::uuid()], $s['actor']);
        if ($stop === 'propose') {
            return $refund;
        }
        $approver = $this->actor();
        $executor = $this->actor();
        foreach (['review', 'approve', 'execute', 'reconcile'] as $action) {
            $refund = $service->advance($s['case'], $refund->id, ['action' => $action, 'note' => 'QA independently verified evidence', 'reviewed_eligible_vnd' => (int) $s['receipt']->amount - $deduction, 'basis_attachment_id' => $basis->id, 'receipt_attachment_id' => $basis->id, 'payment_reference' => 'QA-CANCEL-'.Str::uuid()], match ($action) {
                'review' => $s['actor'], 'execute' => $executor, default => $approver,
            });
            if ($action === $stop) {
                break;
            }
        }

        return $refund;
    }

    private function cancel(array $s, int $status = 200, ?User $actor = null): void
    {
        $this->actingAs($actor ?? $s['actor'], 'api')->postJson('/api/support-cases/'.$s['case']->id.'/cancel-order', ['version' => $s['case']->version, 'result' => 'QA approved cancellation after verified settlement'])->assertStatus($status);
    }

    public static function successfulSettlements(): array
    {
        return ['A1 no receipts' => [0, 0, 0], 'A2 partial deposit fully refunded' => [50000, 50000, 0], 'A3 full deposit fully refunded' => [100000, 100000, 0], 'A4 approved deduction' => [50000, 40000, 10000]];
    }

    #[DataProvider('successfulSettlements')]
    public function test_settlement_closes_only_obligations_and_preserves_financial_history(int $paid, int $amount, int $deduction): void
    {
        $s = $this->scenario($paid);
        if ($paid) {
            $this->refund($s, $amount, $deduction);
        }
        if ($paid === 100000) {
            $s['voucher']->update(['created_by' => $s['actor']->id]);
            app(PaymentVoucherService::class)->issueInvoice($s['voucher']->id, $s['receipt'], false);
        }
        $preserved = [];
        foreach (['payment_transactions', 'refund_requests', 'customer_balance_ledgers', 'invoices', 'invoice_items', 'order_deposit_policy_snapshots'] as $table) {
            $preserved[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $reportInput = ['dateFrom' => now()->subDay()->toDateString(), 'dateTo' => now()->addDay()->toDateString(), 'customerId' => $s['customer']->id, 'includeDemo' => true];
        $reportBefore = app(RevenueReportService::class)->getReport($reportInput);
        $receiptBefore = $s['receipt']?->fresh()->getAttributes();
        $refundBefore = DB::table('refund_requests')->where('support_case_id', $s['case']->id)->get()->toJson();
        $this->assertTrue(app(CancellationEligibility::class)->inspect($s['order']->fresh())['can_cancel']);
        $this->cancel($s);
        $order = $s['order']->fresh();
        $voucher = $s['voucher']->fresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('cancelled', $order->deposit_status);
        $this->assertSame($paid, $order->deposit_paid_amount_vnd);
        $this->assertSame(0, $order->deposit_remaining_amount_vnd);
        $this->assertNull($order->depositVoucher);
        $this->assertSame('cancelled', $voucher->status);
        $this->assertNotNull($voucher->cancelled_at);
        $this->assertSame($paid, (int) $voucher->paid_amount);
        $this->assertSame(100000, (int) $voucher->total_amount);
        $this->assertSame(0, (int) $voucher->remaining_amount);
        $this->assertSame($receiptBefore, $s['receipt']?->fresh()->getAttributes());
        $this->assertSame($refundBefore, DB::table('refund_requests')->where('support_case_id', $s['case']->id)->get()->toJson());
        foreach ($preserved as $table => $before) {
            $this->assertSame($before, DB::table($table)->orderBy('id')->get()->toJson(), $table.' changed during settlement');
        }
        // Active sales/order cohorts intentionally shrink on cancellation; gross
        // cash received must remain visible independently of voucher status.
        $this->assertSame($reportBefore['summary']['paid'], app(RevenueReportService::class)->getReport($reportInput)['summary']['paid']);
        $this->assertFalse(PaymentVoucher::whereKey($voucher->id)->whereIn('status', PaymentVoucher::ACTIVE_STATUSES)->exists());
        $this->assertDatabaseHas('case_actions', ['support_case_id' => $s['case']->id, 'action' => 'deposit_obligations_settled', 'internal' => 1]);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'SupportCase', 'entity_id' => $s['case']->id, 'action' => 'support_case.order_cancelled']);
        $this->cancel($s, 409);
        foreach ([fn () => app(PaymentVoucherService::class)->recalculateVoucherStatus($s['voucher']), fn () => app(PaymentVoucherService::class)->confirmDepositPayment($order->id, ['amount_vnd' => 100000 - $paid]), fn () => app(CustomerFinanceService::class)->payVoucherFromWallet($order->customer_id, $voucher->id, (string) Str::uuid()), fn () => app(PaymentVoucherService::class)->confirmExactCustomerPayment($voucher->id, 50000, 'bank_transfer', 'QA-LATE-'.Str::uuid())] as $attempt) {
            try {
                $attempt();
                $this->fail('Cancelled obligation was reopened.');
            } catch (HttpException $e) {
                $this->assertContains($e->getStatusCode(), [409, 422]);
            }
        }
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('cancelled', $voucher->fresh()->status);
        $this->assertSame($receiptBefore, $s['receipt']?->fresh()->getAttributes());
    }

    public static function unsafeSettlements(): array
    {
        return array_map(fn ($case) => [$case], ['B1 none', 'B2 partial', 'B3 proposed', 'B3 approved', 'B4 executed', 'B5 foreign evidence', 'B6 foreign customer', 'B6 foreign order', 'B7 purchasing', 'B7 package', 'B7 tracking', 'B7 purchased', 'pending intent', 'pending receipt', 'unapproved deduction', 'wallet receipt']);
    }

    #[DataProvider('unsafeSettlements')]
    public function test_unsafe_or_incomplete_settlements_are_denied_at_inspection_and_execution(string $scenario): void
    {
        $s = $this->scenario();
        $refund = null;
        if ($scenario !== 'B1 none') {
            $refund = $this->refund($s, $scenario === 'B2 partial' ? 25000 : 50000, 0, match ($scenario) {
                'B3 proposed' => 'propose', 'B3 approved' => 'approve', 'B4 executed' => 'execute', default => 'reconcile',
            });
        }
        if ($scenario === 'B5 foreign evidence') {
            $other = $this->scenario();
            $attachment = $other['case']->attachments()->create(['path' => 'qa/other.pdf', 'name' => 'other.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
            $refund->update(['receipt_attachment_id' => $attachment->id]);
        }
        if (in_array($scenario, ['B6 foreign customer', 'B6 foreign order'])) {
            $other = $this->scenario();
            $s['case']->update($scenario === 'B6 foreign customer' ? ['customer_id' => $other['customer']->id] : ['order_id' => $other['order']->id]);
        }
        if ($scenario === 'B7 purchasing') {
            $s['order']->update(['status' => 'purchasing']);
        }
        if ($scenario === 'B7 package') {
            $warehouse = CnWarehouse::create(['code' => 'QA'.Str::random(12), 'name' => 'QA CN', 'status' => 'active']);
            CnPackage::withoutEvents(fn () => CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $s['order']->id, 'tracking_number' => 'QA'.Str::random(12), 'status' => 'matched']));
        }
        if ($scenario === 'B7 tracking') {
            $s['order']->orderTrackings()->create(['tracking_number' => 'QA'.Str::random(12), 'status' => 'pending']);
        }
        if ($scenario === 'B7 purchased') {
            $s['order']->taobaoPurchaseOrders()->create(['platform' => 'taobao', 'external_order_code' => 'QA'.Str::random(12), 'status' => 'purchased', 'created_by' => $s['actor']->id]);
        }
        if ($scenario === 'pending intent') {
            CustomerPaymentIntent::create(['customer_id' => $s['customer']->id, 'payment_voucher_id' => $s['voucher']->id, 'type' => 'voucher_payment', 'provider' => 'sepay', 'reference' => 'QA'.Str::random(24), 'amount_vnd' => 50000, 'idempotency_key' => (string) Str::uuid(), 'status' => 'pending', 'expires_at' => now()->addHour()]);
        }
        if ($scenario === 'pending receipt') {
            PaymentTransaction::create(['transaction_code' => 'QA'.Str::uuid(), 'payment_voucher_id' => $s['voucher']->id, 'amount' => 1000, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'pending']);
        }
        if ($scenario === 'unapproved deduction') {
            $refund->update(['amount_vnd' => 40000, 'deduction_vnd' => 10000, 'approved_by' => null]);
        }
        if ($scenario === 'wallet receipt') {
            $s['receipt']->update(['payment_method' => 'customer_balance']);
        }
        $before = $s['voucher']->fresh()->getAttributes();
        $this->assertFalse(app(CancellationEligibility::class)->inspect($s['order']->fresh())['can_cancel']);
        $this->cancel($s, 422);
        $this->assertNotSame('cancelled', $s['order']->fresh()->status);
        $this->assertSame($before, $s['voucher']->fresh()->getAttributes());
    }

    public function test_approval_permissions_and_financial_write_guard_are_required(): void
    {
        $s = $this->scenario(0);
        $this->cancel($s, 403, $this->actor(['support_cases.read', 'support_cases.cancel.read', 'support_cases.update']));
        config(['business.financial_writes_enabled' => false]);
        $this->cancel($s, 423);
        $this->assertNull($s['voucher']->fresh()->cancelled_at);
    }

    public function test_ordinary_voucher_cancel_still_rejects_confirmed_receipts(): void
    {
        $s = $this->scenario();
        $this->refund($s, 50000);
        $this->actingAs($s['actor'], 'api');
        try {
            app(PaymentVoucherService::class)->cancel($s['voucher']->id, 'Ordinary cancel must remain guarded');
            $this->fail('Ordinary cancel bypassed confirmed receipts.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('partial_paid', $s['voucher']->fresh()->status);
        $s = $this->scenario(0);
        $this->actingAs($s['actor'], 'api');
        $this->assertSame('cancelled', app(PaymentVoucherService::class)->cancel($s['voucher']->id, 'Ordinary unpaid cancel unchanged')->status);
    }

    public function test_mysql_postpaid_approval_and_revocation_remain_in_the_source_workflow(): void
    {
        $s = $this->scenario(0);
        $this->actingAs($s['actor'], 'api');
        config(['payment_collection.postpaid' => true]);
        $s['voucher']->update(['voucher_type' => 'order_payment']);
        $cn = CnWarehouse::create(['code' => 'QA'.Str::random(12), 'name' => 'QA CN postpaid', 'status' => 'active']);
        $vn = VnWarehouse::create(['code' => 'QA'.Str::random(12), 'name' => 'QA VN postpaid']);
        $batch = CnBatch::create(['batch_code' => 'QA'.Str::random(12), 'warehouse_id' => $cn->id, 'destination_warehouse_name' => $vn->name, 'status' => 'arrived_vn', 'shipping_type' => 'normal']);
        $receipt = VnBatchReceipt::withoutEvents(fn () => VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $vn->id, 'batch_code' => $batch->batch_code, 'status' => 'confirmed', 'received_at' => now(), 'confirmed_at' => now()]));
        $package = CnPackage::withoutEvents(fn () => CnPackage::create(['warehouse_id' => $cn->id, 'order_id' => $s['order']->id, 'tracking_number' => 'QA'.Str::random(12), 'status' => 'matched']));
        VnPackage::withoutEvents(fn () => VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $package->id, 'tracking_number_snapshot' => $package->tracking_number, 'payment_voucher_id' => $s['voucher']->id, 'received_at' => now(), 'inspection_status' => 'inspected', 'delivery_status' => 'waiting_payment', 'payment_status' => 'unpaid']));
        $delivery = DeliveryRequest::create(['customer_id' => $s['customer']->id, 'payment_voucher_id' => $s['voucher']->id, 'order_id' => $s['order']->id, 'delivery_method' => 'delivery', 'preferred_carrier' => 'GHN', 'status' => 'awaiting_payment']);
        DeliveryAddress::create(['delivery_request_id' => $delivery->id, 'receiver_name' => 'QA recipient', 'receiver_phone' => '0900000000', 'district_code' => '1', 'ward_code' => 'W1', 'full_address' => 'QA only']);
        $source = app(PaymentCollectionService::class);
        $source->setPolicy($s['customer']->id, false, 200000, 14);
        $this->assertSame('requested', $source->request($s['voucher']->id, 'postpaid', $s['customer']->id)->status);
        $authorization = $source->decide($s['voucher']->id, 'approve', 'QA verified postpaid terms');
        $this->assertSame('approved', $authorization->status);
        $this->assertSame(100000, (int) $authorization->approved_vnd);
        $this->assertSame(14, $authorization->payment_term_days);
        $before = $authorization->getAttributes();
        $this->cancel($s, 422);
        $this->assertSame($before, $authorization->fresh()->getAttributes());
        $this->assertSame('revoked', $source->decide($s['voucher']->id, 'revoke', 'QA source revocation unchanged')->status);
        $this->assertSame(0, $s['voucher']->transactions()->count());
        $this->assertSame('waiting_payment', $s['voucher']->fresh()->status);
    }
}
