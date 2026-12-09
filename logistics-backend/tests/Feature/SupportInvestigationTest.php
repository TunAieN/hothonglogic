<?php

namespace Tests\Feature;

use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTracking;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Support\CaseCustomerProgress;
use App\Services\Support\CaseEvidenceService;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\CaseInvestigationService;
use App\Services\Support\CaseProcedureService;
use App\Services\Support\SupportCaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportInvestigationTest extends TestCase
{
    use DatabaseTransactions;

    private $customer;

    private $actor;

    private $order;

    private $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::create(['code' => 'QA-INV-'.Str::random(10), 'name' => 'Investigation QA', 'phone' => '0900000000', 'status' => 'active']);
        $role = Role::create(['key' => 'qa_inv_'.Str::random(10), 'name' => 'Investigation QA '.Str::random(8), 'permissions' => ['all']]);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->order = Order::create(['customer_id' => $this->customer->id, 'order_code' => 'QA-INV-'.Str::random(12), 'status' => 'awaiting_deposit', 'total_amount' => 0]);
        $this->case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'order', 'title' => 'Investigation read through QA', 'description' => 'Isolated source observations and rules.', 'order_id' => $this->order->id, 'idempotency_key' => (string) Str::uuid()], $this->actor, $this->customer->id, null);
    }

    private function inspect(): array
    {
        return app(CaseInvestigationService::class)->inspect($this->case->fresh(), $this->actor->fresh('role'));
    }

    private function parcel(): CnPackage
    {
        $warehouse = CnWarehouse::create(['code' => 'QA-INV-'.Str::random(12), 'name' => 'QA source warehouse', 'status' => 'active']);

        return CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $this->order->id, 'tracking_number' => 'QA-INV-'.Str::random(12), 'status' => 'matched', 'received_at' => now()]);
    }

    private function vietnam(CnPackage $cn): VnPackage
    {
        $batch = CnBatch::create(['warehouse_id' => $cn->warehouse_id, 'batch_code' => 'QA-INV-'.Str::random(12), 'status' => 'exporting', 'departed_at' => now()]);
        $batch->packages()->attach($cn->id);
        $warehouse = VnWarehouse::create(['code' => 'QA-INV-'.Str::random(12), 'name' => 'QA VN', 'status' => 'active']);
        $receipt = VnBatchReceipt::withoutEvents(fn () => VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $warehouse->id, 'batch_code' => $batch->batch_code, 'status' => 'checking', 'total_expected_packages' => 1, 'total_received_packages' => 1]));

        return VnPackage::withoutEvents(fn () => VnPackage::create(['cn_batch_id' => $batch->id, 'vn_batch_receipt_id' => $receipt->id, 'cn_package_id' => $cn->id, 'tracking_number_snapshot' => $cn->tracking_number, 'inspection_status' => 'pending', 'physical_condition' => 'normal', 'scanned_at' => now()]));
    }

    public static function paymentCases(): array
    {
        return ['unpaid' => [0, 'waiting_payment'], 'partial' => [500000, 'partial_paid'], 'full' => [600000, 'paid']];
    }

    #[DataProvider('paymentCases')]
    public function test_before_purchase_uses_actual_confirmed_receipts_and_never_changes_them(int $paid, string $status): void
    {
        $voucher = PaymentVoucher::create(['voucher_code' => 'QA-INV-'.Str::random(12), 'customer_id' => $this->customer->id, 'order_id' => $this->order->id, 'voucher_type' => 'deposit', 'status' => $status, 'total_amount' => 600000, 'paid_amount' => $paid]);
        if ($paid) {
            PaymentTransaction::create(['transaction_code' => 'QA-INV-'.Str::random(12), 'payment_voucher_id' => $voucher->id, 'amount' => $paid, 'payment_method' => 'sepay', 'received_at' => now(), 'status' => 'confirmed']);
        }
        $before = $voucher->fresh()->getAttributes();
        $result = $this->inspect();
        $this->assertSame('before_purchase', $result['guidance']['stage']);
        $this->assertSame($paid, $result['finance']['confirmed_vnd']);
        $this->assertSame($paid, $result['finance']['available_vnd']);
        $this->assertSame(600000 - $paid, $result['finance']['outstanding_vnd']);
        $this->assertSame($before, $voucher->fresh()->getAttributes());
        $this->assertSame(1, $this->case->fresh()->version);
        $this->assertSame('source_record', $result['finance']['vouchers'][0]['source']['verification']);
    }

    public function test_confirmed_purchase_with_multiple_skus_shops_and_trackings_is_not_collapsed(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $item = OrderItem::create(['order_id' => $this->order->id, 'product_name' => 'QA SKU '.$i, 'quantity' => 5, 'color' => 'Red', 'size' => 'L']);
            $purchase = TaobaoPurchaseOrder::create(['order_id' => $this->order->id, 'platform' => $i ? '1688' : 'taobao', 'external_order_code' => 'QA-'.Str::random(12), 'shop_name' => 'QA Shop '.$i, 'status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $this->actor->id]);
            $purchase->items()->create(['order_item_id' => $item->id, 'quantity' => 3]);
            OrderTracking::create(['order_id' => $this->order->id, 'tracking_number' => 'QA-'.Str::random(12), 'carrier' => 'QA Carrier']);
            $this->parcel();
        }
        $result = $this->inspect();
        $this->assertCount(2, $result['items']);
        $this->assertCount(2, $result['purchases']);
        $this->assertCount(2, $result['trackings']);
        $this->assertCount(2, $result['cn_packages']);
        $this->assertSame(3, $result['items'][0]['purchased_quantity']);
        $this->assertSame('china_warehouse', $result['guidance']['stage']);
        $this->assertContains('cancel_order', array_column($result['guidance']['blocked_actions'], 'key'));
    }

    public function test_confirmed_purchase_without_tracking_requires_shop_verification(): void
    {
        TaobaoPurchaseOrder::create(['order_id' => $this->order->id, 'platform' => 'taobao', 'external_order_code' => 'QA-'.Str::random(12), 'status' => 'confirmed', 'confirmed_at' => now()]);
        $result = $this->inspect();
        $this->assertSame('purchased', $result['guidance']['stage']);
        $this->assertSame('shop_verification', $result['guidance']['suggested_work'][0]['kind']);
        $this->assertSame('sales', $result['guidance']['suggested_work'][0]['department']);
    }

    public function test_international_observation_and_conflict_preserve_both_sources(): void
    {
        $cn = $this->parcel();
        $batch = CnBatch::create(['warehouse_id' => $cn->warehouse_id, 'batch_code' => 'QA-'.Str::random(12), 'status' => 'exporting', 'departed_at' => now()]);
        $batch->packages()->attach($cn->id);
        $result = $this->inspect();
        $this->assertSame('international', $result['guidance']['stage']);
        $this->assertEmpty($result['conflicts']);
        $this->assertSame('source_observed', $result['guidance']['certainty']);
        $this->assertSame('awaiting_deposit', $this->order->fresh()->status);
        $this->assertSame('exporting', $batch->fresh()->status);
    }

    public function test_vietnam_receipt_shows_exact_missing_ids_and_latest_source_without_writes(): void
    {
        $cn = $this->parcel();
        $vn = $this->vietnam($cn);
        $missing = $this->parcel();
        $batch = $vn->cnBatch;
        $batch->packages()->attach($missing->id);
        $result = $this->inspect();
        $this->assertSame('vietnam_warehouse', $result['guidance']['stage']);
        $this->assertSame($missing->id, $result['receipts'][0]['missing'][0]['id']);
        $this->assertStringContainsString('chưa kết luận', $result['receipts'][0]['missing'][0]['state']);
        $vn->update(['delivery_status' => 'delivered']);
        $this->assertSame('delivered', $this->inspect()['guidance']['stage']);
        $this->assertSame(1, $this->case->fresh()->version);
    }

    public function test_financial_mismatch_is_explicit_and_does_not_authorize_refund(): void
    {
        PaymentVoucher::create(['voucher_code' => 'QA-'.Str::random(12), 'customer_id' => $this->customer->id, 'order_id' => $this->order->id, 'voucher_type' => 'deposit', 'status' => 'paid', 'total_amount' => 100000, 'paid_amount' => 100000]);
        $result = $this->inspect();
        $this->assertTrue($result['finance']['payment_mismatch']);
        $this->assertNotEmpty($result['conflicts']);
        $this->assertContains('propose_refund', array_column($result['guidance']['blocked_actions'], 'key'));
    }

    public function test_missing_data_is_not_invented_from_order_status(): void
    {
        $this->order->update(['status' => 'shipped']);
        $result = $this->inspect();
        $this->assertSame('unknown', $result['guidance']['stage']);
        $this->assertStringContainsString('Chưa đủ dữ liệu', $result['guidance']['reason']);
        $this->assertNull($result['finance']['exchange_rate']);
        $this->assertNull($result['finance']['product_total_vnd']);
    }

    public function test_finance_permission_and_customer_response_do_not_expose_investigation(): void
    {
        $this->actor->role->update(['permissions' => ['support_cases.read', 'support_cases.cancel.read']]);
        $this->assertNull($this->inspect()['finance']);
        $this->assertEmpty($this->inspect()['guidance']['allowed_actions']);
        $account = CustomerAccount::create(['customer_id' => $this->customer->id, 'email' => 'qa-inv-'.Str::random(10).'@example.test', 'password' => 'qa-only-password', 'status' => 'active']);
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)])->getJson('/customer-portal/support-cases/'.$this->case->id)->assertOk()->assertJsonMissingPath('case.investigation');
        $this->actor->role->update(['permissions' => ['support_cases.read']]);
        $this->actingAs($this->actor->fresh('role'), 'api')->getJson('/api/support-cases/'.$this->case->id)->assertNotFound();
    }

    public function test_source_evidence_can_be_linked_once_privately_and_selected_as_resolution_basis(): void
    {
        Storage::fake('local');
        $vn = $this->vietnam($this->parcel());
        $content = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP+0AAAAASUVORK5CYII=');
        Storage::disk('local')->put('qa/inspection.png', $content);
        $source = $vn->evidences()->create(['disk' => 'local', 'file_path' => 'qa/inspection.png', 'original_name' => 'inspection.png', 'mime_type' => 'image/png', 'file_size' => strlen($content), 'evidence_type' => 'inspection', 'created_by' => $this->actor->id]);
        $this->assertSame($source->id, $this->inspect()['source_evidence'][0]['id']);
        $first = app(CaseEvidenceService::class)->linkWarehouse($this->case, $source->id, $this->actor);
        $second = app(CaseEvidenceService::class)->linkWarehouse($this->case, $source->id, $this->actor);
        $this->assertSame($first->id, $second->id);
        $this->assertTrue($first->internal);
        $this->assertSame($content, Storage::disk('local')->get($first->path));
        $this->assertSame(1, $this->case->attachments()->count());
        $resolution = app(CaseHandlingService::class)->resolution($this->case, ['action' => 'propose', 'version' => 0, 'root_cause' => 'damage', 'responsible_party' => 'unknown', 'plan' => 'investigate', 'findings' => 'Review warehouse source photograph before deciding responsibility', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $first->id], $this->actor);
        $this->assertSame($first->id, $resolution->evidence_attachment_id);
    }

    public function test_cannot_link_unrelated_warehouse_evidence(): void
    {
        $vn = $this->vietnam($this->parcel());
        $cn = $vn->cnPackage;
        $cn->update(['order_id' => null]);
        $source = $vn->evidences()->create(['disk' => 'local', 'file_path' => 'qa/private.png', 'original_name' => 'private.png', 'mime_type' => 'image/png', 'file_size' => 10, 'evidence_type' => 'inspection']);
        $this->actingAs($this->actor, 'api')->postJson('/api/support-cases/'.$this->case->id.'/warehouse-evidence', ['source_id' => $source->id])->assertNotFound();
        $this->assertSame(0, $this->case->attachments()->count());
    }

    public function test_wrong_department_is_rejected_and_waiting_progress_is_publicly_sanitized(): void
    {
        $this->actor->update(['department' => 'accounting']);
        // A Super Admin can now receive across departments. Keep the negative test about a native employee.
        $role = Role::create(['key' => 'qa_native_accountant_'.Str::random(10), 'name' => 'QA native accountant', 'permissions' => ['support_cases.read', 'support_cases.update', 'support_cases.refund.read']]);
        $accountant = User::factory()->create(['role_id' => $role->id, 'department' => 'accounting', 'status' => 'active']);
        $body = ['idempotency_key' => (string) Str::uuid(), 'kind' => 'shop_verification', 'title' => 'INTERNAL shop verification', 'department' => 'sales', 'assigned_to' => $accountant->id];
        $this->actingAs($this->actor, 'api')->postJson('/api/support-cases/'.$this->case->id.'/work-items', $body)->assertUnprocessable();
        unset($body['assigned_to']);
        $work = app(CaseHandlingService::class)->work($this->case, $body, $this->actor);
        $work->update(['status' => 'waiting_shop', 'result' => 'PRIVATE supplier cost']);
        $progress = app(CaseCustomerProgress::class)->describe($this->case);
        $this->assertSame('working_with_source', $progress['state']);
        $this->assertStringNotContainsString('INTERNAL', json_encode($progress));
        $this->assertStringNotContainsString('PRIVATE', json_encode($progress));
        $g = $this->inspect()['guidance'];
        $this->assertSame(1, $g['workflow_step']);
        $this->assertNotEmpty($g['waiting_for']);
    }

    public function test_resolution_validation_has_actionable_vietnamese_errors(): void
    {
        $this->actingAs($this->actor, 'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution', ['action' => 'propose', 'version' => 0])->assertUnprocessable()
            ->assertJsonPath('errors.findings.0', 'Vui lòng nhập kết quả xác minh và căn cứ.')
            ->assertJsonPath('errors.evidence_attachment_id.0', 'Vui lòng chọn chứng cứ cho phương án xử lý.');
    }

    public function test_inline_upload_returns_private_ids_and_same_file_retry_reuses_evidence(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->image('inspection.png');
        $url = '/api/support-cases/'.$this->case->id.'/attachments';
        $first = $this->actingAs($this->actor, 'api')->post($url, ['files' => [$file], 'internal' => true, 'evidence_category' => 'inspection'], ['Accept' => 'application/json'])->assertCreated();
        $second = $this->post($url, ['files' => [$file], 'internal' => true, 'evidence_category' => 'inspection'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame($first->json('attachments.0.id'), $second->json('attachments.0.id'));
        $this->assertTrue($second->json('attachments.0.internal'));
        $this->assertSame(1, $this->case->attachments()->count());
    }

    public static function procedureBranches(): array
    {
        return [
            ['cancel', 'order', 'before_purchase', []],
            ['cancel', 'order', 'purchased', ['sales']],
            ['cancel', 'order', 'dispatched', ['sales', 'operations']],
            ['cancel', 'order', 'china_warehouse', ['china_warehouse', 'sales']],
            ['cancel', 'order', 'last_mile', ['operations', 'sales']],
            ['cancel', 'order', 'international', ['operations', 'china_warehouse', 'sales']],
            ['cancel', 'order', 'vietnam_warehouse', ['vietnam_warehouse', 'sales']],
            ['cancel', 'order', 'delivered', ['customer_service', 'sales']],
            ['cn_warehouse', 'tracking_mismatch', 'cn_unmatched', ['china_warehouse']],
            ['vn_warehouse', 'missing_package', 'package_reconciliation', ['vietnam_warehouse', 'operations']],
            ['vn_warehouse', 'damaged', 'damage_inspection', ['vietnam_warehouse', 'operations', 'sales']],
            ['vn_warehouse', 'missing', 'item_reconciliation', ['vietnam_warehouse', 'sales']],
            ['support', 'damaged', 'customer_report', ['customer_service', 'sales']],
            ['refund', 'payment', 'financial_review', []],
        ];
    }

    #[DataProvider('procedureBranches')]
    public function test_each_incident_has_its_own_department_sequence(string $type, string $category, string $stage, array $expected): void
    {
        $case = new SupportCase(['type' => $type, 'category' => $category]);
        $steps = app(CaseProcedureService::class)->verificationSteps($case, $stage);
        $this->assertSame($expected, array_column($steps, 'department'));
        foreach ($steps as $step) {
            $this->assertNotEmpty($step['instruction']);
            $this->assertNotEmpty($step['evidence']);
            $this->assertNotEmpty($step['completion']);
        }
    }

    private function procedureActor(string $department, array $extra = []): User
    {
        $role = Role::create(['key' => 'qa_proc_'.Str::random(10), 'name' => 'QA procedure '.Str::random(8), 'permissions' => ['support_cases.read', 'support_cases.cancel.read', 'support_cases.update', ...($department === 'vietnam_warehouse' ? ['support_cases.vn_warehouse.read'] : ($department === 'china_warehouse' ? ['support_cases.cn_warehouse.read'] : [])), ...$extra]]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'department' => $department]);
    }

    public function test_vietnam_cancel_allows_parallel_verification_but_waits_for_both_and_keeps_department_permissions(): void
    {
        $this->vietnam($this->parcel());
        $this->order->update(['status' => 'receiving']);
        $cskh = $this->procedureActor('customer_service', ['support_cases.assign']);
        $warehouse = $this->procedureActor('vietnam_warehouse');
        $sales = $this->procedureActor('sales');
        $url = '/api/support-cases/'.$this->case->id;
        $evidence = $this->case->attachments()->create(['path' => 'qa/procedure.pdf', 'name' => 'verified.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $this->assertEmpty($this->inspect()['conflicts']);
        $this->assertSame('intake', $this->inspect()['procedure']['current']);
        $this->actingAs($cskh, 'api')->postJson($url.'/work-items', ['idempotency_key' => (string) Str::uuid(), 'kind' => 'warehouse_verification', 'department' => 'vietnam_warehouse', 'title' => 'Locate parcel and confirm hold', 'details' => ['procedure_step' => 'warehouse_check']])->assertUnprocessable();
        app(SupportCaseService::class)->update($this->case, ['version' => $this->case->fresh()->version, 'status' => 'verifying', 'assigned_to' => $cskh->id], $this->actor);
        $this->assertTrue(collect($this->inspect()['procedure']['steps'])->firstWhere('key', 'shop_check')['unlocked']);
        $this->postJson($url.'/work-items', ['idempotency_key' => (string) Str::uuid(), 'kind' => 'warehouse_verification', 'department' => 'vietnam_warehouse', 'assigned_to' => $warehouse->id, 'title' => 'Locate parcel and confirm hold', 'details' => ['procedure_step' => 'warehouse_check']])->assertOk();
        $work = CaseWorkItem::where('support_case_id', $this->case->id)->firstOrFail();
        $complete = ['version' => 1, 'status' => 'completed', 'result' => 'Verified actual parcel position and hold capability', 'evidence_attachment_id' => $evidence->id];
        $this->postJson($url.'/work-items/'.$work->id, $complete)->assertForbidden();
        $this->actingAs($warehouse, 'api')->postJson($url.'/work-items/'.$work->id, [...$complete, 'evidence_attachment_id' => null])->assertUnprocessable();
        $this->postJson($url.'/work-items/'.$work->id, $complete)->assertOk();
        $this->assertSame('shop_check', $this->inspect()['procedure']['current']);
        $this->assertNotNull($this->inspect()['procedure']['steps'][1]['work'][0]['completed_at']);
        $resolution = ['action' => 'propose', 'version' => 0, 'root_cause' => 'customer_request', 'responsible_party' => 'unknown', 'plan' => 'return', 'findings' => 'Verified request and scope for returning the item', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $evidence->id];
        $this->actingAs($cskh, 'api')->postJson($url.'/resolution', $resolution)->assertUnprocessable();
        $this->postJson($url.'/work-items', ['idempotency_key' => (string) Str::uuid(), 'kind' => 'shop_verification', 'department' => 'sales', 'assigned_to' => $sales->id, 'title' => 'Ask shop about return', 'details' => ['procedure_step' => 'shop_check']])->assertOk();
        $shop = CaseWorkItem::where('support_case_id', $this->case->id)->where('kind', 'shop_verification')->firstOrFail();
        $this->actingAs($sales, 'api')->postJson($url.'/work-items/'.$shop->id, [...$complete, 'result' => 'Shop confirmed return terms in correspondence'])->assertOk();
        $this->postJson($url.'/resolution', $resolution)->assertForbidden();
        $this->actingAs($cskh, 'api')->postJson($url.'/resolution', $resolution)->assertOk();
        $this->assertNull(CaseResolution::where('support_case_id', $this->case->id)->first()->approved_by);
        $this->assertSame('approval', $this->inspect()['procedure']['current']);
        $r = CaseResolution::where('support_case_id', $this->case->id)->firstOrFail();
        $this->actingAs($this->actor, 'api')->postJson($url.'/resolution', ['action' => 'approve', 'version' => $r->version, 'evidence_attachment_id' => $evidence->id])->assertOk();
        $this->assertSame('goods_execution', $this->inspect()['procedure']['current']);
        $this->actingAs($cskh, 'api')->postJson($url.'/work-items', ['idempotency_key' => (string) Str::uuid(), 'kind' => 'return', 'department' => 'vietnam_warehouse', 'assigned_to' => $warehouse->id, 'title' => 'Return parcel with source evidence', 'details' => ['procedure_step' => 'goods_execution']])->assertOk();
        $goods = CaseWorkItem::where('support_case_id', $this->case->id)->where('kind', 'return')->firstOrFail();
        $this->actingAs($warehouse, 'api')->postJson($url.'/work-items/'.$goods->id, $complete)->assertUnprocessable();
        $this->postJson($url.'/work-items/'.$goods->id, [...$complete, 'external_reference' => 'QA-RETURN-RECEIPT'])->assertOk();
        $this->assertSame('conclusion', $this->inspect()['procedure']['current']);
        $this->assertSame('receiving', $this->order->fresh()->status);
        $this->assertSame(0, $this->case->refunds()->count());
    }
}
