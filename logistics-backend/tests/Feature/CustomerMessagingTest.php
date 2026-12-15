<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\User;
use App\Services\Notifications\CustomerMessaging;
use App\Services\Payments\CustomerNotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CustomerMessagingTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    private Customer $customer;

    private Order $order;

    private CustomerMessaging $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $role = Role::create(['name' => 'Messaging QA '.uniqid(), 'permissions' => ['all']]);
        $this->staff = User::create(['name' => 'Messaging QA', 'email' => uniqid().'@example.test', 'password' => bcrypt('QA-only'), 'status' => 'active', 'role_id' => $role->id]);
        $this->staff->load('role');
        Auth::login($this->staff);
        $this->customer = Customer::create(['phone' => '+84900000001', 'code' => 'MSG-'.uniqid(), 'name' => 'Khách QA thông báo', 'status' => 'active']);
        $this->order = Order::create(['order_code' => 'MSG-'.uniqid(), 'customer_id' => $this->customer->id, 'created_by' => $this->staff->id, 'status' => 'pending', 'total_amount' => 1]);
        $this->service = app(CustomerMessaging::class);
        RateLimiter::clear('customer-messaging:'.$this->staff->id);
    }

    private function draft(array $changes = []): array
    {
        return array_replace(['customer_ids' => [$this->customer->id], 'type' => 'order', 'title' => 'Cần xác nhận thông tin', 'body' => "Thông tin cần xác nhận.\nVui lòng kiểm tra đơn.", 'priority' => 'important', 'context_kind' => 'orders', 'context_id' => $this->order->id], $changes);
    }

    private function permissions(array $permissions): void
    {
        $this->staff->role->update(['permissions' => $permissions]);
        $this->staff->unsetRelation('role');
        $this->staff->load('role');
    }

    public function test_graphql_preview_send_history_and_retry_use_existing_notification_table(): void
    {
        $this->actingAs($this->staff, 'api');
        $preview = $this->postJson('/graphql', ['query' => 'mutation($input:MessagingInput!){previewCustomerMessage(input:$input){token recipients{id} action_url title}}', 'variables' => ['input' => $this->draft()]])->assertOk()->assertJsonMissingPath('errors')->json('data.previewCustomerMessage');
        $this->assertStringContainsString('/tai-khoan/', $preview['action_url']);
        $key = (string) Str::uuid();
        $request = ['query' => 'mutation($token:String!,$key:String!){sendCustomerMessage(token:$token,key:$key){id status}}', 'variables' => ['token' => $preview['token'], 'key' => $key]];
        $first = $this->postJson('/graphql', $request)->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.sendCustomerMessage.0.status', 'sent')->json('data.sendCustomerMessage.0.id');
        $this->postJson('/graphql', $request)->assertJsonPath('data.sendCustomerMessage.0.id', $first);
        $this->assertSame(1, CustomerNotification::where('idempotency_key', 'manual:'.$this->staff->id.':'.$key.':'.$this->customer->id)->count());
        $this->assertSame(1, AuditLog::where('entity_type', 'CustomerNotification')->where('entity_id', $first)->where('action', 'send_customer_notification')->count());
        $this->postJson('/graphql', ['query' => 'query{customerMessagingHistory{stats{total unread} rows{id source priority}}}'])->assertOk()->assertJsonMissingPath('errors');
        $row = CustomerNotification::findOrFail($first);
        $this->assertNull($row->read_at);
        $this->assertSame('in_app', $row->channel);
        $this->assertSame('important', $row->metadata['priority']);
        $this->assertSame($this->staff->id, $row->sent_by);
    }

    public function test_a_new_request_key_allows_an_intentional_second_message(): void
    {
        $preview = $this->service->preview($this->staff, $this->draft());
        $a = $this->service->send($this->staff, $preview['token'], (string) Str::uuid());
        $b = $this->service->send($this->staff, $preview['token'], (string) Str::uuid());
        $this->assertNotSame($a[0]['id'], $b[0]['id']);
    }

    public function test_context_cannot_attach_another_customers_order(): void
    {
        $other = Customer::create(['phone' => '+84900000001', 'code' => 'MSG-'.uniqid(), 'name' => 'Other QA', 'status' => 'active']);
        $this->expectException(HttpException::class);
        $this->service->preview($this->staff, $this->draft(['customer_ids' => [$other->id]]));
    }

    public function test_send_permission_does_not_grant_unassigned_customers(): void
    {
        $this->permissions(['customer_notifications.send', 'customer_notifications.send_order', 'orders.read', 'customers.read']);
        $other = Customer::create(['phone' => '+84900000001', 'code' => 'MSG-'.uniqid(), 'name' => 'Unassigned QA', 'status' => 'active']);
        $this->assertEmpty($this->service->search($this->staff, $other->code));
        $this->expectException(HttpException::class);
        $this->service->preview($this->staff, $this->draft(['customer_ids' => [$other->id], 'context_kind' => null, 'context_id' => null]));
    }

    public function test_read_order_permission_does_not_grant_send(): void
    {
        $this->permissions(['orders.read']);
        $this->expectException(HttpException::class);
        $this->service->preview($this->staff, $this->draft());
    }

    public function test_type_permissions_are_enforced_independently(): void
    {
        $this->permissions(['customer_notifications.send', 'orders.read', 'customer_notifications.send_order']);
        $this->expectException(ValidationException::class);
        $this->service->preview($this->staff, $this->draft(['type' => 'general']));
    }

    public function test_revoked_permission_invalidates_prepared_preview(): void
    {
        $preview = $this->service->preview($this->staff, $this->draft());
        $this->permissions(['orders.read']);
        $this->expectException(HttpException::class);
        $this->service->send($this->staff, $preview['token'], (string) Str::uuid());
    }

    public function test_preview_is_signed_and_bound_to_actor_and_expiration(): void
    {
        $preview = $this->service->preview($this->staff, $this->draft());
        $this->travel(16)->minutes();
        $this->expectException(HttpException::class);
        $this->service->send($this->staff, $preview['token'], (string) Str::uuid());
    }

    public function test_html_and_unresolved_placeholders_and_length_are_rejected(): void
    {
        foreach (['<script>alert(1)</script>', 'Cần {{chi_tiet}}'] as $body) {
            try {
                $this->service->preview($this->staff, $this->draft(['body' => $body]));
                $this->fail('Unsafe message accepted');
            } catch (ValidationException $e) {
                $this->assertSame(422, $e->status);
                $this->assertArrayHasKey('body', $e->errors());
            }
        }
        $this->expectException(ValidationException::class);
        $this->service->preview($this->staff, $this->draft(['title' => str_repeat('a', 181)]));
    }

    public function test_bulk_retries_do_not_duplicate_successful_recipients(): void
    {
        $other = Customer::create(['phone' => '+84900000001', 'code' => 'MSG-'.uniqid(), 'name' => 'Bulk QA', 'status' => 'active']);
        $input = $this->draft(['customer_ids' => [$this->customer->id, $other->id], 'context_kind' => null, 'context_id' => null]);
        $preview = $this->service->preview($this->staff, $input);
        $key = (string) Str::uuid();
        $first = $this->service->send($this->staff, $preview['token'], $key);
        $second = $this->service->send($this->staff, $preview['token'], $key);
        $this->assertCount(2, $first);
        $this->assertSame(array_column($first, 'id'), array_column($second, 'id'));
        $this->assertSame(2, CustomerNotification::where('idempotency_key', 'like', 'manual:'.$this->staff->id.':'.$key.':%')->count());
    }

    public function test_duplicate_recipients_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->service->preview($this->staff, $this->draft(['customer_ids' => [$this->customer->id, $this->customer->id]]));
    }

    public function test_history_without_read_all_only_exposes_own_messages(): void
    {
        $this->service->send($this->staff, $this->service->preview($this->staff, $this->draft())['token'], (string) Str::uuid());
        $this->permissions(['customer_notifications.read']);
        $history = $this->service->history($this->staff, []);
        $this->assertSame(1, $history['total']);
        $this->assertSame('staff', $history['rows'][0]['source']);
    }

    public function test_financial_template_links_real_voucher_and_preserves_automation(): void
    {
        $voucher = PaymentVoucher::create(['voucher_code' => 'MSG-'.uniqid(), 'voucher_type' => 'deposit', 'order_id' => $this->order->id, 'customer_id' => $this->customer->id, 'subtotal' => 100000, 'total_amount' => 100000, 'paid_amount' => 0, 'status' => 'waiting_payment', 'created_by' => $this->staff->id]);
        $automatic = app(CustomerNotificationService::class)->depositRequested($voucher, 'QA-reference');
        $again = app(CustomerNotificationService::class)->depositRequested($voucher, 'QA-reference');
        $this->assertSame($automatic->id, $again->id);
        $preview = $this->service->preview($this->staff, $this->draft(['type' => 'deposit', 'context_kind' => 'vouchers', 'context_id' => $voucher->id]));
        $this->assertSame('/tai-khoan/thanh-toan-don?voucher='.$voucher->id, $preview['action_url']);
        $this->service->send($this->staff, $preview['token'], (string) Str::uuid());
        $this->assertSame(2, CustomerNotification::where('payment_voucher_id', $voucher->id)->count());
        $this->assertSame(100000, (int) $voucher->fresh()->total_amount);
        $this->assertSame('waiting_payment', $voucher->fresh()->status);
    }

    public function test_template_management_is_persistent_and_permission_checked(): void
    {
        $template = $this->service->saveTemplate($this->staff, ['type' => 'order', 'title' => 'Mẫu QA', 'body' => 'Kiểm tra {{chi_tiet}}']);
        $this->assertContains($template['id'], array_column($this->service->catalog($this->staff)['templates'], 'id'));
        $updated = $this->service->saveTemplate($this->staff, ['id' => (int) substr($template['id'], 7), 'type' => 'order', 'title' => 'Mẫu đã sửa', 'body' => 'Đã xác nhận.']);
        $this->assertSame($template['id'], $updated['id']);
        $this->permissions(['customer_notifications.send', 'customer_notifications.send_order', 'orders.read']);
        $this->expectException(HttpException::class);
        $this->service->saveTemplate($this->staff, ['type' => 'order', 'title' => 'Denied', 'body' => 'Denied']);
    }

    public function test_bulk_partial_success_can_be_retried_without_resending_successful_rows(): void
    {
        $other = Customer::create(['phone' => '+84900000001', 'code' => 'MSG-'.uniqid(), 'name' => 'Partial QA', 'status' => 'active']);
        $input = $this->draft(['customer_ids' => [$this->customer->id, $other->id], 'context_kind' => null, 'context_id' => null]);
        $preview = $this->service->preview($this->staff, $input);
        $key = (string) Str::uuid();
        $fail = true;
        CustomerNotification::creating(function ($row) use (&$fail, $other) {
            if ($fail && $row->customer_id === $other->id) {
                throw new \RuntimeException('QA simulated recipient failure');
            }
        });
        $first = $this->service->send($this->staff, $preview['token'], $key);
        $this->assertSame(['sent', 'failed'], array_column($first, 'status'));
        $fail = false;
        $second = $this->service->send($this->staff, $preview['token'], $key);
        $this->assertSame(['sent', 'sent'], array_column($second, 'status'));
        $this->assertSame($first[0]['id'], $second[0]['id']);
    }

    public function test_reusing_key_with_different_contents_is_rejected(): void
    {
        $key = (string) Str::uuid();
        $this->service->send($this->staff, $this->service->preview($this->staff, $this->draft())['token'], $key);
        $token = $this->service->preview($this->staff, $this->draft(['body' => 'Changed contents']))['token'];
        $this->expectException(HttpException::class);
        $this->service->send($this->staff, $token, $key);
    }

    public function test_bulk_requires_separate_permission_and_all_audience_requires_send_all(): void
    {
        $this->permissions(['customer_notifications.send', 'customer_notifications.send_order', 'customer_notifications.send_bulk', 'orders.read', 'customers.read']);
        $this->assertCount(1, $this->service->audience($this->staff, ['status' => 'active']));
        $this->expectException(HttpException::class);
        $this->service->audience($this->staff, ['all' => true]);
    }

    public function test_customer_reads_only_own_messages_and_read_time_is_preserved(): void
    {
        $account = CustomerAccount::create(['customer_id' => $this->customer->id, 'email' => uniqid().'@example.test', 'phone_e164' => '+849'.random_int(10000000, 99999999), 'password' => 'QA-only-strong-Password-2026!', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
        $result = $this->service->send($this->staff, $this->service->preview($this->staff, $this->draft())['token'], (string) Str::uuid());
        $id = $result[0]['id'];
        $this->getJson('/customer-portal/notifications?category=order')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.source', 'staff')->assertJsonPath('meta.unread', 1);
        $read = $this->postJson('/customer-portal/notifications/'.$id.'/read')->assertOk()->json('notification.read_at');
        $this->travel(1)->minutes();
        $this->postJson('/customer-portal/notifications/'.$id.'/read')->assertOk()->assertJsonPath('notification.read_at', $read);
        $other = Customer::create(['phone' => '+84900000001', 'code' => 'MSG-'.uniqid(), 'name' => 'Other QA', 'status' => 'active']);
        $foreign = app(CustomerNotificationService::class)->create(['customer_id' => $other->id, 'type' => 'general', 'title' => 'Private', 'body' => 'Private', 'idempotency_key' => 'qa-private-'.Str::uuid()]);
        $this->postJson('/customer-portal/notifications/'.$foreign->id.'/read')->assertNotFound();
        $this->postJson('/customer-portal/notifications/read-all')->assertOk();
        $this->assertNull($foreign->fresh()->read_at);
    }

    public function test_cn_package_context_uses_actual_order_owner(): void
    {
        $warehouse = CnWarehouse::create(['code' => 'MSG-'.uniqid(), 'name' => 'Kho QA', 'address' => 'QA', 'status' => 'active']);
        $package = CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $this->order->id, 'tracking_number' => 'MSG-'.uniqid(), 'status' => 'matched', 'created_by' => $this->staff->id]);
        $preview = $this->service->preview($this->staff, $this->draft(['type' => 'cn_warehouse', 'context_kind' => 'cn_packages', 'context_id' => $package->id]));
        $this->assertSame($this->customer->id, $preview['recipients'][0]['id']);
        $this->assertSame($this->order->id, $preview['order_id']);
        $this->assertStringContainsString((string) $this->order->id, $preview['action_url']);
    }
}
