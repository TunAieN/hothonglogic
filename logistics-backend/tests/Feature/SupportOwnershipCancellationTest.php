<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerBalanceLedger;
use App\Models\CustomerPaymentIntent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPurchaseAssignment;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Services\Orders\CustomerOrderCancellation;
use App\Services\Orders\PurchaseOwnershipService;
use App\Services\Payments\SepayWebhookService;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportWorkHandoff;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportOwnershipCancellationTest extends TestCase
{
    use DatabaseTransactions;

    private CustomerAccount $account;

    private Order $order;

    private User $lead;

    private User $buyer;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true]);
        $suffix = Str::lower(Str::random(10));
        $c = Customer::create(['code' => 'QA-OWN-'.$suffix, 'name' => 'QA owner and cancel', 'phone' => '0900000000', 'email' => $suffix.'@example.test', 'status' => 'active']);
        $this->account = CustomerAccount::create(['customer_id' => $c->id, 'email' => $c->email, 'phone_e164' => '+849'.random_int(10000000, 99999999), 'password' => 'QA-only-password', 'status' => 'active', 'email_verified_at' => now()]);
        $this->order = Order::create(['customer_id' => $c->id, 'order_code' => 'QA-OWN-'.$suffix, 'status' => 'pending', 'creation_source' => 'customer_portal', 'submitted_at' => now(), 'submitted_by_customer_account_id' => $this->account->id, 'total_amount' => 0]);
        OrderItem::create(['order_id' => $this->order->id, 'product_name' => 'QA SKU', 'quantity' => 3]);
        $all = Role::create(['key' => 'qa_lead_'.$suffix, 'name' => 'QA lead '.$suffix, 'permissions' => ['all']]);
        $sales = Role::create(['key' => 'qa_buyer_'.$suffix, 'name' => 'QA buyer '.$suffix, 'permissions' => ['orders.read', 'orders.update', 'support_cases.read', 'support_cases.support.read', 'support_cases.cancel.read', 'support_cases.update']]);
        $this->lead = User::factory()->create(['role_id' => $all->id, 'department' => 'customer_service', 'status' => 'active']);
        $this->buyer = User::factory()->create(['role_id' => $sales->id, 'department' => 'sales', 'status' => 'active']);
        $this->other = User::factory()->create(['role_id' => $sales->id, 'department' => 'sales', 'status' => 'active']);
    }

    private function customer(): void
    {
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
    }

    private function assign(?User $buyer = null, int $version = 0): array
    {
        return app(PurchaseOwnershipService::class)->change($this->order, ['action' => 'assign', 'version' => $version, 'owner_id' => ($buyer ?? $this->buyer)->id, 'reason' => 'QA verified whole-order assignment', 'idempotency_key' => (string) Str::uuid()], $this->lead);
    }

    private function case(): SupportCase
    {
        $case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'order', 'order_id' => $this->order->id, 'title' => 'QA shop cancellation investigation', 'description' => 'Check all shops without changing order ownership.', 'idempotency_key' => (string) Str::uuid()], $this->lead, $this->order->customer_id, null);
        app(SupportCaseService::class)->update($case, ['version' => $case->version, 'assigned_to' => $this->lead->id, 'status' => 'verifying'], $this->lead);

        return $case;
    }

    public function test_one_owner_covers_three_shop_orders_and_actor_fields_are_not_rewritten(): void
    {
        $a = $this->assign();
        foreach (range(1, 3) as $i) {
            TaobaoPurchaseOrder::create(['order_id' => $this->order->id, 'external_order_code' => 'QA-SHOP-'.Str::random(12), 'platform' => 'taobao', 'shop_name' => 'QA shop '.$i, 'status' => 'draft', 'created_by' => $this->other->id]);
        }
        $this->assign($this->other, $a['version']);
        $this->assertSame(1, OrderPurchaseAssignment::where('order_id', $this->order->id)->count());
        $this->assertSame($this->other->id, OrderPurchaseAssignment::findOrFail($this->order->id)->owner_id);
        $this->assertSame([$this->other->id], $this->order->taobaoPurchaseOrders()->pluck('created_by')->unique()->values()->all());
        $this->assertSame(2, AuditLog::where('entity_type', 'OrderPurchaseAssignment')->where('entity_id', $this->order->id)->count());
    }

    public function test_wrong_department_inactive_owner_and_stale_transfer_are_rejected(): void
    {
        $this->actingAs($this->lead, 'api');
        $url = '/api/orders/'.$this->order->id.'/purchase-owner';
        $role = Role::create(['key'=>'qa_wrong_buyer_'.Str::random(10),'name'=>'QA native CSR','permissions'=>['orders.read','orders.update']]);
        $wrong = User::factory()->create(['role_id'=>$role->id,'department'=>'customer_service','status'=>'active']);
        $data = ['action' => 'assign', 'version' => 0, 'owner_id' => $wrong->id, 'reason' => 'Wrong department assignment', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($url, $data)->assertUnprocessable();
        $this->buyer->update(['status' => 'inactive']);
        $data['owner_id'] = $this->buyer->id;
        $this->postJson($url, $data)->assertUnprocessable();
        $this->buyer->update(['status' => 'active']);
        $this->assign();
        $data['owner_id'] = $this->other->id;
        $this->postJson($url, $data)->assertConflict();
        $this->actingAs($this->buyer, 'api')->postJson($url, [...$data, 'version' => 1])->assertForbidden();
    }

    public function test_direct_work_prefers_whole_order_owner_and_completion_returns_to_cskh_without_closing_case(): void
    {
        $this->assign();
        $case = $this->case();
        $work = app(CaseHandlingService::class)->work($case, ['kind' => 'shop_verification', 'department' => 'sales', 'title' => 'Verify shop return conditions', 'required' => true, 'idempotency_key' => (string) Str::uuid()], $this->lead);
        $this->assertSame($this->buyer->id, $work->assigned_to);
        $this->actingAs($this->other, 'api')->postJson('/api/support-cases/my-work/'.$work->id.'/claim', ['version' => 1])->assertNotFound();
        $this->actingAs($this->buyer, 'api')->postJson('/api/support-cases/my-work/'.$work->id.'/claim', ['version' => 1])->assertOk();
        $proof = $case->attachments()->create(['path' => 'qa/shop.pdf', 'name' => 'shop.pdf', 'mime' => 'application/pdf', 'size' => 10, 'internal' => true, 'user_id' => $this->buyer->id]);
        $this->postJson('/api/support-cases/my-work/'.$work->id.'/update', ['version' => 2, 'status' => 'completed', 'result' => 'Shop has verified return conditions and fees', 'evidence_attachment_id' => $proof->id, 'report' => ['performed_work' => 'Contacted the original shop', 'recommendation' => 'CSKH reviews the return proposal']])->assertOk();
        $this->assertSame($this->lead->id, $case->fresh()->assigned_to);
        $this->assertSame('verifying', $case->fresh()->status);
        $event = $case->actions()->where('action', 'work_result_returned')->firstOrFail();
        $this->assertTrue(DB::table('case_staff_notifications')->where('case_action_id', $event->id)->where('user_id', $this->lead->id)->exists());
        $this->actingAs($this->lead, 'api')->postJson('/api/support-cases/'.$case->id.'/work-results', ['version' => $case->fresh()->version, 'result_action_id' => $event->id, 'decision' => 'clarify', 'note' => 'Please provide the return shipping fee proof', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame(2, $case->workItems()->count());
        $this->assertFalse(app(\App\Services\Support\CaseProcedureService::class)->verificationComplete($case, 'submitted'));
        $this->postJson('/api/support-cases/'.$case->id.'/publish-plan', ['version' => $case->fresh()->version, 'summary' => 'Do not publish while clarification is outstanding', 'requires_acceptance' => false, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame('completed', $work->fresh()->status);
        $this->assertSame($this->buyer->id, OrderPurchaseAssignment::findOrFail($this->order->id)->owner_id);
    }

    public function test_missing_or_unavailable_owner_goes_to_department_queue_and_sla_notifies_only_coordinators(): void
    {
        $this->assign();
        $this->buyer->update(['status' => 'inactive']);
        $case = $this->case();
        $work = app(CaseHandlingService::class)->work($case, ['kind' => 'shop_verification', 'department' => 'sales', 'title' => 'Need shop verification in group queue', 'idempotency_key' => (string) Str::uuid()], $this->lead);
        $this->assertNull($work->assigned_to);
        $work->update(['details' => [...$work->details, 'accept_due_at' => now()->subMinutes(1)->toISOString()]]);
        // The guarded QA database may also contain preserved browser acceptance cases.
        // Assert this case below; the global sweep can legitimately notify others too.
        $this->assertGreaterThanOrEqual(1, app(SupportWorkHandoff::class)->overdue());
        $this->assertSame(0, app(SupportWorkHandoff::class)->overdue());
        $this->assertSame(1, $case->actions()->where('action', 'work_sla_overdue')->count());
        $this->assertFalse(DB::table('case_staff_notifications')->where('support_case_id', $case->id)->where('user_id', $this->other->id)->exists());
    }

    public static function unpaidStates(): array { return [['draft'], ['waiting_payment']]; }

    public static function portalCheckoutCases(): array
    {
        return [['taobao', false, false, false], ['tmall', false, false, false], ['1688', false, false, false],
            ['taobao', true, false, false], ['taobao', false, true, false], ['taobao', false, false, true]];
    }

    #[DataProvider('portalCheckoutCases')]
    public function test_real_portal_submission_checkout_draft_does_not_block_self_cancel(string $platform, bool $multiple, bool $deposit, bool $assigned): void
    {
        config(['cross_border.enabled' => false]);
        $warehouse = \App\Models\VnWarehouse::create(['code' => 'QC-'.Str::random(10), 'name' => 'Kho nhận QA', 'address' => 'Địa chỉ kiểm thử', 'status' => 'active']);
        $url = match ($platform) { 'tmall' => 'https://detail.tmall.com/item.htm?id=123', '1688' => 'https://detail.1688.com/offer/123.html', default => 'https://item.taobao.com/item.htm?id=123' };
        $item = ['local_item_id' => (string) Str::uuid(), 'product_url' => $url, 'platform' => $platform, 'title' => 'QA regression REQ-ABDD12F03C44F9C2605B', 'quantity' => 2, 'reference_price_cny' => 48, 'sku_id' => 'qa-L', 'selected_attributes' => ['Kích thước' => 'L'], 'variant_label' => 'L', 'sku_required' => true];
        $input = ['idempotency_key' => (string) Str::uuid(), 'delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'prepaid', 'vn_warehouse_id' => $warehouse->id, 'warehouse_confirmed' => true, 'items' => $multiple ? [$item, [...$item, 'local_item_id' => (string) Str::uuid(), 'sku_id' => 'qa-M']] : [$item]];
        $order = app(\App\Services\Orders\CustomerPurchaseRequestService::class)->submit($this->account->customer_id, $this->account->id, $input)['order'];
        $checkout = $order->deliveryRequest;
        $snapshot = $checkout->checkout_selection;
        $this->assertSame('draft', $checkout->status);
        $this->assertSame('confirmed', $snapshot['eligibility']);
        $this->assertNull($checkout->payment_voucher_id);
        if ($deposit) PaymentVoucher::create(['voucher_code' => 'QA-CHECKOUT-V-'.Str::random(10), 'order_id' => $order->id, 'customer_id' => $order->customer_id, 'voucher_type' => 'deposit', 'status' => 'waiting_payment', 'total_amount' => 10000, 'paid_amount' => 0]);
        if ($assigned) app(PurchaseOwnershipService::class)->change($order, ['action' => 'assign', 'version' => 0, 'owner_id' => $this->buyer->id, 'reason' => 'QA assignment without acceptance', 'idempotency_key' => (string) Str::uuid()], $this->lead);
        $this->customer();
        $this->getJson('/customer-portal/orders?search='.$order->order_code)->assertOk()->assertJsonPath('orders.0.self_cancellation.reason_code', 'eligible');
        $this->getJson('/customer-portal/orders/'.$order->id.'/self-cancellation')->assertOk()->assertJsonPath('can_self_cancel', true);
        $payload = ['reason_code' => 'wrong_order', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/customer-portal/orders/'.$order->id.'/self-cancel', $payload)->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->postJson('/customer-portal/orders/'.$order->id.'/self-cancel', $payload)->assertOk();
        $this->assertSame('cancelled', $checkout->fresh()->status);
        $this->assertSame($snapshot, $checkout->fresh()->checkout_selection);
        $this->assertSame(1, AuditLog::where('entity_type', 'DeliveryRequest')->where('entity_id', $checkout->id)->where('action', 'customer_cancel_checkout_selection')->count());
        $this->assertSame(0, SupportCase::where('order_id', $order->id)->count());
        $this->assertSame(0, CustomerBalanceLedger::where('customer_id', $order->customer_id)->count());
    }

    public function test_checkout_draft_with_an_even_deleted_shipment_is_not_a_preference_only(): void
    {
        $request = $this->order->deliveryRequests()->create(['customer_id' => $this->order->customer_id, 'delivery_method' => 'pickup_at_warehouse', 'status' => 'draft']);
        $request->forceFill(['checkout_selection' => ['version' => 1, 'confirmed_by_account_id' => $this->account->id, 'confirmed_at' => now()->toISOString(), 'collection_method' => 'prepaid', 'eligibility' => 'confirmed']])->save();
        $shipment = $request->shipments()->create(['carrier_code' => 'QA', 'status' => 'pending']);
        $shipment->delete();
        $this->customer();
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertOk()->assertJsonPath('reason_code', 'no_delivery');
        $this->postJson('/customer-portal/orders/'.$this->order->id.'/self-cancel', ['reason_code' => 'wrong_order', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame('draft', $request->fresh()->status);
    }

    #[DataProvider('unpaidStates')]
    public function test_new_order_self_cancels_with_unpaid_deposit_and_timeout_retry_has_one_audit(string $status): void
    {
        $v = PaymentVoucher::create(['voucher_code' => 'QA-VOID-'.Str::random(10), 'order_id' => $this->order->id, 'customer_id' => $this->order->customer_id, 'voucher_type' => 'deposit', 'status' => $status, 'total_amount' => 10000, 'paid_amount' => 0]);
        $this->assign();
        $this->customer();
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertOk()->assertJsonPath('can_self_cancel', true);
        $data = ['reason' => 'I no longer need the newly submitted order', 'idempotency_key' => (string) Str::uuid()];
        $url = '/customer-portal/orders/'.$this->order->id.'/self-cancel';
        $this->postJson($url, $data)->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->postJson($url, $data)->assertOk();
        $this->postJson($url, [...$data, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame('cancelled', $v->fresh()->status);
        $this->assertSame(0, (int) $v->fresh()->paid_amount);
        $this->assertSame(1, AuditLog::where('entity_type', 'Order')->where('entity_id', $this->order->id)->where('action', 'customer_self_cancel')->count());
    }

    public static function blockers(): array
    {
        return array_map(fn ($s) => [$s], ['accepted', 'shop', 'tracking', 'paid', 'intent', 'wallet', 'ledger', 'unknown', 'status', 'delivery', 'inconsistent_deposit']);
    }

    public function test_structured_reason_is_audited_and_a_timeout_can_be_resolved_by_the_same_key(): void
    {
        $this->customer();
        $key = (string) Str::uuid();
        $data = ['reason_code' => 'other', 'reason_detail' => '  Tôi muốn chọn lại sản phẩm  ', 'idempotency_key' => $key];
        $url = '/customer-portal/orders/'.$this->order->id;
        $this->postJson($url.'/self-cancel', $data)->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->postJson($url.'/self-cancel', $data)->assertOk();
        $audit = AuditLog::where('entity_id', $this->order->id)->where('action', 'customer_self_cancel')->firstOrFail();
        $this->assertSame('other', $audit->after_data['reason_code']);
        $this->assertSame('Tôi muốn chọn lại sản phẩm', $audit->after_data['reason']);
        $this->assertSame($this->account->customer_id, $audit->after_data['customer_id']);
        $this->assertSame($this->account->id, $audit->after_data['customer_account_id']);
        $this->getJson($url.'/self-cancellation?idempotency_key='.$key)->assertOk()->assertJsonPath('cancellation_result.cancelled', true);
        $this->getJson($url.'/self-cancellation?idempotency_key='.Str::uuid())->assertOk()->assertJsonPath('cancellation_result', null);
        $event = collect($this->getJson($url.'/history')->assertOk()->json('journey.events'))->firstWhere('type', 'customer_self_cancel');
        $this->assertSame('Khách hàng', $event['actor_label']);
        $this->assertSame('Tôi muốn chọn lại sản phẩm', $event['reason']);
        $this->assertSame(0, CustomerBalanceLedger::where('customer_id', $this->order->customer_id)->count());
        $this->assertSame(0, SupportCase::where('order_id', $this->order->id)->count());
    }

    public function test_invalid_structured_reasons_and_actor_spoofing_are_rejected(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->customer();
        foreach ([[], ['reason_code' => 'invented'], ['reason_code' => 'other', 'reason_detail' => '  '],
            ['reason_code' => 'other', 'reason_detail' => ['unexpected']],
            ['reason_code' => 'no_longer_needed', 'customer_id' => 123], ['reason_code' => 'wrong_order', 'user_id' => 123]] as $payload) {
            $this->postJson('/customer-portal/orders/'.$this->order->id.'/self-cancel', [...$payload, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        }
        $this->assertSame('pending', $this->order->fresh()->status);
    }

    public function test_list_eligibility_uses_bounded_batch_reads_and_the_same_policy_as_single_inspection(): void
    {
        foreach (range(1, 12) as $i) {
            $copy = $this->order->replicate(); $copy->order_code = 'QA-BATCH-'.Str::random(12); $copy->save();
        }
        $orders = Order::where('customer_id', $this->order->customer_id)->get();
        foreach ($orders as $record) {
            PaymentVoucher::create(['voucher_code' => 'QA-BATCH-V-'.Str::random(12), 'order_id' => $record->id, 'customer_id' => $record->customer_id, 'voucher_type' => 'deposit', 'status' => 'draft', 'total_amount' => 10000, 'paid_amount' => 0]);
        }
        $service = app(CustomerOrderCancellation::class);
        DB::enableQueryLog(); DB::flushQueryLog();
        $one = $service->inspect($this->order); $singleQueries = count(DB::getQueryLog());
        DB::flushQueryLog(); $many = $service->inspectMany($orders); $batchQueries = count(DB::getQueryLog()); DB::disableQueryLog();
        $this->assertLessThanOrEqual($singleQueries + 2, $batchQueries);
        $this->assertSame($one['can_self_cancel'], $many[$this->order->id]['can_self_cancel']);
        $this->customer();
        $response = $this->getJson('/customer-portal/orders')->assertOk();
        $this->assertCount(13, $response->json('orders'));
        $this->assertTrue($response->json('orders.0.self_cancellation.can_self_cancel'));
        $this->assertArrayNotHasKey('checks', $response->json('orders.0.self_cancellation'));
    }

    public function test_duplicate_customer_cancel_requests_reuse_the_open_case_and_report_it_in_eligibility(): void
    {
        $this->customer();
        $data = ['type' => 'cancel', 'category' => 'cancel', 'order_id' => $this->order->id, 'title' => 'Yêu cầu hủy đơn mới', 'description' => 'Khách không còn nhu cầu mua đơn này.', 'request_context' => [], 'idempotency_key' => (string) Str::uuid()];
        $first = $this->postJson('/customer-portal/support-cases', $data)->assertCreated()->json('id');
        $this->postJson('/customer-portal/support-cases', [...$data, 'description' => 'Khách gửi lại với nội dung lý do khác.', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('id', $first);
        $this->assertSame(1, SupportCase::where('order_id', $this->order->id)->where('type', 'cancel')->count());
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertOk()->assertJsonPath('existing_case.id', $first);
    }

    public function test_successful_self_cancellation_is_visible_in_customer_history(): void
    {
        $this->customer();
        $this->postJson('/customer-portal/orders/'.$this->order->id.'/self-cancel', ['reason' => 'Không còn nhu cầu mua đơn mới', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $history = $this->getJson('/customer-portal/orders/'.$this->order->id.'/history')->assertOk()->json('journey.events');
        $this->assertContains('customer_self_cancel', array_column($history, 'type'));
    }

    public function test_later_and_terminal_states_never_offer_self_cancellation(): void
    {
        $this->customer();
        foreach (['waiting_cn_warehouse', 'receiving', 'shipped', 'delivered', 'completed', 'cancelled'] as $status) {
            $this->order->update(['status' => $status]);
            $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertOk()
                ->assertJsonPath('can_self_cancel', false)->assertJsonPath('can_request', ! in_array($status, ['delivered', 'completed', 'cancelled'], true));
        }
    }

    public function test_package_linked_only_through_order_items_blocks_a_pending_order(): void
    {
        $warehouse = \App\Models\CnWarehouse::create(['code' => 'QA-CANCEL-'.Str::random(8), 'name' => 'QA warehouse', 'address' => 'QA only', 'status' => 'active']);
        $package = \App\Models\CnPackage::create(['warehouse_id' => $warehouse->id, 'tracking_number' => 'QA-PARCEL-'.Str::random(10), 'status' => 'matched', 'received_at' => now()]);
        $package->packageItems()->create(['order_item_id' => $this->order->items()->firstOrFail()->id, 'quantity' => 1]);
        $this->customer();
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertOk()->assertJsonPath('can_self_cancel', false);
        $this->postJson('/customer-portal/orders/'.$this->order->id.'/self-cancel', ['reason' => 'Cannot cancel a pending order with received goods', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame('pending', $this->order->fresh()->status);
    }

    public function test_cskh_can_transfer_only_the_work_with_reason_and_preserve_order_owner(): void
    {
        $this->assign();
        $case = $this->case();
        $work = app(CaseHandlingService::class)->work($case, ['kind' => 'shop_verification', 'department' => 'sales', 'title' => 'QA transfer shop verification', 'required' => true, 'idempotency_key' => (string) Str::uuid()], $this->lead);
        $role = Role::create(['key' => 'qa_cskh_'.Str::random(9), 'name' => 'QA CSKH coordinator', 'permissions' => ['support_cases.read', 'support_cases.cancel.read', 'support_cases.update', 'support_cases.assign']]);
        $coordinator = User::factory()->create(['role_id' => $role->id, 'department' => 'customer_service', 'status' => 'active']);
        $url = '/api/support-cases/'.$case->id.'/work-items/'.$work->id;
        $this->actingAs($coordinator, 'api')->postJson($url, ['version' => $work->version, 'assigned_to' => $this->other->id])->assertUnprocessable();
        $this->postJson($url, ['version' => $work->version, 'assigned_to' => null, 'transfer_reason' => 'Return to queue while buyer is away'])->assertOk();
        $this->assertNull($work->fresh()->assigned_to);
        $this->assertNull($work->fresh()->details['claimed_at']);
        $this->assertSame($this->buyer->id, OrderPurchaseAssignment::findOrFail($this->order->id)->owner_id);
    }

    public function test_first_response_sla_notifies_once_and_public_staff_reply_satisfies_it(): void
    {
        $case = $this->case();
        $creation = $case->actions()->where('action', 'created')->firstOrFail();
        $creation->update(['data' => [...$creation->data, 'first_response_due_at' => now()->subMinute()->toISOString()]]);
        app(SupportWorkHandoff::class)->overdue();
        app(SupportWorkHandoff::class)->overdue();
        $this->assertSame(1, $case->actions()->where('action', 'first_response_sla_overdue')->count());
        $second = $this->case();
        $creation = $second->actions()->where('action', 'created')->firstOrFail();
        $creation->update(['data' => [...$creation->data, 'first_response_due_at' => now()->subMinute()->toISOString()]]);
        app(SupportCaseService::class)->record($second, 'message_added', ['message_id' => 123], $this->lead->id, null, false);
        app(SupportWorkHandoff::class)->overdue();
        $this->assertSame(0, $second->actions()->where('action', 'first_response_sla_overdue')->count());
    }

    #[DataProvider('blockers')]
    public function test_self_cancellation_fails_closed_for_real_source_blockers(string $block): void
    {
        if ($block === 'inconsistent_deposit') {
            $this->order->update(['deposit_status' => 'paid', 'deposit_paid_at' => now()]);
        }
        if ($block === 'accepted') {
            $a = $this->assign();
            app(PurchaseOwnershipService::class)->change($this->order, ['action' => 'accept', 'version' => $a['version'], 'idempotency_key' => (string) Str::uuid()], $this->buyer);
            $this->assign($this->other, 2);
        }
        if ($block === 'shop') {
            TaobaoPurchaseOrder::create(['order_id' => $this->order->id, 'external_order_code' => 'QA-BOUGHT-'.Str::random(10), 'platform' => 'taobao', 'shop_name' => 'QA source', 'status' => 'draft', 'created_by' => $this->other->id]);
        }
        if ($block === 'tracking') {
            $this->order->orderTrackings()->create(['tracking_number' => 'QA-TRACK-'.Str::random(10), 'status' => 'pending']);
        }
        if (in_array($block, ['paid', 'intent', 'wallet', 'ledger'])) {
            $v = PaymentVoucher::create(['voucher_code' => 'QA-PAY-'.Str::random(10), 'order_id' => $this->order->id, 'customer_id' => $this->order->customer_id, 'voucher_type' => 'deposit', 'status' => 'waiting_payment', 'total_amount' => 10000, 'paid_amount' => 0]);
            if ($block === 'wallet') {
                $v->items()->create(['item_type' => 'customer_credit', 'description' => 'QA existing applied wallet credit', 'quantity' => 1, 'unit_price' => -10000, 'amount' => -10000]);
            } elseif ($block === 'ledger') {
                CustomerBalanceLedger::create(['customer_id' => $this->order->customer_id, 'payment_voucher_id' => $v->id, 'type' => 'debit', 'amount' => 10000, 'balance_after' => 0, 'description' => 'QA existing wallet obligation']);
            } elseif ($block === 'paid') {
                PaymentTransaction::create(['transaction_code' => 'QA-PAY-'.Str::random(10), 'payment_voucher_id' => $v->id, 'amount' => 10000, 'payment_method' => 'bank_transfer', 'status' => 'confirmed', 'received_at' => now()]);
            } else {
                CustomerPaymentIntent::create(['customer_id' => $this->order->customer_id, 'payment_voucher_id' => $v->id, 'type' => 'voucher_payment', 'reference' => 'QA-INTENT-'.Str::random(10), 'amount_vnd' => 10000, 'idempotency_key' => (string) Str::uuid(), 'status' => 'pending', 'expires_at' => now()->addHour()]);
            }
        }
        if ($block === 'unknown') {
            $this->order->update(['creation_source' => 'legacy', 'submitted_at' => null]);
        }
        if ($block === 'status') {
            $this->order->update(['status' => 'purchasing']);
        }
        if ($block === 'delivery') {
            $this->order->deliveryRequests()->create(['customer_id' => $this->order->customer_id, 'delivery_method' => 'pickup_at_warehouse', 'status' => 'pending']);
        }
        $this->customer();
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertOk()->assertJsonPath('can_self_cancel', false);
        $this->postJson('/customer-portal/orders/'.$this->order->id.'/self-cancel', ['reason' => 'Must not bypass a source obligation', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertNotSame('cancelled', $this->order->fresh()->status);
    }

    public function test_other_customer_cannot_inspect_or_cancel_an_order(): void
    {
        $this->order->update(['customer_id' => Customer::create(['code' => 'QA-OTHER-'.Str::random(9), 'name' => 'Other owner', 'phone' => '0900000000', 'status' => 'active'])->id]);
        $this->customer();
        $this->getJson('/customer-portal/orders/'.$this->order->id.'/self-cancellation')->assertNotFound();
        $this->postJson('/customer-portal/orders/'.$this->order->id.'/self-cancel', ['reason' => 'Wrong customer ownership', 'idempotency_key' => (string) Str::uuid()])->assertNotFound();
    }

    public function test_late_webhook_after_cancellation_is_preserved_for_reconciliation_without_reviving_the_order(): void
    {
        $v = PaymentVoucher::create(['voucher_code' => 'QA-LATE-'.Str::random(10), 'order_id' => $this->order->id, 'customer_id' => $this->order->customer_id, 'voucher_type' => 'deposit', 'status' => 'waiting_payment', 'total_amount' => 10000, 'paid_amount' => 0]);
        $intent = CustomerPaymentIntent::create(['customer_id' => $this->order->customer_id, 'payment_voucher_id' => $v->id, 'type' => 'voucher_payment', 'reference' => 'VT'.strtoupper(bin2hex(random_bytes(12))), 'amount_vnd' => 10000, 'idempotency_key' => (string) Str::uuid(), 'status' => 'expired', 'expires_at' => now()->subHour()]);
        app(CustomerOrderCancellation::class)->cancel($this->order, $this->account, ['reason' => 'QA cancel with an expired unused payment intent', 'idempotency_key' => (string) Str::uuid()]);
        config(['sepay.enabled' => true]);
        $payload = ['id' => 'qa-late-'.$intent->id, 'gateway' => 'MB', 'accountNumber' => 'QA-LATE-ACCOUNT', 'code' => $intent->reference, 'transferAmount' => 10000, 'transferType' => 'in'];
        $event = app(SepayWebhookService::class)->ingest($payload, json_encode($payload));
        $this->assertSame('reconciliation_needed', $event->status);
        $this->assertSame(10000, (int) $event->amount_vnd);
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertSame(0, $v->transactions()->where('status', 'confirmed')->count());
        $this->assertSame(0, CustomerBalanceLedger::where('payment_voucher_id', $v->id)->count());
    }
}
