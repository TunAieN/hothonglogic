<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportRequestIntakeTest extends TestCase
{
    use DatabaseTransactions;

    private CustomerAccount $account;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::create(['code' => 'INT'.Str::random(12), 'name' => 'QA support intake', 'email' => Str::uuid().'@example.test', 'phone' => '+849'.random_int(10000000, 99999999), 'status' => 'active']);
        $this->account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => 'QAintake123456', 'status' => 'active', 'email_verified_at' => now()]);
        $this->order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-SC3309-'.Str::random(10), 'status' => 'shipped', 'total_amount' => 0]);
        $this->customer();
    }

    private function customer(): void
    {
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
    }

    private function payload(array $extra = []): array
    {
        return [...['idempotency_key' => (string) Str::uuid(), 'type' => 'cancel', 'category' => 'order', 'title' => 'Tôi muốn hủy đơn', 'description' => 'Không còn nhu cầu sử dụng.', 'order_id' => $this->order->id], ...$extra];
    }

    public function test_customer_list_groups_paginate_and_stats_remain_scoped_before_filters(): void
    {
        $states = ['open', 'assigned', 'verifying', 'pending_approval', 'in_progress', 'waiting_customer', 'resolved', 'closed', 'rejected'];
        foreach ($states as $status) {
            for ($i = 0; $i < 6; $i++) {
                SupportCase::create(['code' => 'QA-LIST-'.Str::random(20), 'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', Str::random(20)), 'customer_id' => $this->account->customer_id, 'order_id' => $this->order->id, 'type' => 'support', 'category' => 'order', 'title' => 'Scoped searchable ticket', 'description' => 'QA list contract', 'status' => $status]);
            }
        }
        $other = Customer::create(['code' => 'OTHER'.Str::random(8), 'name' => 'Other customer', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => Str::uuid().'@example.test', 'status' => 'active']);
        SupportCase::create(['code' => 'QA-PRIVATE-'.Str::random(18), 'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', Str::random(20)), 'customer_id' => $other->id, 'type' => 'support', 'category' => 'order', 'title' => 'Must not leak', 'description' => 'Private', 'status' => 'open']);
        $url = '/customer-portal/support-cases?'.http_build_query(['statuses' => ['assigned', 'verifying', 'pending_approval', 'in_progress'], 'page' => 2]);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 24)->assertJsonPath('meta.last_page', 2)->assertJsonCount(4, 'data');
        foreach (['total' => 54, 'open' => 6, 'processing' => 24, 'waiting_customer' => 6, 'resolved' => 18, 'verifying' => 24, 'pending_approval' => 6] as $key => $value) {
            $response->assertJsonPath('stats.'.$key, $value);
        }
        foreach ($response->json('data') as $item) {
            $this->assertContains($item['status'], ['assigned', 'verifying', 'pending_approval', 'in_progress']);
        }
        $this->getJson('/customer-portal/support-cases?status=open')->assertOk()->assertJsonPath('meta.total', 6)->assertJsonPath('stats.total', 54);
        $this->getJson('/customer-portal/support-cases?q='.urlencode($this->order->order_code))->assertOk()->assertJsonPath('meta.total', 54);
        $this->getJson('/customer-portal/support-cases?q=Must%20not%20leak')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('stats.total', 54);
        $this->getJson('/customer-portal/support-cases?statuses[]=invented')->assertUnprocessable();
    }

    public static function intakeStates(): array
    {
        return array_map(fn ($status) => [$status], ['pending', 'awaiting_deposit', 'deposited', 'purchasing', 'waiting_cn_warehouse', 'receiving', 'shipped', 'delivered', 'completed', 'cancelled']);
    }

    #[DataProvider('intakeStates')]
    public function test_order_states_never_block_intake_or_change_order_finances(string $status): void
    {
        $finance = DB::table('payment_transactions')->count();
        $this->order->update(['status' => $status]);
        if (in_array($status, ['delivered', 'completed', 'cancelled'], true)) {
            $this->postJson('/customer-portal/support-cases', $this->payload())->assertUnprocessable();
            // After-sales support remains available, without an invalid cancel action.
            $id = $this->postJson('/customer-portal/support-cases', $this->payload(['type' => 'support', 'category' => 'consultation']))->assertCreated()->json('id');
        } else {
            $id = $this->postJson('/customer-portal/support-cases', $this->payload())->assertCreated()->assertJsonPath('status', 'open')->json('id');
        }
        $this->getJson('/customer-portal/support-cases/'.$id)->assertOk()->assertJsonPath('case.order_snapshot.status', $status)->assertJsonPath('case.order.status', $status);
        $this->assertSame($status, $this->order->fresh()->status);
        $this->assertSame($finance, DB::table('payment_transactions')->count());
    }

    public function test_damage_missing_tracking_and_refund_intake_are_not_financial_actions(): void
    {
        $finance = DB::table('payment_transactions')->count();
        foreach (['missing', 'damaged', 'tracking'] as $category) {
            $this->postJson('/customer-portal/support-cases', $this->payload(['type' => 'support', 'category' => $category]))->assertCreated();
        }
        $this->postJson('/customer-portal/support-cases', $this->payload(['type' => 'refund', 'category' => 'payment']))->assertCreated();
        $this->assertSame($finance, DB::table('payment_transactions')->count());
    }

    public function test_initial_evidence_is_atomic_and_replayed_without_duplicate_files(): void
    {
        Storage::fake('local');
        $data = $this->payload();
        $files = [UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nQA evidence")];
        $id = $this->post('/customer-portal/support-cases', [...$data, 'files' => $files], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->post('/customer-portal/support-cases', [...$data, 'files' => $files], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('id', $id);
        $this->assertSame(1, SupportCase::findOrFail($id)->attachments()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->post('/customer-portal/support-cases', [...$data, 'files' => [UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nchanged")]], ['Accept' => 'application/json'])->assertConflict();
    }

    public function test_invalid_file_and_storage_failure_leave_no_orphan_or_notification(): void
    {
        $before = SupportCase::count();
        $notifications = CustomerNotification::count();
        $this->post('/customer-portal/support-cases', [...$this->payload(), 'files' => [UploadedFile::fake()->createWithContent('bad.png', 'not an image')]], ['Accept' => 'application/json'])->assertUnprocessable();
        Storage::shouldReceive('disk')->with('local')->andReturnSelf();
        Storage::shouldReceive('putFileAs')->andReturn(false);
        $this->post('/customer-portal/support-cases', [...$this->payload(), 'files' => [UploadedFile::fake()->createWithContent('evidence.pdf', "%PDF-1.4\nQA")]], ['Accept' => 'application/json'])->assertStatus(500);
        $this->assertSame($before, SupportCase::count());
        $this->assertSame($notifications, CustomerNotification::count());
    }

    public function test_staff_reviews_requests_evidence_and_rejects_publicly_without_cancelling(): void
    {
        Storage::fake('local');
        $id = $this->postJson('/customer-portal/support-cases', $this->payload())->assertCreated()->json('id');
        $role = Role::create(['key' => 'qa_intake_'.Str::random(8), 'name' => 'QA support agent', 'permissions' => ['support_cases.read', 'support_cases.cancel.read', 'support_cases.update', 'support_cases.assign']]);
        $agent = User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'department' => 'customer_service']);
        $this->actingAs($agent, 'api')->postJson('/api/support-cases/'.$id.'/update', ['version' => 1, 'status' => 'assigned', 'assigned_to' => $agent->id])->assertOk();
        $this->postJson('/api/support-cases/'.$id.'/update', ['version' => 2, 'status' => 'waiting_customer'])->assertOk();
        $this->postJson('/api/support-cases/'.$id.'/messages', ['body' => 'Vui lòng bổ sung ảnh nhãn hàng để nhân viên xem xét.', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->postJson('/api/support-cases/'.$id.'/messages', ['body' => 'Ghi chú nội bộ không gửi khách.', 'internal' => true, 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->customer();
        $this->postJson('/customer-portal/support-cases/'.$id.'/messages', ['body' => 'Tôi gửi thêm ảnh và thông tin theo yêu cầu.', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->post('/customer-portal/support-cases/'.$id.'/attachments', ['files' => [UploadedFile::fake()->createWithContent('reply.pdf', "%PDF-1.4\nReply")]], ['Accept' => 'application/json'])->assertCreated();
        $this->order->update(['status' => 'delivered']);
        $reason = 'Đơn đã vận chuyển quốc tế nên không còn đủ điều kiện hủy trực tiếp. Nhân viên đã kiểm tra phương án với kho.';
        $case = SupportCase::findOrFail($id);
        $this->actingAs($agent, 'api')->postJson('/api/support-cases/'.$id.'/update', ['version' => $case->version, 'status' => 'rejected', 'result' => $reason])->assertOk();
        $this->customer();
        $detail = $this->getJson('/customer-portal/support-cases/'.$id)->assertOk()->assertJsonPath('case.result', $reason)->assertJsonPath('case.order_snapshot.status', 'shipped')->assertJsonPath('case.order.status', 'delivered');
        $this->assertStringNotContainsString('Ghi chú nội bộ', $detail->getContent());
        $this->getJson('/customer-portal/support-cases')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'rejected');
        $this->assertDatabaseHas('customer_notifications', ['customer_id' => $this->account->customer_id, 'type' => 'support_case_updated']);
        $this->assertSame('delivered', $this->order->fresh()->status);
    }

    public function test_shipped_case_cannot_execute_cancellation_even_with_approval_permission(): void
    {
        $id = $this->postJson('/customer-portal/support-cases', $this->payload())->assertCreated()->json('id');
        SupportCase::findOrFail($id)->update(['status' => 'pending_approval']);
        $role = Role::create(['key' => 'qa_intake_'.Str::random(8), 'name' => 'QA approver', 'permissions' => ['all']]);
        $admin = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->actingAs($admin, 'api')->postJson('/api/support-cases/'.$id.'/cancel-order', ['version' => 1, 'result' => 'Không được hủy đơn đã vận chuyển quốc tế.'])->assertUnprocessable();
        $this->assertSame('shipped', $this->order->fresh()->status);
    }

    public function test_vietnam_arrival_does_not_block_a_customer_request(): void
    {
        $this->order->update(['status' => 'receiving']);
        $warehouse = CnWarehouse::create(['code' => 'QA'.Str::random(10), 'name' => 'QA China', 'status' => 'active']);
        $batch = CnBatch::create(['batch_code' => 'QA'.Str::random(12), 'warehouse_id' => $warehouse->id, 'destination_warehouse_name' => 'QA Vietnam', 'status' => 'arrived_vn', 'shipping_type' => 'normal']);
        $package = CnPackage::withoutEvents(fn () => CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $this->order->id, 'tracking_number' => 'QA'.Str::random(12), 'status' => 'matched']));
        $batch->packages()->attach($package->id);
        $id = $this->postJson('/customer-portal/support-cases', $this->payload())->assertCreated()->json('id');
        $this->getJson('/customer-portal/support-cases/'.$id)->assertOk()->assertJsonPath('case.order_snapshot.status', 'receiving')->assertJsonPath('case.cancellation.international_shipping', true)->assertJsonPath('case.cancellation.can_cancel', false);
        $this->assertSame('arrived_vn', $batch->fresh()->status);
        $this->assertSame('receiving', $this->order->fresh()->status);
    }

    public function test_intake_still_throttles_customer_spam(): void
    {
        $before = SupportCase::count();
        for ($i = 0; $i < 15; $i++) {
            $this->getJson('/customer-portal/support-cases')->assertOk();
        }
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/customer-portal/support-cases', $this->payload(['type' => 'support', 'category' => 'consultation']))->assertCreated();
        }
        $this->postJson('/customer-portal/support-cases', $this->payload())->assertStatus(429);
        $this->assertSame($before + 10, SupportCase::count());
    }
}
