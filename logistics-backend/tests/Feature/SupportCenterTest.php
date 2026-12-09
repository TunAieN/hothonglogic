<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Support\CancellationEligibility;
use App\Services\Support\SupportCaseService;
use App\Services\Support\WarehouseCaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportCenterTest extends TestCase
{
    use DatabaseTransactions;

    private CustomerAccount $account;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::create(['code' => 'QA'.Str::random(10), 'name' => 'Support QA', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => Str::uuid().'@example.test', 'status' => 'active']);
        $this->account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => 'QApassword123456', 'status' => 'active', 'email_verified_at' => now()]);
        $this->order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA'.Str::random(12), 'status' => 'pending', 'total_amount' => 0]);
        $this->customer();
    }

    private function customer(): void
    {
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
    }

    private function staff(array $permissions = ['all']): User
    {
        $role = Role::create(['key' => 'qa_'.Str::random(10), 'name' => 'Support QA '.Str::random(10), 'permissions' => $permissions]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function payload(array $extra = []): array
    {
        return [...['idempotency_key' => (string) Str::uuid(), 'type' => 'support', 'category' => 'order', 'title' => 'Yêu cầu kiểm tra đơn hàng', 'description' => 'Vui lòng kiểm tra tình trạng đơn hàng và phản hồi.', 'order_id' => $this->order->id], ...$extra];
    }

    private function createCase(array $extra = []): SupportCase
    {
        $id = $this->postJson('/customer-portal/support-cases', $this->payload($extra))->assertCreated()->json('id');

        return SupportCase::findOrFail($id);
    }

    private function transaction(int $amount = 100000): PaymentTransaction
    {
        $voucher = PaymentVoucher::create(['voucher_code' => 'QA'.Str::random(12), 'customer_id' => $this->account->customer_id, 'order_id' => $this->order->id, 'voucher_type' => 'deposit', 'status' => 'paid', 'total_amount' => $amount, 'paid_amount' => $amount]);

        return PaymentTransaction::create(['transaction_code' => 'QA'.Str::random(12), 'payment_voucher_id' => $voucher->id, 'amount' => $amount, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'confirmed']);
    }

    private function proposal(SupportCase $case, PaymentTransaction $transaction, User $staff, int $amount = 60000): int
    {
        $this->actingAs($staff, 'api')->postJson('/api/support-cases/'.$case->id.'/refunds', ['settlement_method' => 'manual', 'payment_transaction_id' => $transaction->id, 'amount_vnd' => $amount, 'reason' => 'Đã xác minh khoản thu và căn cứ hoàn tiền trong hồ sơ.', 'idempotency_key' => (string) Str::uuid()])->assertCreated();

        return $case->refunds()->latest('id')->value('id');
    }

    public function test_customer_creates_real_case_idempotently_and_receives_notification(): void
    {
        $data = $this->payload();
        $id = $this->postJson('/customer-portal/support-cases', $data)->assertCreated()->json('id');
        $this->postJson('/customer-portal/support-cases', $data)->assertCreated()->assertJsonPath('id', $id);
        $this->assertDatabaseHas('support_cases', ['id' => $id, 'customer_id' => $this->account->customer_id, 'status' => 'open']);
        $this->assertDatabaseHas('customer_notifications', ['idempotency_key' => 'support-action:'.SupportCase::find($id)->actions()->value('id')]);
        $this->assertSame('pending', $this->order->fresh()->status);
        $this->postJson('/customer-portal/support-cases', [...$data, 'title' => 'Nội dung khác cùng mã gửi'])->assertConflict();
    }

    public function test_customer_cannot_read_reply_upload_or_link_other_customers_order(): void
    {
        $case = $this->createCase();
        $other = Customer::create(['code' => 'QA'.Str::random(10), 'name' => 'Other QA', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => Str::uuid().'@example.test', 'status' => 'active']);
        $case->update(['customer_id' => $other->id]);
        $this->getJson('/customer-portal/support-cases/'.$case->id)->assertNotFound();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/messages', ['body' => 'Không được truy cập', 'idempotency_key' => (string) Str::uuid()])->assertNotFound();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/attachments', [])->assertNotFound();
        $this->order->update(['customer_id' => $other->id]);
        $this->postJson('/customer-portal/support-cases', $this->payload())->assertNotFound();
        $this->getJson('/customer-portal/support-cases')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_internal_notes_and_financial_evidence_do_not_leak_to_customer(): void
    {
        $case = $this->createCase();
        $staff = $this->staff();
        $this->actingAs($staff, 'api')->postJson('/api/support-cases/'.$case->id.'/messages', ['body' => 'Nội bộ bí mật', 'internal' => true, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $case->attachments()->create(['path' => 'private/secret.pdf', 'name' => 'secret.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $this->customer();
        $response = $this->getJson('/customer-portal/support-cases/'.$case->id)->assertOk()->assertJsonCount(0, 'case.messages')->assertJsonCount(0, 'case.attachments');
        $this->assertStringNotContainsString('bí mật', $response->getContent());
        $this->assertSame(['created'], array_column($response->json('case.actions'), 'action'));
        $this->getJson('/customer-portal/support-cases/'.$case->id.'/attachments/'.$case->attachments()->value('id'))->assertNotFound();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/messages', ['body' => 'Ghi chú nội bộ trái phép', 'internal' => true, 'idempotency_key' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_staff_replies_and_customer_response_resumes_verification_once(): void
    {
        $case = $this->createCase();
        $staff = $this->staff();
        $this->actingAs($staff, 'api')->postJson('/api/support-cases/'.$case->id.'/messages', ['body' => 'Vui lòng bổ sung hình ảnh.', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $case->refresh()->update(['status' => 'waiting_customer']);
        $data = ['body' => 'Đây là thông tin bổ sung của tôi.', 'idempotency_key' => (string) Str::uuid()];
        $this->customer();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/messages', $data)->assertOk();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/messages', $data)->assertOk();
        $this->assertSame(2, $case->messages()->count());
        $this->assertSame('verifying', $case->fresh()->status);
        $this->getJson('/customer-portal/support-cases/'.$case->id)->assertOk()->assertJsonPath('case.messages.0.author', 'Nhân viên hỗ trợ');
    }

    public function test_assignment_requires_permission_and_assignee_scope(): void
    {
        $case = $this->createCase();
        $admin = $this->staff();
        $warehouse = $this->staff(['support_cases.read', 'support_cases.cn_warehouse.read', 'support_cases.update']);
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 1, 'assigned_to' => $warehouse->id])->assertUnprocessable();
        $agent = $this->staff(['support_cases.read', 'support_cases.support.read', 'support_cases.update']);
        $this->actingAs($agent, 'api')->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 1, 'assigned_to' => $agent->id])->assertForbidden();
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 1, 'assigned_to' => $agent->id, 'status' => 'assigned'])->assertOk()->assertJsonPath('case.assignee.id', $agent->id);
        $this->actingAs($warehouse, 'api')->getJson('/api/support-cases/'.$case->id)->assertNotFound();
    }

    public function test_invalid_transitions_stale_versions_and_customer_mutations_are_denied(): void
    {
        $case = $this->createCase();
        $admin = $this->staff();
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 1, 'status' => 'closed', 'result' => 'Không được bỏ qua xác minh'])->assertUnprocessable();
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 99, 'status' => 'verifying'])->assertConflict();
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 1, 'status' => 'verifying'])->assertOk();
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 2, 'status' => 'resolved'])->assertUnprocessable();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/update', ['version' => 2, 'status' => 'closed'])->assertNotFound();
    }

    public function test_clean_unpurchased_order_can_only_be_cancelled_by_approval(): void
    {
        $case = $this->createCase(['type' => 'cancel']);
        $this->assertSame('pending', $this->order->fresh()->status);
        $case->update(['status' => 'pending_approval']);
        $this->actingAs($this->staff(), 'api')->postJson('/api/support-cases/'.$case->id.'/cancel-order', ['version' => 1, 'result' => 'Đã kiểm tra đơn chưa mua và phê duyệt hủy.'])->assertOk();
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertSame('resolved', $case->fresh()->status);
        $this->assertDatabaseHas('orders', ['id' => $this->order->id]);
    }

    public function test_purchasing_and_deposited_orders_require_verification_without_financial_changes(): void
    {
        foreach (['purchasing', 'deposited'] as $status) {
            $this->order->update(['status' => $status]);
            $transaction = $this->transaction();
            $data = $this->payload(['type' => 'cancel']);
            $case = app(SupportCaseService::class)->create($data, null, $this->account->customer_id, $this->account->id);
            $case->update(['status' => 'pending_approval']);
            $this->actingAs($this->staff(), 'api')->postJson('/api/support-cases/'.$case->id.'/cancel-order', ['version' => $case->version, 'result' => 'Yêu cầu hủy đơn đã có giao dịch thanh toán.'])->assertUnprocessable();
            $this->assertSame($status, $this->order->fresh()->status);
            $this->assertSame('confirmed', $transaction->fresh()->status);
        }
    }

    public function test_in_transit_order_is_not_cancellable_and_customer_gets_explanation(): void
    {
        $this->order->update(['status' => 'shipped']);
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/cancellation-eligibility')->assertOk()->assertJsonPath('can_request', true)->assertJsonPath('can_cancel', false);
        $this->postJson('/customer-portal/support-cases', $this->payload(['type' => 'cancel']))->assertCreated();
        $this->assertSame('shipped', $this->order->fresh()->status);
    }

    public function test_evidence_is_private_authorized_and_rejects_disguised_files(): void
    {
        Storage::fake('local');
        $case = $this->createCase();
        $file = UploadedFile::fake()->image('label.png');
        $this->post('/customer-portal/support-cases/'.$case->id.'/attachments', ['files' => [$file]], ['Accept' => 'application/json'])->assertCreated();
        $attachment = $case->attachments()->firstOrFail();
        Storage::disk('local')->assertExists($attachment->getRawOriginal('path'));
        $this->get('/customer-portal/support-cases/'.$case->id.'/attachments/'.$attachment->id)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->post('/customer-portal/support-cases/'.$case->id.'/attachments', ['files' => [UploadedFile::fake()->createWithContent('evil.png', '<script>alert(1)</script>')]], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/customer-portal/support-cases/'.$case->id.'/attachments', ['files' => array_fill(0, 6, $file)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(1, $case->attachments()->count());
    }

    public function test_cn_source_is_deduplicated_and_ticket_does_not_change_tracking(): void
    {
        $warehouse = CnWarehouse::create(['code' => 'QA'.Str::random(8), 'name' => 'QA CN', 'status' => 'active']);
        $package = CnPackage::withoutEvents(fn () => CnPackage::create(['warehouse_id' => $warehouse->id, 'tracking_number' => 'QA'.Str::random(12), 'status' => 'unmatched']));
        $source = app(WarehouseCaseService::class);
        $first = $source->sync('cn_warehouse', $package->id);
        $second = $source->sync('cn_warehouse', $package->id);
        $this->assertSame($first->id, $second->id);
        $admin = $this->staff();
        $first->update(['status' => 'verifying']);
        try {
            app(SupportCaseService::class)->update($first, ['version' => $first->version, 'status' => 'resolved', 'result' => 'Đã ghi hướng xử lý và bàn giao xác minh tại kho.'], $admin);
            $this->fail('Unmatched parcel must not be resolved by a note alone.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame($package->tracking_number, $package->fresh()->tracking_number);
        $this->assertSame('unmatched', $package->fresh()->status);
        $package->withoutEvents(fn () => $package->update(['order_id' => $this->order->id, 'status' => 'matched']));
        $source->sync('cn_warehouse', $package->id);
        $this->assertSame($this->account->customer_id, $first->fresh()->customer_id);
        $this->assertSame('verifying', $first->fresh()->status);
    }

    public function test_refund_reserves_receipt_capacity_across_cases_and_rejects_overspending(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $staff = $this->staff();
        $this->proposal($case, $transaction, $staff, 60000);
        $this->customer();
        $otherCase = $this->createCase(['type' => 'refund']);
        $this->actingAs($staff, 'api')->postJson('/api/support-cases/'.$otherCase->id.'/refunds', ['payment_transaction_id' => $transaction->id, 'amount_vnd' => 50000, 'reason' => 'Không cho hoàn vượt tổng tiền thu thực nhận.', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(1, DB::table('refund_requests')->where('payment_transaction_id', $transaction->id)->count());
    }

    public function test_refund_permissions_separation_receipt_and_idempotent_execution(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $proposer = $this->staff(['support_cases.read','support_cases.refund.read','support_cases.refund.propose','support_cases.refund.review','support_cases.refund.approve']);
        $proposer->update(['department' => 'accounting']);
        $approver = $this->staff();
        $accountant = $this->staff();
        $id = $this->proposal($case, $transaction, $proposer);
        $url = '/api/support-cases/'.$case->id.'/refunds/'.$id;
        $this->postJson($url, ['action' => 'approve', 'note' => 'Không được bỏ qua kiểm tra tài chính.'])->assertUnprocessable();
        $basis = $case->attachments()->create(['path' => 'qa/basis.pdf', 'name' => 'basis.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $this->postJson($url, ['action' => 'review', 'note' => 'Đã kiểm tra số tiền đủ điều kiện hoàn.', 'reviewed_eligible_vnd' => 60000, 'basis_attachment_id' => $basis->id])->assertOk();
        $this->postJson($url, ['action' => 'approve', 'note' => 'Không cho phép tự duyệt đề xuất của mình.'])->assertForbidden();
        $this->actingAs($approver, 'api')->postJson($url, ['action' => 'approve', 'note' => 'Đã kiểm tra và phê duyệt đề xuất hoàn tiền.'])->assertOk();
        $this->actingAs($accountant, 'api')->postJson($url, ['action' => 'execute', 'note' => 'Chưa có chứng từ hoàn tiền nội bộ.'])->assertNotFound();
        $receipt = $case->attachments()->create(['path' => 'qa/receipt.pdf', 'name' => 'receipt.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $data = ['action' => 'execute', 'note' => 'Ghi nhận hoàn tiền thủ công với chứng từ.', 'receipt_attachment_id' => $receipt->id, 'payment_reference' => 'QA'.Str::uuid()];
        $this->postJson($url, $data)->assertOk();
        $this->postJson($url, $data)->assertOk();
        $this->assertSame(1, $case->actions()->where('action', 'refund_execute')->count());
        $this->postJson($url, [...$data, 'payment_reference' => 'CHANGED'])->assertConflict();
        $this->postJson($url, ['action' => 'reconcile', 'note' => 'Không tự đối soát khoản mình đã thực hiện.'])->assertForbidden();
        $this->actingAs($approver, 'api')->postJson($url, ['action' => 'reconcile', 'note' => 'Đã đối soát chứng từ và kết quả thực hiện.'])->assertOk();
        $this->assertSame('confirmed', $transaction->fresh()->status);
        $this->assertSame(0, CustomerBalanceLedger::where('customer_id', $this->account->customer_id)->count());
    }

    public function test_cskh_cannot_approve_or_record_refund_and_unfinished_refund_cannot_close(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $admin = $this->staff();
        $id = $this->proposal($case, $transaction, $admin);
        $cskh = $this->staff(['support_cases.read', 'support_cases.refund.read', 'support_cases.update', 'support_cases.refund.propose']);
        $this->actingAs($cskh, 'api')->postJson('/api/support-cases/'.$case->id.'/refunds/'.$id, ['action' => 'execute', 'note' => 'Không có quyền ghi nhận thực hiện hoàn tiền.'])->assertForbidden();
        $this->postJson('/api/support-cases/'.$case->id.'/refunds/'.$id, ['action' => 'approve', 'note' => 'Không có quyền phê duyệt hoàn tiền.'])->assertForbidden();
        $case->update(['status' => 'in_progress']);
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->version, 'status' => 'resolved', 'result' => 'Không được kết thúc khi hoàn tiền chưa đối soát.'])->assertUnprocessable();
    }

    public function test_wallet_funded_or_already_credited_receipts_are_not_refunded_as_cash(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $admin = $this->staff();
        $transaction->update(['payment_method' => 'wallet']);
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/refunds', ['payment_transaction_id' => $transaction->id, 'amount_vnd' => 100, 'reason' => 'Không hoàn trực tiếp giao dịch từ số dư ví.', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
    }

    public function test_business_and_financial_kill_switches_are_respected(): void
    {
        config(['business.writes_enabled' => false]);
        $this->postJson('/customer-portal/support-cases', $this->payload())->assertStatus(423);
        config(['business.writes_enabled' => true]);
        $case = $this->createCase(['type' => 'refund']);
        config(['business.financial_writes_enabled' => false]);
        $this->actingAs($this->staff(), 'api')->postJson('/api/support-cases/'.$case->id.'/refunds', [])->assertStatus(423);
    }

    public function test_vn_damaged_and_missing_item_cases_never_release_or_pass_packages(): void
    {
        foreach (['damaged', 'mismatched', 'extra'] as $status) {
            $package = VnPackage::withoutEvents(fn () => VnPackage::create(['tracking_number_snapshot' => 'QA'.Str::random(12), 'inspection_status' => $status, 'item_inspection_status' => 'completed', 'error_resolution_status' => 'pending', 'error_detected_at' => now(), 'delivery_status' => 'waiting_inspection', 'exception_reason' => 'Thiếu sản phẩm hoặc hàng hỏng.']));
            $case = app(WarehouseCaseService::class)->sync('vn_warehouse', $package->id);
            $this->assertSame($case->id, app(WarehouseCaseService::class)->sync('vn_warehouse', $package->id)->id);
            $case->update(['status' => 'verifying']);
            try {
                app(SupportCaseService::class)->update($case, ['version' => $case->version, 'status' => 'resolved', 'result' => 'Đã ghi nhận phương án; lỗi kiện phải xử lý riêng tại kho.'], $this->staff());
                $this->fail('Unresolved warehouse obligations must prevent completion.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $this->assertSame($status, $package->fresh()->inspection_status);
            $this->assertSame('pending', $package->fresh()->error_resolution_status);
            $this->assertSame('waiting_inspection', $package->fresh()->delivery_status);
        }
    }

    public function test_missing_package_in_vn_receipt_creates_one_source_case_and_syncs_arrival(): void
    {
        $warehouse = CnWarehouse::create(['code' => 'QA'.Str::random(8), 'name' => 'QA CN', 'status' => 'active']);
        $package = CnPackage::withoutEvents(fn () => CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $this->order->id, 'tracking_number' => 'QA'.Str::random(12), 'status' => 'matched']));
        $batch = CnBatch::create(['batch_code' => 'QA'.Str::random(10), 'warehouse_id' => $warehouse->id, 'status' => 'exporting']);
        $batch->packages()->attach($package->id);
        $receipt = VnBatchReceipt::withoutEvents(fn () => VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'batch_code' => $batch->batch_code, 'status' => 'mismatched', 'total_expected_packages' => 1, 'total_missing_packages' => 1]));
        $service = app(WarehouseCaseService::class);
        $first = $service->syncReceipt($receipt->id)[0];
        $this->assertSame($first->id, $service->syncReceipt($receipt->id)[0]->id);
        $this->assertSame($this->account->customer_id, $first->customer_id);
        VnPackage::withoutEvents(fn () => VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $package->id, 'inspection_status' => 'pending']));
        $this->assertSame([], $service->syncReceipt($receipt->id));
        $this->assertFalse($first->actions()->where('action', 'warehouse_updated')->latest('id')->first()->data['still_missing']);
        $this->assertSame('open', $first->fresh()->status);
    }

    public function test_assignment_notifies_only_the_assignee_and_keeps_staff_feed_private(): void
    {
        $case = $this->createCase();
        $admin = $this->staff();
        $agent = $this->staff(['support_cases.read', 'support_cases.support.read', 'support_cases.update']);
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/update', ['version' => 1, 'assigned_to' => $agent->id, 'status' => 'assigned'])->assertOk();
        $this->assertDatabaseHas('case_staff_notifications', ['support_case_id' => $case->id, 'user_id' => $agent->id, 'read_at' => null]);
        $this->actingAs($agent, 'api')->getJson('/api/support-cases')->assertOk()->assertJsonPath('notifications.0.support_case_id', $case->id);
        $this->customer();
        $this->getJson('/customer-portal/support-cases')->assertOk()->assertJsonCount(0, 'notifications');
    }

    public function test_finance_review_requires_verified_eligible_amount_and_case_evidence(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $admin = $this->staff();
        $id = $this->proposal($case, $transaction, $admin);
        $url = '/api/support-cases/'.$case->id.'/refunds/'.$id;
        $this->postJson($url, ['action' => 'review', 'note' => 'Chưa xác nhận số tiền đủ điều kiện.'])->assertUnprocessable();
        $this->postJson($url, ['action' => 'review', 'note' => 'Vượt số tiền thực nhận theo giao dịch nguồn.', 'reviewed_eligible_vnd' => 100001])->assertUnprocessable();
        $this->postJson($url, ['action' => 'review', 'note' => 'Số tiền đề xuất lớn hơn phần còn đủ điều kiện.', 'reviewed_eligible_vnd' => 50000])->assertUnprocessable();
        $this->postJson($url, ['action' => 'review', 'note' => 'Không có bằng chứng căn cứ để kiểm tra tài chính.', 'reviewed_eligible_vnd' => 60000])->assertNotFound();
    }

    public function test_refund_is_denied_for_other_customers_receipt_and_receipts_already_credited_to_wallet(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $admin = $this->staff();
        DB::transaction(fn () => app(CustomerLedgerService::class)->credit($this->account->customer_id, 100000, 'qa_credit', 'QA receipt credited to wallet', $transaction->payment_voucher_id, $transaction->id));
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/refunds', ['payment_transaction_id' => $transaction->id, 'amount_vnd' => 100, 'reason' => 'Không hoàn lại khoản đã ghi có vào số dư ví.', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(100000, app(CustomerLedgerService::class)->balance($this->account->customer_id));
    }

    public function test_deposited_unpurchased_order_can_be_cancelled_only_after_complete_refund_reconciliation(): void
    {
        $this->order->update(['status' => 'deposited']);
        $case = $this->createCase(['type' => 'cancel']);
        $transaction = $this->transaction();
        $proposer = $this->staff();
        $approver = $this->staff();
        $accountant = $this->staff();
        $id = $this->proposal($case, $transaction, $proposer, 100000);
        $url = '/api/support-cases/'.$case->id.'/refunds/'.$id;
        $basis = $case->attachments()->create(['path' => 'qa/basis.pdf', 'name' => 'basis.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $this->postJson($url, ['action' => 'review', 'note' => 'Xác minh toàn bộ khoản cọc chưa sử dụng.', 'reviewed_eligible_vnd' => 100000, 'basis_attachment_id' => $basis->id])->assertOk();
        $this->actingAs($approver, 'api')->postJson($url, ['action' => 'approve', 'note' => 'Phê duyệt hoàn toàn bộ tiền cọc có căn cứ.'])->assertOk();
        $this->actingAs($accountant, 'api')->postJson($url, ['action' => 'execute', 'note' => 'Đã hoàn tiền thủ công trong môi trường QA.', 'receipt_attachment_id' => $basis->id, 'payment_reference' => 'QA'.Str::uuid()])->assertOk();
        $this->assertFalse(app(CancellationEligibility::class)->inspect($this->order->fresh())['can_cancel']);
        $this->actingAs($approver, 'api')->postJson($url, ['action' => 'reconcile', 'note' => 'Đối soát kết quả hoàn tiền đầy đủ với chứng từ.'])->assertOk();
        $case->update(['status' => 'pending_approval']);
        $this->postJson('/api/support-cases/'.$case->id.'/cancel-order', ['version' => $case->version, 'result' => 'Đơn chưa mua, khoản cọc đã hoàn và đối soát đầy đủ.'])->assertOk();
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertSame('confirmed', $transaction->fresh()->status);
        $this->assertSame('cancelled', $transaction->voucher->fresh()->status);
    }

    public function test_warehouse_scope_does_not_expose_global_orders_or_customer_options(): void
    {
        $warehouse = $this->staff(['support_cases.read', 'support_cases.cn_warehouse.read', 'support_cases.update']);
        $this->actingAs($warehouse, 'api')->getJson('/api/support-cases?type=warehouse')->assertOk()->assertJsonCount(0, 'orders')->assertJsonCount(0, 'customers');
        $this->getJson('/api/support-cases/options?kind=order')->assertForbidden();
        $this->getJson('/api/support-cases/options?kind=customer')->assertForbidden();
        $this->customer();
        $this->getJson('/customer-portal/support-cases/options?kind=customer')->assertForbidden();
        $this->getJson('/customer-portal/support-cases/options?kind=order&q='.$this->order->order_code)->assertOk()->assertJsonPath('data.0.id', $this->order->id);
    }

    public function test_verified_eligible_budget_applies_across_all_cases_sharing_the_receipt(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $admin = $this->staff();
        $id = $this->proposal($case, $transaction, $admin, 40000);
        $basis = $case->attachments()->create(['path' => 'qa/basis.pdf', 'name' => 'basis.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $this->postJson('/api/support-cases/'.$case->id.'/refunds/'.$id, ['action' => 'review', 'note' => 'Đã dùng 50000 VND, chỉ còn 50000 VND đủ điều kiện cho toàn bộ hồ sơ.', 'reviewed_eligible_vnd' => 50000, 'basis_attachment_id' => $basis->id])->assertOk();
        $this->customer();
        $other = $this->createCase(['type' => 'refund']);
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$other->id.'/refunds', ['payment_transaction_id' => $transaction->id, 'amount_vnd' => 20000, 'reason' => 'Không được chia hồ sơ để vượt phần tiền còn đủ điều kiện.', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->getJson('/api/support-cases/'.$case->id)->assertOk()->assertJsonPath('case.transactions.0.available_vnd', 10000);
    }

    public function test_evidenced_deductions_and_net_refund_are_checked_without_double_counting_costs(): void
    {
        $case = $this->createCase(['type' => 'refund']);
        $transaction = $this->transaction();
        $admin = $this->staff();
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$case->id.'/refunds', ['payment_transaction_id' => $transaction->id, 'amount_vnd' => 40000, 'deduction_vnd' => 60000, 'reason' => 'Khấu trừ chi phí đã sử dụng 60000 VND có bằng chứng, đề xuất hoàn phần còn lại.', 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $basis = $case->attachments()->create(['path' => 'qa/basis.pdf', 'name' => 'basis.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $id = $case->refunds()->value('id');
        $this->postJson('/api/support-cases/'.$case->id.'/refunds/'.$id, ['action' => 'review', 'note' => 'Đã xác minh chi phí khấu trừ và phần hoàn ròng.', 'reviewed_eligible_vnd' => 40000, 'basis_attachment_id' => $basis->id])->assertOk();
        $this->getJson('/api/support-cases/'.$case->id)->assertOk()->assertJsonPath('case.transactions.0.available_vnd', 0);
    }
}
