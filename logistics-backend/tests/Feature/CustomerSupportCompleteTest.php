<?php

namespace Tests\Feature;

use App\Models\CaseWorkItem;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportCatalog;
use App\Services\Support\SupportRequestContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CustomerSupportCompleteTest extends TestCase
{
    use DatabaseTransactions;

    private CustomerAccount $account;

    private Order $order;

    private OrderItem $item;

    private User $actor;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::create(['code' => 'QA-CS12-'.Str::random(9), 'name' => 'QA customer support 12 groups', 'email' => Str::uuid().'@example.test', 'phone' => '+849'.random_int(10000000, 99999999), 'status' => 'active']);
        $this->account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => 'QAonly123456', 'status' => 'active', 'email_verified_at' => now()]);
        $this->order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-CS12-'.Str::random(12), 'status' => 'awaiting_deposit', 'total_amount' => 0]);
        $this->item = OrderItem::create(['order_id' => $this->order->id, 'product_name' => 'QA SKU', 'quantity' => 5, 'color' => 'Red', 'size' => 'L', 'note' => 'Original source note']);
        $role = Role::create(['key' => 'qa_cs12_'.Str::random(9), 'name' => 'QA CS12', 'permissions' => ['all']]);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->approver = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }

    private function customer(): void
    {
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
    }

    private function create(string $group = 'consultation', array $context = []): SupportCase
    {
        $this->customer();
        $catalog = app(SupportCatalog::class)->groups();
        $id = $this->postJson('/customer-portal/support-cases', ['type' => $catalog[$group]['type'], 'category' => $group, 'order_id' => $catalog[$group]['order_required'] ? $this->order->id : null, 'title' => 'QA support request '.$group, 'description' => 'Actual isolated database support request details.', 'request_context' => $context, 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('id');

        return SupportCase::findOrFail($id);
    }

    public static function requestGroups(): array
    {
        return array_map(fn ($key) => [$key], ['consultation', 'cancel', 'order_change', 'delivery_change', 'payment_issue', 'refund', 'fee_dispute', 'delivery_delay', 'not_received', 'item_claim', 'return_exchange', 'account_service']);
    }

    #[DataProvider('requestGroups')]
    public function test_all_twelve_groups_accept_real_owned_context_and_keep_requests_independent(string $group): void
    {
        $context = match ($group) {
            'order_change' => ['order_item_id' => $this->item->id, 'requested_color' => 'Blue'], 'delivery_change' => ['delivery_method' => 'delivery'], 'item_claim' => ['order_item_id' => $this->item->id, 'issue_type' => 'missing', 'affected_quantity' => 2, 'received_quantity' => 3], default => []
        };
        $case = $this->create($group, $context);
        $this->getJson('/customer-portal/support-cases/'.$case->id)->assertOk()->assertJsonPath('case.group', $group);
        $this->assertEquals($context, $this->getJson('/customer-portal/support-cases/'.$case->id)->json('case.request_context'));
        $this->assertSame('open', $case->status);
        $this->assertSame(0, $case->workItems()->count());
        $this->assertSame(0, $case->refunds()->count());
        $this->assertSame('awaiting_deposit', $this->order->fresh()->status);
    }

    public function test_customer_context_cannot_reference_other_customers_order_or_item(): void
    {
        $other = Customer::create(['code' => 'QA-OTHER-'.Str::random(9), 'name' => 'Other customer', 'phone' => '0900000000', 'status' => 'active']);
        $order = Order::create(['customer_id' => $other->id, 'order_code' => 'QA-OTHER-'.Str::random(9), 'status' => 'pending', 'total_amount' => 0]);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Private other SKU', 'quantity' => 1]);
        $this->customer();
        $this->getJson('/customer-portal/support-cases/request-options?order_id='.$order->id)->assertNotFound();
        $this->postJson('/customer-portal/support-cases', ['type' => 'support', 'category' => 'item_claim', 'order_id' => $this->order->id, 'request_context' => ['order_item_id' => $item->id, 'issue_type' => 'missing', 'affected_quantity' => 1], 'title' => 'Owned order but unrelated SKU', 'description' => 'Do not accept another customers SKU as source.', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $options = $this->getJson('/customer-portal/support-cases/request-options?order_id='.$this->order->id)->assertOk()->json();
        $this->assertSame([$this->item->id], array_column($options['items'], 'id'));
        $this->assertStringNotContainsString('Private other SKU', json_encode($options));
    }

    private function intake(SupportCase $case): void
    {
        $this->actingAs($this->actor, 'api');
        app(SupportCaseService::class)->update($case, ['version' => $case->fresh()->version, 'assigned_to' => $this->actor->id, 'status' => 'verifying'], $this->actor);
    }

    public function test_advice_has_no_financial_approval_and_request_info_reply_is_real_and_idempotent(): void
    {
        $case = $this->create();
        $this->intake($case);
        $this->getJson('/api/customer-support/'.$case->id)->assertOk()->assertJsonPath('case.investigation.procedure.steps.1.key', 'conclusion');
        $payload = ['version' => $case->fresh()->version, 'body' => 'Vui lòng bổ sung thông tin cần được tư vấn.', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/support-cases/'.$case->id.'/request-info', $payload)->assertOk();
        $this->postJson('/api/support-cases/'.$case->id.'/request-info', $payload)->assertOk();
        $this->assertSame(1, $case->messages()->count());
        $this->assertSame('waiting_customer', $case->fresh()->status);
        $this->customer();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/messages', ['body' => 'Đây là thông tin bổ sung của tôi.', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame('verifying', $case->fresh()->status);
    }

    private function publish(SupportCase $case, bool $acceptance = true): array
    {
        $this->actingAs($this->actor, 'api');

        return $this->postJson('/api/support-cases/'.$case->id.'/publish-plan', ['version' => $case->fresh()->version, 'summary' => 'Phương án công khai dựa trên xác minh của các bộ phận.', 'requires_acceptance' => $acceptance, 'idempotency_key' => (string) Str::uuid()])->assertOk()->json('plan');
    }

    public function test_customer_accepts_only_current_public_plan_and_closure_does_not_bypass_decision(): void
    {
        $case = $this->create();
        $this->intake($case);
        $plan = $this->publish($case);
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'resolved', 'result' => 'Cannot close before customer confirmation'])->assertUnprocessable();
        $this->customer();
        $data = ['plan_id' => $plan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/plan-decision', $data)->assertOk()->assertJsonPath('plan.state', 'accept');
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/plan-decision', $data)->assertOk();
        $this->assertSame(1, $case->actions()->where('action', 'plan_customer_decision')->count());
        $this->publish($case);
        $this->customer();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/plan-decision', $data)->assertConflict();
    }

    private function worker(string $department): User
    {
        $role = Role::create(['key' => 'qa_cs_work_'.Str::random(8), 'name' => 'QA assigned work '.Str::random(8), 'permissions' => ['support_cases.read', 'support_cases.vn_warehouse.read', 'support_cases.update']]);

        return User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'department' => $department]);
    }

    public function test_assigned_warehouse_staff_can_claim_and_complete_work_without_reading_full_cskh_case_or_financial_files(): void
    {
        Storage::fake('local');
        $case = $this->create();
        $this->intake($case);
        $id = $this->postJson('/api/support-cases/'.$case->id.'/work-items', ['kind' => 'warehouse_verification', 'department' => 'vietnam_warehouse', 'title' => 'Verify parcel location from actual source', 'required' => true, 'idempotency_key' => (string) Str::uuid()])->assertOk()->json('work.id');
        $id ??= $case->workItems()->firstOrFail()->id;
        $sensitive = $case->attachments()->create(['path' => 'qa/private-finance.pdf', 'name' => 'private-finance.pdf', 'mime' => 'application/pdf', 'size' => 25, 'internal' => true, 'user_id' => $this->actor->id]);
        $worker = $this->worker('vietnam_warehouse');
        $wrong = $this->worker('china_warehouse');
        $this->actingAs($wrong, 'api')->getJson('/api/support-cases/my-work/'.$id)->assertNotFound();
        $this->actingAs($worker, 'api')->getJson('/api/support-cases/'.$case->id)->assertNotFound();
        $this->getJson('/api/support-cases/my-work/'.$id)->assertOk()->assertJsonMissing(['messages'])->assertJsonMissing(['private-finance.pdf']);
        $this->postJson('/api/support-cases/my-work/'.$id.'/claim', ['version' => 1])->assertOk();
        $this->postJson('/api/support-cases/my-work/'.$id.'/claim', ['version' => 1])->assertConflict();
        $this->postJson('/api/support-cases/my-work/'.$id.'/update', ['version' => 2, 'status' => 'completed', 'result' => 'Verified warehouse position and hold condition', 'evidence_attachment_id' => $sensitive->id])->assertForbidden();
        $upload = $this->post('/api/support-cases/my-work/'.$id.'/attachments', ['files' => [UploadedFile::fake()->createWithContent('verified.pdf', "%PDF-1.4\nreal QA evidence")]], ['Accept' => 'application/json'])->assertCreated();
        $proof = $upload->json('attachments.0.id');
        $this->postJson('/api/support-cases/my-work/'.$id.'/update', ['version' => 2, 'status' => 'completed', 'result' => 'Verified actual location with private QA evidence', 'evidence_attachment_id' => $proof])->assertOk();
        $this->get('/api/support-cases/my-work/'.$id.'/evidence')->assertOk();
        $this->assertSame('verifying', $case->fresh()->status);
        $this->assertSame('completed', CaseWorkItem::findOrFail($id)->status);
    }

    public function test_source_update_needs_approval_customer_acceptance_and_actual_requested_source_change(): void
    {
        $case = $this->create('order_change', ['order_item_id' => $this->item->id, 'requested_color' => 'Blue']);
        $this->intake($case);
        $proof = $case->attachments()->create(['path' => 'qa/source.pdf', 'name' => 'source.pdf', 'mime' => 'application/pdf', 'size' => 20, 'internal' => true]);
        CaseWorkItem::create(['support_case_id' => $case->id, 'created_by' => $this->actor->id, 'kind' => 'shop_verification', 'department' => 'sales', 'title' => 'Verified source change conditions', 'status' => 'completed', 'result' => 'Shop checked current purchase status and variant', 'evidence_attachment_id' => $proof->id, 'idempotency_key' => (string) Str::uuid()]);
        $this->postJson('/api/support-cases/'.$case->id.'/resolution', ['action' => 'propose', 'version' => 0, 'root_cause' => 'customer_request', 'responsible_party' => 'unknown', 'plan' => 'source_update', 'findings' => 'Verified requested colour and purchase conditions', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $proof->id])->assertOk();
        $this->actingAs($this->approver, 'api')->postJson('/api/support-cases/'.$case->id.'/resolution', ['action' => 'approve', 'version' => 1])->assertOk();
        $create = ['kind' => 'source_update', 'department' => 'sales', 'title' => 'Apply verified variant at source', 'details' => ['procedure_step' => 'source_execution'], 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/support-cases/'.$case->id.'/work-items', $create)->assertUnprocessable();
        $plan = $this->publish($case, false);
        $this->assertTrue($plan['requires_acceptance']);
        $this->customer();
        $this->postJson('/customer-portal/support-cases/'.$case->id.'/plan-decision', ['plan_id' => $plan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($this->actor, 'api')->postJson('/api/support-cases/'.$case->id.'/work-items', $create)->assertOk();
        $work = $case->workItems()->where('kind', 'source_update')->firstOrFail();
        $complete = ['version' => 1, 'status' => 'completed', 'result' => 'Applied colour using authorized source workflow', 'external_reference' => 'QA-SOURCE-UPDATE', 'evidence_attachment_id' => $proof->id];
        $this->postJson('/api/support-cases/'.$case->id.'/work-items/'.$work->id, $complete)->assertUnprocessable();
        $this->item->update(['note' => 'Unrelated source note']);
        $this->postJson('/api/support-cases/'.$case->id.'/work-items/'.$work->id, $complete)->assertUnprocessable();
        $this->assertSame('Red', $this->item->fresh()->color);
        $this->item->update(['color' => 'Blue']); // Isolated source fixture simulates the authorized source module.
        $this->postJson('/api/support-cases/'.$case->id.'/work-items/'.$work->id, $complete)->assertOk();
        $this->item->update(['color' => 'Red']);
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'resolved', 'result' => 'Cannot finish after the source change was reverted'])->assertUnprocessable();
        $this->item->update(['color' => 'Blue']);
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'resolved', 'result' => 'Source is still correct when concluding the request'])->assertOk();
        $this->assertSame(0, $case->refunds()->count());
    }

    public function test_cskh_can_link_only_owned_source_before_a_resolution_and_retries_are_idempotent(): void
    {
        $case = $this->create('payment_issue');
        $this->intake($case);
        $payload = ['version' => $case->fresh()->version, 'order_id' => $this->order->id, 'request_context' => [], 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/support-cases/'.$case->id.'/link-context', $payload)->assertOk();
        $this->postJson('/api/support-cases/'.$case->id.'/link-context', $payload)->assertOk();
        $this->assertSame(1, $case->actions()->where('action', 'context_linked')->count());
        $this->assertSame($this->order->id, $case->fresh()->order_id);
        $this->postJson('/api/support-cases/'.$case->id.'/link-context', [...$payload, 'request_context' => ['payment_voucher_id' => 99999999], 'version' => $case->fresh()->version, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame('awaiting_deposit', $this->order->fresh()->status);
    }

    public function test_shipping_department_receives_only_its_operations_work_without_customer_case_access(): void
    {
        $case = $this->create();
        $this->intake($case);
        $role = Role::create(['key' => 'qa_shipping_'.Str::random(8), 'name' => 'QA shipping '.Str::random(8), 'permissions' => ['shipping_queue.read', 'support_cases.read', 'support_cases.update']]);
        $worker = User::factory()->create(['role_id' => $role->id, 'department' => 'shipping', 'status' => 'active']);
        $work = $this->postJson('/api/support-cases/'.$case->id.'/work-items', ['kind' => 'partner_claim', 'department' => 'operations', 'assigned_to' => $worker->id, 'title' => 'Verify carrier handover and delivery proof', 'required' => true, 'idempotency_key' => (string) Str::uuid()])->assertOk()->json('work');
        $id = $work['id'] ?? $case->workItems()->firstOrFail()->id;
        $this->actingAs($worker, 'api')->getJson('/api/support-cases/my-work')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/support-cases/my-work/'.$id)->assertOk()->assertJsonPath('work.department', 'operations')->assertJsonPath('source_action_url', '/shipping/queue')->assertJsonPath('source_url', '/shipping/queue');
        $this->getJson('/api/support-cases/'.$case->id)->assertNotFound();
        $this->getJson('/api/customer-support')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_financial_work_results_and_files_are_private_from_non_financial_staff(): void
    {
        Storage::fake('local');
        $case = $this->create();
        $this->intake($case);
        $file = $case->attachments()->create(['path' => 'qa/accounting.pdf', 'name' => 'Private accounting proof.pdf', 'mime' => 'application/pdf', 'size' => 20, 'internal' => true]);
        CaseWorkItem::create(['support_case_id' => $case->id, 'created_by' => $this->actor->id, 'kind' => 'financial_verification', 'department' => 'accounting', 'title' => 'Accounting source verification', 'status' => 'completed', 'result' => 'SECRET-FINANCIAL-RESULT', 'evidence_attachment_id' => $file->id, 'idempotency_key' => (string) Str::uuid()]);
        $role = Role::create(['key' => 'qa_sales_'.Str::random(8), 'name' => 'QA limited sales '.Str::random(8), 'permissions' => ['support_cases.read', 'support_cases.support.read', 'support_cases.update']]);
        $sales = User::factory()->create(['role_id' => $role->id, 'department' => 'sales', 'status' => 'active']);
        $response = $this->actingAs($sales, 'api')->getJson('/api/customer-support/'.$case->id)->assertOk();
        $this->assertStringNotContainsString('SECRET-FINANCIAL-RESULT', $response->getContent());
        $this->assertStringNotContainsString('Private accounting proof.pdf', $response->getContent());
        $this->get('/api/support-cases/'.$case->id.'/attachments/'.$file->id)->assertForbidden();
    }

    public function test_financial_source_update_requires_an_identified_source(): void
    {
        $case = $this->create('payment_issue');
        $this->expectException(HttpException::class);
        app(SupportRequestContext::class)->fingerprint($case);
    }

    public function test_reopening_requires_approval_version_and_new_result_without_touching_financial_history(): void
    {
        $case = $this->create();
        $this->intake($case);
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'resolved', 'result' => 'First verified response to customer'])->assertOk();
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'closed'])->assertOk();
        $payload = ['version' => $case->fresh()->version, 'reason' => 'Customer has supplied additional information', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/support-cases/'.$case->id.'/reopen', $payload)->assertOk();
        $this->postJson('/api/support-cases/'.$case->id.'/reopen', $payload)->assertOk();
        $this->assertSame(1, $case->actions()->where('action', 'reopened')->count());
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'resolved'])->assertUnprocessable();
        $this->postJson('/api/support-cases/'.$case->id.'/update', ['version' => $case->fresh()->version, 'status' => 'resolved', 'result' => 'Second verified result after reviewing new information'])->assertOk();
        $this->assertSame(0, $case->refunds()->count());
    }
}
