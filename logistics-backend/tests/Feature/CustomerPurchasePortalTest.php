<?php

namespace Tests\Feature;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\GraphQL\Resolvers\CnPackageResolver;
use App\GraphQL\Resolvers\OrderResolver;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\OrderTracking;
use App\Models\PaymentAccount;
use App\Models\ShippingRate;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Auth\PermissionService;
use App\Services\Orders\CrossBorderShipping;
use App\Services\Orders\CustomerPurchaseRequestService;
use App\Services\Orders\OrderPricingService;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Shipping\PartnerBatchCostService;
use App\Services\Shipping\ShippingRateService;
use App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CustomerPurchasePortalTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('business.writes_enabled', true);
    }

    public function test_customer_submits_browser_cart_snapshot_into_existing_orders_domain(): void
    {
        $account = $this->authenticate();
        $response = $this->postJson('/customer-portal/purchase-requests', $this->payload())
            ->assertCreated()->assertJsonPath('idempotent_replay', false)
            ->assertJsonPath('order.status', 'pending')->assertJsonPath('order.product_total_cny', '25.00');

        $orderId = $response->json('order.id');
        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'customer_id' => $account->customer_id,
            'creation_source' => Order::SOURCE_CUSTOMER_PORTAL,
            'submitted_by_customer_account_id' => $account->id,
            'created_by' => null,
            'account_manager_id' => null,
        ]);
        $this->assertNotNull(Order::query()->findOrFail($orderId)->submitted_at);
        $this->assertDatabaseHas('order_items', ['order_id' => $orderId, 'color' => 'Đỏ', 'size' => 'L', 'price_cny' => 12.5]);
        $this->assertSame('sku-red-l', $response->json('order.items.0.source_sku_id'));
        $this->assertSame(['Màu' => 'Đỏ', 'Kích thước' => 'L'], $response->json('order.items.0.selected_attributes'));
        $this->assertSame('25.00', $response->json('order.items.0.reference_subtotal_cny'));
        $this->assertSame('Kiểm tra đường may', $response->json('order.items.0.note'));
        $this->assertSame('Khách customer', $response->json('order.customer_contact.name'));
        $this->assertNull($response->json('order.account_manager'));
        $this->assertNull($response->json('order.payment'));
    }

    public function test_submission_is_idempotent_and_rejects_changed_content_for_the_same_key(): void
    {
        $account = $this->authenticate('idempotent');
        $payload = $this->payload();
        $first = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated()->json('order.id');
        $second = $this->postJson('/customer-portal/purchase-requests', $payload)
            ->assertOk()->assertJsonPath('idempotent_replay', true)->json('order.id');
        $this->assertSame($first, $second);
        $this->assertSame(1, Order::query()->where('customer_id', $account->customer_id)->whereKey($first)->count());

        $payload['items'][0]['quantity'] = 3;
        $this->postJson('/customer-portal/purchase-requests', $payload)->assertConflict();
    }

    public function test_customer_submission_does_not_assign_an_existing_or_active_employee(): void
    {
        $account = $this->authenticate('no-fake-staff');
        $existingOrder = Order::query()->first();

        $orderId = $this->postJson('/customer-portal/purchase-requests', $this->payload())
            ->assertCreated()
            ->assertJsonPath('order.creation_source', Order::SOURCE_CUSTOMER_PORTAL)
            ->json('order.id');

        $order = Order::query()->findOrFail($orderId);
        $this->assertSame($account->id, $order->submitted_by_customer_account_id);
        $this->assertNull($order->created_by);
        $this->assertNull($order->account_manager_id);
        if ($existingOrder?->created_by) {
            $this->assertNotSame($existingOrder->created_by, $order->created_by);
        }
    }

    public function test_assigning_staff_later_does_not_rewrite_customer_creation_provenance(): void
    {
        $account = $this->authenticate('assign-later');
        $orderId = $this->postJson('/customer-portal/purchase-requests', $this->payload())->assertCreated()->json('order.id');
        $staff = $this->staff('assignment');
        Auth::guard('web')->login($staff);

        app(OrderResolver::class)->update(null, [
            'id' => $orderId,
            'input' => ['account_manager_id' => $staff->id],
        ]);

        $order = Order::query()->findOrFail($orderId);
        $this->assertSame($account->id, $order->submitted_by_customer_account_id);
        $this->assertSame(Order::SOURCE_CUSTOMER_PORTAL, $order->creation_source);
        $this->assertNull($order->created_by);
        $this->assertSame($staff->id, $order->account_manager_id);
    }

    public function test_staff_created_order_keeps_the_actual_employee_as_creator(): void
    {
        $account = $this->account('staff-created');
        $staff = $this->staff('creator');
        Auth::guard('web')->login($staff);

        $order = app(OrderResolver::class)->create(null, ['input' => [
            'customer_id' => $account->customer_id,
            'note' => 'Nhân viên tạo trực tiếp',
            'items' => [[
                'product_name' => 'Sản phẩm do nhân viên nhập',
                'product_link' => 'https://item.taobao.com/item.htm?id=staff-created',
                'price_cny' => 10,
                'quantity' => 1,
            ]],
        ]]);

        $this->assertSame(Order::SOURCE_ADMIN_PORTAL, $order->creation_source);
        $this->assertSame($staff->id, $order->created_by);
        $this->assertNull($order->submitted_by_customer_account_id);
        $this->assertNull($order->submitted_at);
    }

    public function test_two_skus_of_the_same_product_are_saved_as_distinct_items(): void
    {
        $this->authenticate('two-skus');
        $payload = $this->payload();
        $second = $payload['items'][0];
        $second['local_item_id'] = 'local-'.Str::uuid();
        $second['sku_id'] = 'sku-blue-m';
        $second['selected_attributes'] = ['Màu' => 'Xanh', 'Kích thước' => 'M'];
        $second['variant_label'] = 'Xanh / M';
        $second['color'] = 'Xanh';
        $second['size'] = 'M';
        $payload['items'][] = $second;

        $response = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated();

        $this->assertCount(2, $response->json('order.items'));
        $this->assertSame('sku-red-l', $response->json('order.items.0.source_sku_id'));
        $this->assertSame('sku-blue-m', $response->json('order.items.1.source_sku_id'));
    }

    public function test_identity_is_session_owned_and_other_customers_cannot_read_the_order(): void
    {
        $owner = $this->authenticate('owner');
        $other = $this->account('other');
        $payload = $this->payload();
        $payload['customer_id'] = $other->customer_id;
        $orderId = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated()->json('order.id');
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'customer_id' => $owner->customer_id]);

        auth('customer')->logout();
        $this->actingAs($other, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $other->password)]);
        $this->getJson('/customer-portal/orders/'.$orderId)->assertNotFound();
    }

    public function test_unknown_reference_price_is_explicitly_marked_unknown(): void
    {
        $this->authenticate('unknown-price');
        $payload = $this->payload();
        $payload['items'][0]['reference_price_cny'] = null;
        $response = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated();
        $this->assertNull($response->json('order.items.0.price_cny'));
        $this->assertFalse($response->json('order.items.0.reference_price_known'));
        $this->assertNull($response->json('order.items.0.reference_subtotal_cny'));
    }

    public function test_chinese_and_multilingual_item_metadata_remains_valid_utf8_across_order_endpoints(): void
    {
        $this->authenticate('unicode-order');
        $payload = $this->payload();
        $payload['items'][0]['title'] = '儿童包装套装 — Áo trẻ em — 日本語';
        $payload['items'][0]['variant_label'] = '包装: 3包';
        $payload['items'][0]['selected_attributes'] = ['商品规格' => '升级包装【3包】', '颜色分类' => '蓝色'];
        $payload['items'][0]['product_note'] = 'Giữ nguyên ký tự 中文, Tiếng Việt và emoji 🎁';

        $created = $this->postJson('/customer-portal/purchase-requests', $payload)
            ->assertCreated()
            ->assertJsonPath('order.items.0.product_name', '儿童包装套装 — Áo trẻ em — 日本語')
            ->assertJsonPath('order.items.0.variant_label', '包装: 3包')
            ->assertJsonPath('order.items.0.selected_attributes.商品规格', '升级包装【3包】')
            ->assertJsonPath('order.items.0.selected_attributes.颜色分类', '蓝色');

        $orderId = $created->json('order.id');
        $this->getJson('/customer-portal/orders?per_page=10')->assertOk()
            ->assertJsonPath('orders.0.items.0.product_name', '儿童包装套装 — Áo trẻ em — 日本語')
            ->assertJsonPath('orders.0.items.0.variant_label', '包装: 3包');
        $this->getJson('/customer-portal/orders/'.$orderId)->assertOk()
            ->assertJsonPath('order.items.0.selected_attributes.商品规格', '升级包装【3包】');
        $this->getJson('/customer-portal/orders/'.$orderId.'/history')->assertOk()
            ->assertJsonPath('order_id', $orderId);
    }

    public function test_mixed_unicode_order_list_keeps_pagination_prices_status_and_ownership(): void
    {
        $owner = $this->authenticate('unicode-pagination');
        $expectedIds = [];
        foreach (['Đơn hợp lệ', '商品包装', 'Unicode 🎁 café'] as $index => $title) {
            $payload = $this->payload();
            $payload['idempotency_key'] = (string) Str::uuid();
            $payload['items'][0]['local_item_id'] = 'local-'.Str::uuid();
            $payload['items'][0]['title'] = $title;
            $payload['items'][0]['reference_price_cny'] = 10 + $index;
            $expectedIds[] = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated()->json('order.id');
        }

        $firstPage = $this->getJson('/customer-portal/orders?per_page=2&page=1')->assertOk()
            ->assertJsonCount(2, 'orders')->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('statistics.total', 3);
        $secondPage = $this->getJson('/customer-portal/orders?per_page=2&page=2')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('pagination.total', 3);

        $returned = collect([...$firstPage->json('orders'), ...$secondPage->json('orders')]);
        $this->assertEqualsCanonicalizing($expectedIds, $returned->pluck('id')->all());
        $this->assertSame(['pending'], $returned->pluck('status')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(['10.00', '11.00', '12.00'], $returned->pluck('items.0.price_cny')->all());

        auth('customer')->logout();
        $other = $this->account('unicode-pagination-other');
        $this->actingAs($other, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $other->password)]);
        $this->getJson('/customer-portal/orders?per_page=10')->assertOk()
            ->assertJsonCount(0, 'orders')->assertJsonPath('pagination.total', 0);
        $this->getJson('/customer-portal/orders/'.$expectedIds[0])->assertNotFound();
        $this->assertNotSame($owner->customer_id, $other->customer_id);
    }

    public function test_platform_url_required_sku_auth_and_write_guard_are_enforced(): void
    {
        $this->postJson('/customer-portal/purchase-requests', $this->payload())->assertUnauthorized();
        $this->authenticate('validation');
        $payload = $this->payload();
        $payload['items'][0]['product_url'] = 'https://detail.1688.com/offer/123.html';
        $payload['items'][0]['sku_id'] = null;
        $this->postJson('/customer-portal/purchase-requests', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.product_url', 'items.0.sku_id']);

        Config::set('business.writes_enabled', false);
        $this->postJson('/customer-portal/purchase-requests', $this->payload())
            ->assertStatus(423)->assertJsonPath('code', 'BUSINESS_WRITES_LOCKED');
    }

    public function test_cart_with_legacy_payload_is_rejected_at_checkout_before_order_creation(): void
    {
        $account = $this->authenticate('legacy-checkout');
        $payload = $this->payload();
        unset($payload['delivery_method'], $payload['collection_method'], $payload['vn_warehouse_id'], $payload['warehouse_confirmed']);
        $this->postJson('/customer-portal/purchase-requests', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('customer_address_id');
        $this->assertDatabaseMissing('orders', ['customer_id' => $account->customer_id]);
    }

    public function test_order_and_items_are_rolled_back_when_pricing_fails_inside_transaction(): void
    {
        $account = $this->authenticate('rollback');
        $payload = $this->payload();
        $key = $payload['idempotency_key'];
        $pricing = \Mockery::mock(OrderPricingService::class);
        $pricing->shouldReceive('recalculateOrderItemAmounts')->once()->andThrow(new \RuntimeException('pricing failed'));
        $this->app->instance(OrderPricingService::class, $pricing);

        try {
            $this->postJson('/customer-portal/purchase-requests', $payload);
        } catch (\RuntimeException) {
            // The assertion below verifies that the transaction removed both writes.
        }

        $this->assertDatabaseMissing('orders', ['customer_id' => $account->customer_id, 'order_code' => 'REQ-'.strtoupper(substr(hash('sha256', $account->customer_id.'|'.$key), 0, 20))]);
    }

    public function test_dashboard_analytics_groups_owned_orders_without_counting_items_as_orders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00'));
        $account = $this->authenticate('dashboard-owner');

        $first = $this->payload();
        $first['items'][] = [...$first['items'][0], 'local_item_id' => 'local-'.Str::uuid(), 'reference_price_cny' => 7.5, 'quantity' => 1];
        $octoberId = $this->postJson('/customer-portal/purchase-requests', $first)->assertCreated()->json('order.id');
        Order::query()->whereKey($octoberId)->update(['created_at' => '2026-10-10 08:00:00', 'status' => 'purchasing']);

        $unknown = $this->payload();
        $unknown['idempotency_key'] = (string) Str::uuid();
        $unknown['items'][0]['local_item_id'] = 'local-'.Str::uuid();
        $unknown['items'][0]['reference_price_cny'] = null;
        $novemberId = $this->postJson('/customer-portal/purchase-requests', $unknown)->assertCreated()->json('order.id');
        Order::query()->whereKey($novemberId)->update(['status' => 'pending']);

        auth('customer')->logout();
        $other = $this->authenticate('dashboard-other');
        $otherOrder = $this->postJson('/customer-portal/purchase-requests', $this->payload())->assertCreated()->json('order.id');
        $this->assertNotSame($account->customer_id, $other->customer_id);
        auth('customer')->logout();
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);

        $response = $this->getJson('/customer-portal/dashboard-analytics?months=3')->assertOk()
            ->assertJsonPath('period.months', 3)
            ->assertJsonPath('totals.orders', 2)
            ->assertJsonPath('totals.known_item_count', 2)
            ->assertJsonPath('totals.unknown_item_count', 1);

        $monthly = collect($response->json('monthly'))->keyBy('month');
        $this->assertSame(1, $monthly['2026-10']['order_count']);
        $this->assertSame('32.50', $monthly['2026-10']['reference_value_cny']);
        $this->assertSame(1, $monthly['2026-11']['order_count']);
        $this->assertNull($monthly['2026-11']['reference_value_cny']);
        $this->assertSame('unavailable', $monthly['2026-11']['reference_value_completeness']);
        $this->assertSame(2, collect($response->json('status_distribution'))->sum('count'));
        $this->assertNotContains($otherOrder, [$octoberId, $novemberId]);
    }

    public function test_dashboard_analytics_validates_period_and_returns_empty_months(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00:00'));
        $this->authenticate('dashboard-empty');
        $this->getJson('/customer-portal/dashboard-analytics?months=5')->assertUnprocessable();
        $response = $this->getJson('/customer-portal/dashboard-analytics?months=6')->assertOk()
            ->assertJsonPath('totals.orders', 0)
            ->assertJsonCount(6, 'monthly');
        $this->assertSame([0], collect($response->json('monthly'))->pluck('order_count')->unique()->values()->all());
        $this->assertSame([], $response->json('status_distribution'));
    }

    public function test_cross_border_checkout_requires_available_route_and_replays_both_services_safely(): void
    {
        $account = $this->authenticate('cross-border-checkout');
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $path = '/customer-portal/purchase-requests';
        $fast = $payload + ['cross_border_service_id' => $catalog['services']['fast'], 'cross_border_route_id' => $catalog['route']];
        $this->getJson('/customer-portal/purchase-checkout/options')->assertOk()->assertJsonPath('cross_border_enabled', false)
            ->assertJsonCount(0, 'cross_border_options');
        $this->postJson($path, $fast)->assertUnprocessable();
        config(['cross_border.enabled' => true]);
        $this->getJson('/customer-portal/purchase-checkout/options')->assertOk()->assertJsonPath('cross_border_enabled', true)
            ->assertJsonFragment(['code' => 'normal', 'eta_min_days' => 5])->assertJsonFragment(['code' => 'fast', 'eta_max_days' => 4]);

        $this->postJson($path, [...$fast, 'cross_border_route_id' => 2147483647])->assertUnprocessable();
        $this->assertSame(0, Order::query()->where('customer_id', $account->customer_id)->count());
        $first = $this->postJson($path, $fast)->assertCreated()->assertJsonPath('order.cross_border_shipping.service.code', 'fast')
            ->assertJsonPath('order.cross_border_shipping.status', 'confirmed')->json('order.id');
        $this->postJson($path, $fast)->assertOk()->assertJsonPath('order.id', $first)->assertJsonPath('idempotent_replay', true);
        $selected = Order::findOrFail($first);
        $this->assertSame('pending', $selected->status);
        $this->assertNull($selected->crossBorderSelection->confirmed_by);
        $this->assertNotNull($selected->crossBorderSelection->confirmed_at);
        $normal = [...$fast, 'cross_border_service_id' => $catalog['services']['normal']];
        $this->postJson($path, $normal)->assertConflict();
        $this->postJson($path, [...$normal, 'idempotency_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('order.cross_border_shipping.service.code', 'normal');
        $this->assertSame(2, Order::query()->where('customer_id', $account->customer_id)->count());
        $this->assertSame('prepaid', Order::findOrFail($first)->deliveryRequest->checkout_method);
    }

    public function test_cross_border_admin_only_confirms_or_proposes_and_customer_owns_acceptance(): void
    {
        config(['cross_border.enabled' => true]);
        $account = $this->authenticate('cross-border-owner');
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $order = $this->postJson('/customer-portal/purchase-requests', $payload + [
            'cross_border_service_id' => $catalog['services']['fast'], 'cross_border_route_id' => $catalog['route'],
        ])->assertCreated()->json('order.id');

        $admin = $this->crossBorderStaff(['orders.read', 'orders.update']);
        $this->actingAs($admin, 'api');
        $path = "/api/orders/{$order}/cross-border";
        $this->getJson($path)->assertOk()->assertJsonPath('selection.version', 1)->assertJsonCount(1, 'selection.history');
        DB::table('partner_service_offerings')->where('id', $catalog['offerings']['fast'])->update(['is_active' => false]);
        $this->patchJson($path, ['action' => 'confirm', 'version' => 1])->assertOk();
        $this->patchJson($path, ['action' => 'propose', 'version' => 1, 'service_id' => $catalog['services']['normal'],
            'route_id' => $catalog['route'], 'reason' => 'Tuyến tạm ngừng phục vụ Nhanh'])
            ->assertOk()->assertJsonPath('selection.status', 'change_requested')->assertJsonPath('selection.service.code', 'fast');
        $this->patchJson($path, ['action' => 'confirm', 'version' => 1])->assertConflict();
        $this->patchJson($path, ['action' => 'confirm', 'version' => 2])->assertConflict();

        $this->authenticate('cross-border-other');
        $accept = "/customer-portal/orders/{$order}/cross-border/accept";
        $this->postJson($accept, ['version' => 2])->assertNotFound();
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
        $this->postJson($accept, ['version' => 1])->assertConflict();
        $this->postJson($accept, ['version' => 2])->assertOk()->assertJsonPath('order.cross_border_shipping.service.code', 'normal')
            ->assertJsonPath('order.cross_border_shipping.status', 'confirmed');
        $this->actingAs($admin, 'api')->patchJson($path, ['action' => 'confirm', 'version' => 3])
            ->assertOk()->assertJsonCount(3, 'selection.history')->assertJsonPath('selection.status', 'confirmed')
            ->assertJsonPath('selection.confirmed_by', null);
        $this->assertSame('prepaid', Order::findOrFail($order)->deliveryRequest->checkout_method);
    }

    public function test_confirmed_packages_group_only_with_matching_route_service_and_partner_then_lock_on_dispatch(): void
    {
        config(['cross_border.enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $normal = $this->crossBorderPackages($payload, $catalog, 'normal', $admin);
        $fast = $this->crossBorderPackages($payload, $catalog, 'fast', $admin);
        $pendingAccount = $this->account('pending-batch-service');
        $pendingOrder = app(CustomerPurchaseRequestService::class)->submit($pendingAccount->customer_id, $pendingAccount->id, [
            ...$payload, 'cross_border_service_id' => $catalog['services']['fast'], 'cross_border_route_id' => $catalog['route'],
        ])['order'];
        $this->assertSame('confirmed', $pendingOrder->crossBorderSelection->status);
        $pendingOrder->crossBorderSelection->forceFill(['status' => 'requested', 'confirmed_at' => null])->save();
        $pendingPackage = $this->receiveCrossBorderPackage($pendingOrder, $catalog['cn'], $admin);
        $this->assertNull($pendingPackage->cross_border_service_id);
        $this->postJson('/graphql', ['query' => 'query ($source: ID!) {
            cnBatchReceivingOptions(warehouse_id: $source) { cross_border_enabled cross_border_offerings { id service { code } route { vn_warehouse_id } partner { name } } }
        }', 'variables' => ['source' => (string) $catalog['cn']]])
            ->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.cnBatchReceivingOptions.cross_border_enabled', true)
            ->assertJsonCount(2, 'data.cnBatchReceivingOptions.cross_border_offerings');
        $resolver = app(CnBatchResolver::class);
        $make = fn (array $packages, string $service) => $resolver->addPackages(null, ['input' => [
            'cn_package_ids' => array_map(fn ($package) => $package->id, $packages),
            'cross_border_offering_id' => $catalog['offerings'][$service],
        ]]);
        try {
            $make([$pendingPackage], 'fast');
            $this->fail('A package without confirmation entered a managed batch.');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('chưa có dịch vụ đã xác nhận', $exception->getMessage());
        }
        try {
            $make([$normal[0], $fast[0]], 'normal');
            $this->fail('Mixed services were accepted.');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('khác dịch vụ', $exception->getMessage());
        }
        try {
            $resolver->addPackages(null, ['input' => ['cn_package_ids' => [$normal[0]->id], 'destination_warehouse_id' => $payload['vn_warehouse_id']]]);
            $this->fail('Managed package entered a legacy batch.');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('gom vào lô theo dịch vụ', $exception->getMessage());
        }
        $normalBatch = $make($normal, 'normal');
        $extra = $this->receiveCrossBorderPackage($normal[0]->order, $catalog['cn'], $admin);
        $secondNormal = $this->postJson('/graphql', ['query' => 'mutation ($input: AddPackagesToCnBatchInput!) {
            addPackagesToCnBatch(input: $input) { id shipping_type packages { cross_border_route_id } }
        }', 'variables' => ['input' => [
            'cross_border_offering_id' => (string) $catalog['offerings']['normal'], 'cn_package_ids' => [(string) $extra->id],
        ]]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.addPackagesToCnBatch.shipping_type', 'normal')
            ->assertJsonPath('data.addPackagesToCnBatch.packages.0.cross_border_route_id', (string) $catalog['route'])
            ->json('data.addPackagesToCnBatch.id');
        $this->assertNotEquals($normalBatch->id, $secondNormal);
        $this->assertSame($normal[0]->order_id, $extra->order_id);
        $fastBatch = $make($fast, 'fast');
        $this->assertSame('normal', $normalBatch->shipping_type);
        $this->assertSame('fast', $fastBatch->shipping_type);
        $this->assertSame($admin->id, $fastBatch->created_by);
        $this->assertSame($catalog['partner'], $fastBatch->logistics_partner_id);
        $this->assertCount(2, $normalBatch->packages);
        $this->assertNotEquals($normal[0]->order->customer_id, $normal[1]->order->customer_id);

        $review = $resolver->dispatchReview(null, ['id' => $fastBatch->id]);
        $fields = [
            'destination_warehouse_id' => $payload['vn_warehouse_id'], 'shipping_type' => 'fast', 'packaging_type' => 'carton',
            'transport_container_count' => 1, 'actual_batch_weight' => 5, 'package_material_weight' => 0.5,
            'actual_length' => 20, 'actual_width' => 20, 'actual_height' => 20, 'carrier_name' => 'QA Logistics',
            'departed_at' => now()->utc()->subMinute()->toDateTimeString(), 'expected_arrival_at' => now()->utc()->addDays(3)->toDateTimeString(),
        ];
        for ($step = 1; $step <= 3; $step++) {
            $input = [
                'review_version' => $review['version'], 'expected_revision' => $step - 1, 'step' => $step, 'complete' => true,
                'reviewed_package_ids' => array_map(fn ($package) => $package->id, $fast),
                'review_checks' => ['reviewedIssues', 'reviewedList', 'reviewedRoute'], 'fields' => $fields,
            ];
            if ($step === 1) {
                try {
                    $resolver->saveDispatchProgress(null, ['id' => $fastBatch->id, 'input' => [...$input, 'fields' => [...$fields, 'shipping_type' => 'normal']]]);
                    $this->fail('Dispatch allowed changing the service.');
                } catch (CnPackageInputException $exception) {
                    $this->assertStringContainsString('phải khớp', $exception->getMessage());
                }
            }
            $resolver->saveDispatchProgress(null, ['id' => $fastBatch->id, 'input' => $input]);
        }
        $handedOver = $resolver->dispatch(null, ['id' => $fastBatch->id, 'input' => ['progress_revision' => 3]]);
        $this->assertSame('exporting', $handedOver->status);
        $this->assertSame($admin->id, $handedOver->handed_over_by);
        $this->assertNull($handedOver->partner_confirmed_by);
        $this->assertNull($handedOver->partner_confirmed_at);
        $this->assertSame('internal', $handedOver->dispatch_snapshot['packing_confirmation']['actor_type']);
        $this->assertSame((string) $admin->id, $handedOver->dispatch_snapshot['packing_confirmation']['user_id']);
        $this->assertNotNull($fast[0]->fresh()->service_locked_at);
        $this->assertSame('fast', $handedOver->dispatch_snapshot['packages'][0]['cross_border_service']['code']);

        $historical = DB::table('payment_vouchers')->insertGetId([
            'voucher_code' => 'CB-HIST-'.Str::random(8), 'customer_id' => $fast[0]->order->customer_id, 'total_amount' => '11000.00',
        ]);
        $baseline = (array) DB::table('payment_vouchers')->where('id', $historical)->first();
        $receipt = VnBatchReceipt::query()->create(['cn_batch_id' => $fastBatch->id, 'vn_warehouse_id' => $payload['vn_warehouse_id'],
            'batch_code' => $fastBatch->batch_code, 'status' => 'confirmed']);
        $vnPackage = VnPackage::query()->create(['cn_batch_id' => $fastBatch->id, 'cn_package_id' => $fast[0]->id,
            'vn_batch_receipt_id' => $receipt->id, 'tracking_number_snapshot' => $fast[0]->tracking_number, 'actual_weight' => 2,
            'inspection_status' => 'inspected', 'received_at' => now()]);
        DB::table('shipping_rates')->where('name', 'QA availability fast')->where('cross_border_route_id', $catalog['route'])->delete();
        $testRate = ShippingRate::query()->forceCreate([
            'name' => 'Inactive QA fast', 'cross_border_service_id' => $catalog['services']['fast'], 'cross_border_route_id' => $catalog['route'],
            'valid_from' => '2026-01-01', 'valid_to' => '2099-01-01', 'status' => 'inactive',
        ]);
        $this->assertNull(app(ShippingRateService::class)->findExactCrossBorderRate($catalog['services']['fast'], $catalog['route']));
        try {
            app(PaymentVoucherService::class)->preview(['package_ids' => [$vnPackage->id]]);
            $this->fail('Managed package fell back to the legacy rate.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            $this->assertStringContainsString('chưa có bảng giá khả dụng', $exception->getMessage());
        }
        $testRate->update(['status' => 'active']);
        $rates = app(ShippingRateService::class);
        $this->assertSame($testRate->id, $rates->findExactCrossBorderRate($catalog['services']['fast'], $catalog['route'])->id);
        $this->assertNotSame($testRate->id, $rates->findActiveRate()?->id);
        try {
            app(PaymentVoucherService::class)->preview(['package_ids' => [$vnPackage->id]]);
            $this->fail('An exact rate was used while service billing was still disabled.');
        } catch (HttpException $exception) {
            $this->assertStringContainsString('Tính cước theo dịch vụ chưa được kích hoạt', $exception->getMessage());
        }
        $this->assertSame($baseline, (array) DB::table('payment_vouchers')->where('id', $historical)->first());
    }

    public function test_partner_scope_covers_both_warehouse_and_company_and_create_permission_cannot_dispatch(): void
    {
        config(['cross_border.enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $normal = $this->crossBorderPackages($payload, $catalog, 'normal', $admin);
        $fast = $this->crossBorderPackages($payload, $catalog, 'fast', $admin);
        $otherPartner = DB::table('logistics_partners')->insertGetId(['code' => Str::random(12), 'name' => 'Other', 'status' => 'active']);
        $otherOffering = DB::table('partner_service_offerings')->insertGetId([
            'partner_id' => $otherPartner, 'route_id' => $catalog['route'], 'service_id' => $catalog['services']['fast'], 'is_active' => true,
        ]);
        $otherBatch = app(CnBatchResolver::class)->addPackages(null, ['input' => [
            'cross_border_offering_id' => $otherOffering, 'cn_package_ids' => [$fast[0]->id],
        ]]);

        $partner = $this->crossBorderStaff(['all', 'cn_batches.create', 'cn_batches.read', 'shipping_rates.update'], true);
        DB::table('partner_user_warehouses')->insert([
            'user_id' => $partner->id, 'partner_id' => $catalog['partner'], 'cn_warehouse_id' => $catalog['cn'],
        ]);
        $base = '/api/partner-transport';
        $this->actingAs($partner, 'api')->getJson($base)->assertOk()->assertJsonCount(2, 'offerings')->assertJsonCount(0, 'batches');
        $this->getJson("$base/batches/{$otherBatch->id}/review")->assertNotFound();
        $this->postJson("$base/batches", ['cross_border_offering_id' => $otherOffering, 'cn_package_ids' => [$normal[0]->id]])->assertForbidden();

        $otherCatalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $offSite = DB::table('partner_service_offerings')->insertGetId([
            'partner_id' => $catalog['partner'], 'route_id' => $otherCatalog['route'], 'service_id' => $catalog['services']['normal'], 'is_active' => true,
        ]);
        $this->getJson("$base?offering_id={$offSite}")->assertNotFound();
        $this->postJson("$base/batches", ['cross_border_offering_id' => $offSite, 'cn_package_ids' => [$normal[0]->id]])->assertForbidden();
        $mine = $this->postJson("$base/batches", ['cross_border_offering_id' => $catalog['offerings']['normal'],
            'cn_package_ids' => [$normal[0]->id, $normal[1]->id]])->assertCreated()->assertJsonPath('created_by', $partner->id)->json('id');
        $this->getJson("$base/batches/{$mine}/review")->assertOk()->assertJsonPath('can_dispatch', false)
            ->assertJsonMissingPath('packages.0.order_id')->assertJsonMissingPath('review.progress.fields.freight_cost');
        $this->postJson("$base/batches/{$mine}/dispatch", ['progress_revision' => 1])->assertForbidden();
        $this->assertFalse(app(PermissionService::class)->allows($partner, 'shipping_rates.update'));
        $this->assertFalse(app(PermissionService::class)->allows($partner, 'orders.read'));
    }

    public function test_phase_three_prices_contract_and_customer_independently_from_checkout_to_voucher(): void
    {
        config(['cross_border.enabled' => true, 'cross_border.partner_cost_enabled' => true, 'cross_border.customer_billing_enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $normal = $this->crossBorderPackages($payload, $catalog, 'normal', $admin);
        $fast = $this->crossBorderPackages($payload, $catalog, 'fast', $admin);
        $normalCard = $this->partnerCard($catalog, 'normal', [22000, 20000, 18000], 'active');
        $fastCard = $this->partnerCard($catalog, 'fast', [36000, 33000, 30000], 'draft');
        $normalRate = $this->retailRate($catalog, 'normal', [35000, 32000, 29000], 'inactive', id: 851);
        $fastRate = $this->retailRate($catalog, 'fast', [55000, 50000, 46000], 'inactive', id: 852);
        $this->legacyRate();
        $vouchers = app(PaymentVoucherService::class);
        $batches = app(CnBatchResolver::class);
        $normalBatch = $this->prepareRatedBatch($catalog, 'normal', $normal, 20);
        $fastBatch = $this->prepareRatedBatch($catalog, 'fast', $fast, 60);
        try {
            $batches->addPackages(null, ['input' => [
                'cn_package_ids' => [$normal[0]->id], 'cross_border_offering_id' => $catalog['offerings']['normal'],
            ]]);
            $this->fail('A package already assigned to a batch could be assigned again.');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('đã thuộc lô', $exception->getMessage());
        }
        $this->assertSame(1, $normal[0]->batchPackages()->count());
        $dispatch = fn ($batch) => $batches->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => 3]]);
        try {
            $dispatch($fastBatch);
            $this->fail('Draft fast card cannot be used, even while a normal card is active.');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('bảng giá vốn có hiệu lực', $exception->getMessage());
        }
        $this->assertSame('pending', $fastBatch->fresh()->status);
        $this->assertFalse($fastBatch->partnerCost()->exists());
        DB::table('partner_rate_cards')->where('id', $fastCard)->update(['status' => 'active']);

        $dispatch($normalBatch);
        $dispatch($fastBatch);
        $dispatch($fastBatch);
        $normalCost = $normalBatch->partnerCost()->sole();
        $fastCost = $fastBatch->partnerCost()->sole();
        $this->assertSame($normalCard, $normalCost->rate_card_id);
        $this->assertSame($fastCard, $fastCost->rate_card_id);
        $this->assertSame('5.000', $normalCost->chargeable_weight);
        $this->assertSame('10.000', $fastCost->chargeable_weight);
        $this->assertSame('4.500', $fastCost->rate_snapshot['weights']['goods_kg']);
        $this->assertSame('0.500', $fastCost->rate_snapshot['weights']['packaging_kg']);
        $this->assertSame('110000.00', $normalCost->estimated_total);
        $this->assertSame('345000.00', $fastCost->estimated_total);
        $this->assertSame('progressive', $fastCost->rate_snapshot['calculation_method']);
        $this->assertSame(['5.000', '5.000'], array_column($fastCost->rate_snapshot['charged_tiers'], 'charged_weight'));

        $path = "/api/cn-batches/{$fastBatch->id}/partner-cost";
        $partner = $this->crossBorderStaff(['cn_batches.read', 'payments.read', 'payments.confirm', 'all'], true);
        DB::table('partner_user_warehouses')->insert(['user_id' => $partner->id, 'partner_id' => $catalog['partner'], 'cn_warehouse_id' => $catalog['cn']]);
        $this->actingAs($partner, 'api')->getJson($path)->assertForbidden();
        $this->getJson("/api/partner-transport/batches/{$fastBatch->id}/review")->assertOk()
            ->assertJsonMissingPath('batch.estimated_total')->assertJsonMissingPath('batch.rate_snapshot');
        $this->postJson("$path/confirm", ['freight' => '345000', 'surcharge' => '1', 'reason' => 'Bổ sung'])->assertForbidden();

        $this->actingAs($admin, 'api')->getJson($path)->assertOk()->assertJsonPath('cost.estimated_total', '345000.00');
        $baselineTransactions = DB::table('payment_transactions')->count();
        $this->postJson("$path/confirm", ['freight' => '345000', 'surcharge' => '1'])->assertUnprocessable();
        DB::table('partner_rate_tiers')->where('rate_card_id', $fastCard)->where('sort_order', 2)->update(['unit_price' => 99000]);
        $confirm = ['freight' => '345000', 'surcharge' => '1', 'reason' => 'Phụ phí đối soát QA'];
        $this->postJson("$path/confirm", $confirm)->assertOk()->assertJsonPath('cost.confirmed_total', '345001.00');
        $this->postJson("$path/confirm", $confirm)->assertOk();
        $this->postJson("$path/confirm", [...$confirm, 'surcharge' => '2'])->assertConflict();
        $this->assertSame('33000.00', $fastCost->fresh()->rate_snapshot['tier']['unit_price']);
        $this->assertSame(['172501.00', '172500.00'], $fastCost->allocations()->orderBy('cn_package_id')->pluck('allocated_amount')->all());
        $this->assertSame('345001.00', $fastCost->allocations()->sum('allocated_amount'));
        $this->assertSame($baselineTransactions, DB::table('payment_transactions')->count());

        $normalVn = $this->receiveRatedPackage($normalBatch, $normal, 10);
        $fastVn = $this->receiveRatedPackage($fastBatch, $fast, 12);
        try {
            $vouchers->preview(['package_ids' => [$fastVn->id]]);
            $this->fail('Inactive retail pricing must not fall back to the common rate.');
        } catch (HttpException $exception) {
            $this->assertStringContainsString('Chưa có bảng giá khả dụng', $exception->getMessage());
        }
        DB::table('shipping_rates')->whereIn('id', [$normalRate, $fastRate])->update(['status' => 'active']);
        $this->assertSame(1, app(ShippingRateService::class)->findActiveRate()->id);
        DB::table('payment_accounts')->update(['is_default' => false]);
        PaymentAccount::query()->create(['bank_name' => 'QA', 'account_number' => '123456789', 'account_holder' => 'QA', 'is_default' => true, 'is_active' => true]);
        foreach ([
            [$normalVn, 'normal', $normalRate, '5.000', 175000],
            [$fastVn, 'fast', $fastRate, '6.000', 325000],
        ] as [$vn, $service, $rate, $weight, $amount]) {
            $input = ['package_ids' => [$vn->id], 'request_uuid' => (string) Str::uuid()];
            $voucher = $vouchers->create($input);
            $package = $voucher->packages()->sole();
            $line = $voucher->items()->where('item_type', 'weight_fee')->sole();
            $snapshot = $line->metadata['cross_border_rate'];
            $this->assertSame($service, $package->service_code_snapshot);
            $this->assertSame($rate, $snapshot['rate_id']);
            $this->assertSame($weight, $snapshot['chargeable_weight']);
            $this->assertSame('progressive', $snapshot['calculation_method']);
            $this->assertSame($service === 'normal' ? ['5.000'] : ['5.000', '1.000'], array_column($snapshot['charged_tiers'], 'charged_weight'));
            $this->assertSame($amount, (int) $line->amount);
            $this->assertSame(1.0, $line->quantity);
            $this->assertSame($amount, (int) $line->unit_price);
            $this->assertSame($amount, (int) $package->shipping_fee);
            $this->assertArrayNotHasKey('partner_cost', $snapshot);
            $this->getJson('/api/orders/'.$vn->cnPackage->order_id.'/cross-border')->assertOk()
                ->assertJsonPath('charges.0.method', 'progressive')->assertJsonPath('charges.0.rate_id', $rate);
            DB::table('shipping_rate_details')->where('rate_id', $rate)->update(['price' => 99999]);
            $this->assertSame($snapshot, $line->fresh()->metadata['cross_border_rate']);
            $this->assertSame($amount, (int) $package->fresh()->shipping_fee);
            $this->assertSame($voucher->id, $vouchers->create($input)->id);
        }
    }

    public function test_phase_three_retail_boundaries_and_exact_context(): void
    {
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $rates = app(ShippingRateService::class);
        $normal = $this->retailRate($catalog, 'normal', [35000, 32000, 29000], 'active');
        $fast = $this->retailRate($catalog, 'fast', [55000, 50000, 46000], 'active');
        $criteria = ['warehouse_id' => $payload['vn_warehouse_id'], 'date' => now('Asia/Ho_Chi_Minh')->toDateString()];
        foreach (['normal' => [35, 175000, 175032, 335000, 655000, 655029, 1525000], 'fast' => [55, 275000, 275050, 525000, 1025000, 1025046, 2405000]] as $service => $expected) {
            $previous = 0;
            foreach (['0.001', '5.000', '5.001', '10.000', '20.000', '20.001', '50.000'] as $i => $weight) {
                $quote = $rates->calculateCrossBorderFee(BigDecimal::of($weight), $catalog['services'][$service], $catalog['route'], $criteria);
                $this->assertSame($expected[$i], $quote['shipping_fee']);
                $this->assertGreaterThan($previous, $quote['shipping_fee']);
                $previous = $quote['shipping_fee'];
                $this->assertSame($service === 'normal' ? $normal : $fast, $quote['rate']->id);
            }
        }
        $this->assertNull($rates->findExactCrossBorderRate($catalog['services']['fast'], $catalog['route'], ['warehouse_id' => 2147483647]));
        $this->assertNull($rates->findExactCrossBorderRate($catalog['services']['normal'], $catalog['route'], ['date' => '1970-01-01']));
        $group = $this->retailRate($catalog, 'normal', [31000, 30000, 27000], 'active', 'qa-vip', $payload['vn_warehouse_id']);
        $this->assertSame($normal, $rates->findExactCrossBorderRate($catalog['services']['normal'], $catalog['route'], $criteria)->id);
        $this->assertSame($group, $rates->findExactCrossBorderRate($catalog['services']['normal'], $catalog['route'], $criteria + ['customer_type' => 'qa-vip'])->id);
        DB::table('shipping_rates')->where('id', $group)->update(['calculation_method' => null]);
        $legacyQuote = $rates->calculateCrossBorderFee(BigDecimal::of('10.000'), $catalog['services']['normal'], $catalog['route'], $criteria + ['customer_type' => 'qa-vip']);
        $this->assertSame(300000, $legacyQuote['shipping_fee']);
        $this->assertSame('whole_weight', $legacyQuote['rate_snapshot']['calculation_method']);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('lớn hơn 0 kg');
        $rates->calculateCrossBorderFee(BigDecimal::zero(), $catalog['services']['normal'], $catalog['route'], $criteria);
    }

    public function test_phase_three_partner_tier_boundaries_use_the_contract_service_and_never_accept_zero(): void
    {
        config(['cross_border.enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $packages = [
            'normal' => $this->crossBorderPackages($payload, $catalog, 'normal', $admin)[0],
            'fast' => $this->crossBorderPackages($payload, $catalog, 'fast', $admin)[0],
        ];
        $this->partnerCard($catalog, 'normal', [22000, 20000, 18000], 'active');
        $this->partnerCard($catalog, 'fast', [36000, 33000, 30000], 'active');
        $estimate = function (string $service, string $weight) use ($catalog, $packages, $admin) {
            $batch = new CnBatch(['batch_code' => 'QA-'.Str::random(10), 'warehouse_id' => $catalog['cn'],
                'status' => 'pending', 'shipping_type' => $service]);
            $batch->forceFill(['cross_border_service_id' => $catalog['services'][$service], 'cross_border_route_id' => $catalog['route'],
                'logistics_partner_id' => $catalog['partner']])->save();

            return app(PartnerBatchCostService::class)->estimateAtDispatch($batch, collect([$packages[$service]]), [
                'actual_batch_weight' => $weight, 'package_material_weight' => 0,
            ], now('Asia/Ho_Chi_Minh')->toDateString(), $admin->id);
        };

        foreach (['normal' => [22, 110000, 110020, 210000, 410000, 410018, 950000], 'fast' => [36, 180000, 180033, 345000, 675000, 675030, 1575000]] as $service => $expected) {
            $previous = 0;
            foreach (['0.001', '5.000', '5.001', '10.000', '20.000', '20.001', '50.000'] as $i => $weight) {
                $cost = $estimate($service, $weight);
                $this->assertSame($expected[$i].'.00', $cost->estimated_total);
                $this->assertSame($weight, $cost->chargeable_weight);
                $this->assertGreaterThan($previous, (int) $cost->estimated_total);
                $previous = (int) $cost->estimated_total;
            }
        }
        $this->expectException(CnPackageInputException::class);
        $this->expectExceptionMessage('Số cân tính giá vốn');
        $estimate('normal', '0.000');
    }

    public function test_managed_freight_is_rejected_on_graphql_and_partner_api_and_history_is_preserved(): void
    {
        config(['cross_border.enabled' => true, 'cross_border.partner_cost_enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $packages = $this->crossBorderPackages($payload, $catalog, 'normal', $admin);
        $batch = $this->prepareRatedBatch($catalog, 'normal', $packages, 20);
        $batch->refresh();
        $batch->freight_cost = 77.25;
        $historical = $batch->dispatch_progress;
        $historical['fields']['freight_cost'] = 88.5;
        $batch->dispatch_progress = $historical;
        $batch->save();
        $resolver = app(CnBatchResolver::class);
        $input = ['expected_revision' => 3, 'review_version' => $historical['review_version'], 'step' => 3,
            'complete' => true, 'reviewed_package_ids' => $historical['reviewed_package_ids'],
            'review_checks' => $historical['review_checks'], 'fields' => $historical['fields']];
        foreach ([0, 123.45] as $amount) {
            foreach (['progress', 'update', 'dispatch'] as $operation) {
                try {
                    match ($operation) {
                        'progress' => $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => [...$input, 'fields' => [...$input['fields'], 'freight_cost' => $amount]]]),
                        'update' => $resolver->update(null, ['id' => $batch->id, 'input' => ['freight_cost' => $amount]]),
                        'dispatch' => $resolver->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => 3, 'freight_cost' => $amount]]),
                    };
                    $this->fail('Manual freight accepted');
                } catch (CnPackageInputException $exception) {
                    $this->assertStringContainsString('không được nhập', $exception->getMessage());
                }
                $this->assertSame(77.25, $batch->fresh()->freight_cost);
                $this->assertSame($historical, $batch->fresh()->dispatch_progress);
            }
        }
        $this->postJson('/graphql', ['query' => 'mutation ($id: ID!, $input: UpdateCnBatchInput!) { updateCnBatch(id: $id, input: $input) { id } }',
            'variables' => ['id' => (string) $batch->id, 'input' => ['freight_cost' => 100]]])->assertJsonStructure(['errors'])
            ->assertJsonPath('errors.0.extensions.code', 'CN_PACKAGE_INVALID_INPUT');
        $this->postJson('/graphql', ['query' => 'query ($id: ID!) { cnBatchDispatchReview(id: $id) { progress { packing_confirmation { actor_type user_id reason confirmed_at } fields { packing_confirmation_reason } } } }',
            'variables' => ['id' => (string) $batch->id]])->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.cnBatchDispatchReview.progress.packing_confirmation.actor_type', 'internal');
        unset($input['fields']['freight_cost']);
        $saved = $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => $input]);
        $this->assertSame(88.5, $saved['fields']['freight_cost']);
        $this->partnerCard($catalog, 'normal', [22000, 20000, 18000], 'active');
        $resolver->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => 4]]);
        $this->assertSame(77.25, $batch->fresh()->freight_cost);
        $this->assertSame('110000.00', $batch->partnerCost()->sole()->estimated_total);
        $partner = $this->crossBorderStaff(['cn_batches.read', 'cn_batches.update', 'cn_batches.dispatch'], true);
        DB::table('partner_user_warehouses')->insert(['user_id' => $partner->id, 'partner_id' => $catalog['partner'], 'cn_warehouse_id' => $catalog['cn']]);
        $this->actingAs($partner, 'api');
        $this->putJson("/api/partner-transport/batches/{$batch->id}/progress", [...$input, 'fields' => [...$input['fields'], 'freight_cost' => 1]])->assertUnprocessable();
        $this->postJson("/api/partner-transport/batches/{$batch->id}/dispatch", ['progress_revision' => 4, 'freight_cost' => 1])->assertUnprocessable();
        $this->actingAs($admin, 'api');
        $legacy = CnBatch::query()->create(['batch_code' => 'LEGACY-'.Str::random(10), 'warehouse_id' => $catalog['cn'], 'status' => 'pending', 'freight_cost' => 56.75]);
        $resolver->update(null, ['id' => $legacy->id, 'input' => ['note' => 'Legacy retained']]);
        $this->assertSame(56.75, $legacy->fresh()->freight_cost);
        $resolver->update(null, ['id' => $legacy->id, 'input' => ['freight_cost' => 60]]);
        $this->assertSame(60.0, $legacy->fresh()->freight_cost);
    }

    public function test_ordinary_packing_needs_no_reason_and_records_scoped_actor_with_audit(): void
    {
        config(['cross_border.enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $packages = $this->crossBorderPackages($payload, $catalog, 'normal', $admin);
        $batch = $this->prepareRatedBatch($catalog, 'normal', $packages, 20);
        $resolver = app(CnBatchResolver::class);
        $progress = $batch->fresh()->dispatch_progress;
        $this->assertSame('internal', $progress['packing_confirmation']['actor_type']);
        $this->assertNull($progress['packing_confirmation']['reason']);
        $this->assertNull($batch->fresh()->partner_confirmed_by);
        $input = ['expected_revision' => 3, 'review_version' => $progress['review_version'], 'step' => 2, 'complete' => true,
            'reviewed_package_ids' => $progress['reviewed_package_ids'], 'review_checks' => $progress['review_checks'], 'fields' => $progress['fields']];
        unset($input['fields']['packing_confirmation_reason']);
        $reader = $this->crossBorderStaff(['cn_batches.read']);
        $this->actingAs($reader, 'api');
        try {
            $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => $input]);
            $this->fail('Read-only user confirmed packing');
        } catch (CnPackageInputException $exception) {
            $this->assertSame(403, $exception->status);
        }
        $this->assertSame($progress, $batch->fresh()->dispatch_progress);
        $this->actingAs($admin, 'api');
        $saved = $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => $input]);
        $this->assertNull($saved['packing_confirmation']['reason']);
        $this->assertSame((string) $admin->id, $saved['packing_confirmation']['user_id']);
        $input['expected_revision'] = 4;
        $partner = $this->crossBorderStaff(['cn_batches.read', 'cn_batches.update', 'cn_batches.dispatch'], true);
        DB::table('partner_user_warehouses')->insert(['user_id' => $partner->id, 'partner_id' => $catalog['partner'], 'cn_warehouse_id' => $catalog['cn']]);
        $response = $this->actingAs($partner, 'api')->putJson("/api/partner-transport/batches/{$batch->id}/progress", $input);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('packing_confirmation.actor_type', 'partner')
            ->assertJsonPath('packing_confirmation.user_id', (string) $partner->id);
        $this->getJson("/api/partner-transport/batches/{$batch->id}/review")->assertOk()
            ->assertJsonPath('packages.0.actual_length', 10)
            ->assertJsonPath('packages.0.actual_width', 10)
            ->assertJsonPath('packages.0.actual_height', 10);
        $this->assertSame($partner->id, $batch->fresh()->partner_confirmed_by);
        $this->assertNotNull($batch->fresh()->partner_confirmed_at);
        $audit = DB::table('audit_logs')->where('entity_id', $batch->id)->where('action', 'cn_batch_dispatch_progress_saved')->latest('id')->first();
        $this->assertSame('partner', json_decode($audit->after_data, true)['packing_confirmation']['actor_type']);
        $input['expected_revision'] = 5;
        $input['complete'] = false;
        $input['fields']['actual_batch_weight'] = 6;
        $this->putJson("/api/partner-transport/batches/{$batch->id}/progress", $input)->assertOk()->assertJsonPath('completed_through', 1);
        $this->assertNull($batch->fresh()->partner_confirmed_at);
        $this->assertArrayNotHasKey('packing_confirmation', $batch->fresh()->dispatch_progress);
    }

    public function test_cost_confirmation_requires_financial_permission_and_handover_and_ambiguous_cards_fail(): void
    {
        config(['cross_border.enabled' => true, 'cross_border.partner_cost_enabled' => true]);
        $payload = $this->payload();
        $catalog = $this->crossBorderCatalog((int) $payload['vn_warehouse_id']);
        $admin = $this->crossBorderStaff(['all']);
        $this->actingAs($admin, 'api');
        $packages = $this->crossBorderPackages($payload, $catalog, 'normal', $admin);
        $batch = $this->prepareRatedBatch($catalog, 'normal', $packages, 20);
        $card = $this->partnerCard($catalog, 'normal', [22000, 20000, 18000], 'active');
        $extra = $this->partnerCard($catalog, 'normal', [22000, 20000, 18000], 'active');
        try {
            app(CnBatchResolver::class)->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => 3]]);
            $this->fail('Ambiguous rate cards accepted');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('đúng một bảng giá vốn', $exception->getMessage());
        }
        $this->assertFalse($batch->partnerCost()->exists());
        $this->assertNull($packages[0]->fresh()->service_locked_at);
        DB::table('partner_rate_cards')->where('id', $extra)->update(['status' => 'draft']);
        app(CnBatchResolver::class)->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => 3]]);
        $this->assertSame($card, $batch->partnerCost()->sole()->rate_card_id);
        $reader = $this->crossBorderStaff(['cn_batches.read', 'payments.read']);
        $path = "/api/cn-batches/{$batch->id}/partner-cost";
        $this->actingAs($reader, 'api')->getJson($path)->assertOk()->assertJsonPath('can_confirm', false);
        $this->postJson("$path/confirm", ['freight' => '110000', 'surcharge' => '0'])->assertForbidden();
        $this->actingAs($admin, 'api');
        config(['business.financial_writes_enabled' => false]);
        $this->getJson($path)->assertOk()->assertJsonPath('can_confirm', false);
        config(['business.financial_writes_enabled' => true]);
        $batch->fresh()->update(['handed_over_at' => null]);
        $this->getJson($path)->assertOk()->assertJsonPath('can_confirm', false);
        $this->postJson("$path/confirm", ['freight' => '110000', 'surcharge' => '0'])->assertConflict();
    }

    private function legacyRate(): void
    {
        // This fixture deliberately expects ID 1. Isolate it from newer QA seed
        // rates; DatabaseTransactions restores every existing row afterwards.
        DB::table('shipping_rates')->whereNull('cross_border_service_id')->whereNull('cross_border_route_id')
            ->where('id', '<>', 1)->update(['status' => 'inactive']);
        DB::table('shipping_rates')->updateOrInsert(['id' => 1], [
            'name' => 'QA common ID 1', 'valid_from' => '2020-01-01', 'valid_to' => '2099-01-01',
            'effective_from' => '2020-01-01', 'effective_to' => null, 'status' => 'active',
        ]);
    }

    private function partnerCard(array $catalog, string $service, array $prices, string $status): int
    {
        $card = DB::table('partner_rate_cards')->insertGetId([
            'partner_id' => $catalog['partner'], 'partner_service_offering_id' => $catalog['offerings'][$service],
            'code' => Str::random(12), 'name' => "QA cost $service", 'currency' => 'VND',
            'pricing_basis' => 'batch_chargeable_weight', 'effective_from' => now()->subDay()->toDateString(), 'status' => $status,
            'calculation_method' => 'progressive',
        ]);
        foreach ([[0, 5], [5, 20], [20, null]] as $i => [$min, $max]) {
            DB::table('partner_rate_tiers')->insert([
                'rate_card_id' => $card, 'min_weight' => $min, 'max_weight' => $max, 'unit_price' => $prices[$i], 'sort_order' => $i + 1,
            ]);
        }

        return $card;
    }

    private function retailRate(array $catalog, string $service, array $prices, string $status, ?string $group = null, ?int $warehouse = null, ?int $id = null): int
    {
        DB::table('shipping_rates')->where('name', "QA availability $service")->where('cross_border_route_id', $catalog['route'])->delete();
        $rate = DB::table('shipping_rates')->insertGetId([
            'cross_border_service_id' => $catalog['services'][$service], 'cross_border_route_id' => $catalog['route'],
            'name' => "QA retail $service", 'effective_from' => now()->subDay()->toDateString(),
            'valid_from' => now()->subDay()->toDateString(), 'valid_to' => '2099-01-01', 'status' => $status,
            'customer_type' => $group, 'warehouse_id' => $warehouse,
            'calculation_method' => 'progressive',
        ] + ($id === null ? [] : ['id' => $id]));
        foreach ([['0.001', 5, '0.01'], ['5.001', 20, '5.01'], ['20.001', null, '20.01']] as $i => [$min, $max, $legacyMin]) {
            DB::table('shipping_rate_details')->insert([
                'rate_id' => $rate, 'shipping_rate_id' => $rate, 'min_weight' => $min, 'max_weight' => $max,
                'weight_from' => $legacyMin, 'weight_to' => $max, 'price_per_kg' => $prices[$i], 'price' => $prices[$i], 'sort_order' => $i + 1,
            ]);
        }

        return $rate;
    }

    private function prepareRatedBatch(array $catalog, string $service, array $packages, int $length): CnBatch
    {
        $resolver = app(CnBatchResolver::class);
        $ids = array_map(fn ($package) => $package->id, $packages);
        $batch = $resolver->addPackages(null, ['input' => ['cn_package_ids' => $ids, 'cross_border_offering_id' => $catalog['offerings'][$service]]]);
        $review = $resolver->dispatchReview(null, ['id' => $batch->id]);
        for ($step = 1; $step <= 3; $step++) {
            $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => [
                'review_version' => $review['version'], 'expected_revision' => $step - 1, 'step' => $step, 'complete' => true,
                'reviewed_package_ids' => $ids, 'review_checks' => ['reviewedIssues', 'reviewedList', 'reviewedRoute'],
                'fields' => ['destination_warehouse_id' => $batch->destination_warehouse_id, 'shipping_type' => $service,
                    'packaging_type' => 'carton', 'transport_container_count' => 1, 'carrier_name' => 'QA Logistics',
                    'actual_batch_weight' => 5, 'package_material_weight' => 0.5, 'actual_length' => $length,
                    'actual_width' => $length === 60 ? 40 : 20, 'actual_height' => 25, 'departed_at' => now()->utc()->subMinute()->toDateTimeString(),
                    'expected_arrival_at' => now()->utc()->addDays(3)->toDateTimeString()],
            ]]);
        }

        return $batch;
    }

    private function receiveRatedPackage(CnBatch $batch, array $packages, int $height): VnPackage
    {
        // This purchase-price fixture models a historical batch before tax confirmation.
        $batch->forceFill(['tax_confirmation_required' => false])->save();
        // Newly dispatched batches must traverse customs before the existing financial receipt contract.
        if ($batch->fresh()->journey_required) {
            foreach (\App\Services\Warehouses\China\BatchJourney::STEPS as $step) {
                app(\App\Services\Warehouses\China\BatchJourney::class)->transition($batch->id, [
                    'request_key' => (string) Str::uuid(), 'expected_status' => $batch->fresh()->journey_status,
                    'next_status' => $step, 'source' => 'partner_notification', 'occurred_at' => now()->subSeconds(10)->toIso8601String(),
                ], \Illuminate\Support\Facades\Auth::user());
            }
        }
        $warehouse = app(VietnamWarehouseReceiptService::class);
        $receipt = $warehouse->startReceipt(['batch_code' => $batch->batch_code, 'vn_warehouse_id' => $batch->destination_warehouse_id]);
        foreach ($packages as $package) {
            $warehouse->scanPackage(['receipt_id' => $receipt->id, 'tracking_number' => $package->tracking_number,
                'actual_weight' => 2, 'actual_length' => 60, 'actual_width' => 50, 'actual_height' => $height]);
        }
        $this->assertSame(VnBatchReceipt::STATUS_CONFIRMED, $warehouse->confirmReceipt($receipt->id)->status);
        $this->assertSame(CnBatch::STATUS_ARRIVED_VN, $batch->fresh()->status);

        return $receipt->packages()->where('cn_package_id', $packages[0]->id)->sole();
    }

    private function crossBorderCatalog(int $destination): array
    {
        $cn = CnWarehouse::query()->create(['code' => 'TEST'.Str::upper(Str::random(7)), 'name' => 'Kho CN QA', 'status' => 'active'])->id;
        $route = DB::table('cross_border_routes')->insertGetId([
            'code' => Str::random(12), 'name' => 'Tuyến Trung–Việt QA', 'cn_warehouse_id' => $cn,
            'vn_warehouse_id' => $destination, 'status' => 'active',
        ]);
        $partner = DB::table('logistics_partners')->insertGetId(['code' => Str::random(12), 'name' => 'QA Logistics', 'status' => 'active']);
        $services = $offerings = [];
        foreach (['normal' => [5, 8], 'fast' => [2, 4]] as $code => [$min, $max]) {
            DB::table('cross_border_services')->updateOrInsert(['code' => $code], [
                'name' => "QA {$code}", 'eta_min_days' => $min, 'eta_max_days' => $max, 'is_active' => true,
            ]);
            $services[$code] = DB::table('cross_border_services')->where('code', $code)->value('id');
            $offerings[$code] = DB::table('partner_service_offerings')->insertGetId([
                'partner_id' => $partner, 'route_id' => $route, 'service_id' => $services[$code], 'is_active' => true,
            ]);
        }

        $catalog = compact('cn', 'route', 'partner', 'services', 'offerings');
        foreach (['normal' => [35000,32000,29000], 'fast' => [55000,50000,46000]] as $service => $prices) {
            $availability = $this->retailRate($catalog, $service, $prices, 'active');
            DB::table('shipping_rates')->where('id', $availability)->update(['name' => "QA availability $service"]);
        }
        return $catalog;
    }

    private function crossBorderStaff(array $permissions, bool $partner = false): User
    {
        $key = $partner ? 'china_warehouse_partner' : Str::random(12);
        DB::table('roles')->updateOrInsert(['key' => $key], ['name' => 'QA '.$key, 'permissions' => json_encode($permissions)]);

        return User::factory()->create(['role_id' => DB::table('roles')->where('key', $key)->value('id'), 'status' => 'active']);
    }

    private function crossBorderPackages(array $payload, array $catalog, string $service, User $admin): array
    {
        $result = [];
        foreach ([1, 2] as $index) {
            $customer = $this->account("batch-{$service}-{$index}");
            $order = app(CustomerPurchaseRequestService::class)->submit($customer->customer_id, $customer->id, [
                ...$payload, 'idempotency_key' => (string) Str::uuid(), 'cross_border_service_id' => $catalog['services'][$service],
                'cross_border_route_id' => $catalog['route'],
            ])['order'];
            app(CrossBorderShipping::class)->staffUpdate($order, $admin->id, ['action' => 'confirm', 'version' => 1]);
            $package = $this->receiveCrossBorderPackage($order, $catalog['cn'], $admin);
            $this->assertSame($catalog['services'][$service], $package->cross_border_service_id);
            $this->assertSame($service, $package->service_snapshot['code']);
            $result[] = $package;
        }

        return $result;
    }

    private function receiveCrossBorderPackage(Order $order, int $warehouse, User $admin): CnPackage
    {
        $tracking = OrderTracking::query()->create(['order_id' => $order->id, 'tracking_number' => 'CB'.Str::upper(Str::random(12))]);
        $package = app(CnPackageResolver::class)->create(null, ['input' => [
            'warehouse_id' => $warehouse, 'tracking_number' => $tracking->tracking_number, 'receiver_user_id' => $admin->id,
            'received_at' => now()->utc()->subMinute()->toDateTimeString(), 'weight' => 2,
            'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10,
        ]]);
        $package->packageItems()->create(['order_item_id' => $order->items()->first()->id, 'quantity' => 1]);

        return $package;
    }

    public function test_platform_filter_combines_full_dataset_filters_and_preserves_customer_ownership(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $owner = $this->authenticate('platform-filter');
        $ids = [];
        foreach ([['1688'], ['1688'], ['Taobao'], ['Tmall'], ['Tmall', '1688']] as $index => $platforms) {
            $payload = $this->payload();
            $template = $payload['items'][0];
            $payload['items'] = [];
            foreach ($platforms as $offset => $platform) {
                $number = 9000 + $index * 10 + $offset;
                $payload['items'][] = [...$template, 'local_item_id' => 'qa-'.Str::uuid(), 'platform' => $platform,
                    'title' => 'Needle QA product',
                    'product_url' => $platform === '1688' ? "https://detail.1688.com/offer/{$number}.html"
                        : 'https://detail.'.strtolower($platform).".com/item.htm?id={$number}"];
            }
            $ids[] = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated()->json('order.id');
        }
        Order::query()->whereKey($ids[0])->update(['status' => 'purchasing', 'created_at' => '2026-12-01 10:00:00']);
        $this->getJson('/customer-portal/orders?platform=1688&per_page=1&page=1')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('statistics.total', 5)->assertJsonPath('platform_counts.1688', 3)
            ->assertJsonPath('platform_counts.tmall', 2)->assertJsonPath('platform_counts.mixed', 1);
        $this->getJson('/customer-portal/orders?platform=1688&per_page=1&page=3')->assertOk()->assertJsonCount(1, 'orders');
        $this->getJson('/customer-portal/orders?platform=mixed')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.id', $ids[4])
            ->assertJsonPath('orders.0.items.0.platform', 'tmall')->assertJsonPath('orders.0.items.1.platform', '1688');
        $this->getJson('/customer-portal/orders?platform=1688&status=purchasing&search=Needle&created_from=2026-12-01&created_to=2026-12-01')->assertOk()
            ->assertJsonCount(1, 'orders')->assertJsonPath('orders.0.id', $ids[0])->assertJsonPath('pagination.total', 1);
        $this->getJson('/customer-portal/orders?platform=1688&search=offer%2F9000.html')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/customer-portal/orders?platform=invalid')->assertUnprocessable();
        auth('customer')->logout();
        $other = $this->authenticate('platform-other');
        $this->assertNotSame($owner->customer_id, $other->customer_id);
        $this->getJson('/customer-portal/orders?platform=1688')->assertOk()->assertJsonCount(0, 'orders')
            ->assertJsonPath('platform_counts.1688', 0)->assertJsonPath('platform_counts.mixed', 0);
        $this->getJson('/customer-portal/orders/'.$ids[4])->assertNotFound();
    }

    private function payload(): array
    {
        $warehouse = VnWarehouse::query()->create(['code' => 'QA-'.Str::upper(Str::random(8)), 'name' => 'Kho nhận QA', 'address' => 'Địa chỉ kiểm thử']);
        $warehouse->forceFill(['status' => 'active'])->save();

        return ['idempotency_key' => (string) Str::uuid(), 'note' => 'Kiểm hàng trước khi mua',
            'delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'prepaid',
            'vn_warehouse_id' => $warehouse->id, 'warehouse_confirmed' => true, 'items' => [[
                'local_item_id' => 'local-'.Str::uuid(), 'product_url' => 'https://item.taobao.com/item.htm?id=123',
                'platform' => 'Taobao', 'title' => 'Sản phẩm kiểm thử QA', 'main_image' => 'https://img.example.test/product.jpg',
                'sku_id' => 'sku-red-l', 'selected_attributes' => ['Màu' => 'Đỏ', 'Kích thước' => 'L'],
                'variant_label' => 'Đỏ / L', 'color' => 'Đỏ', 'size' => 'L', 'quantity' => 2,
                'reference_price_cny' => 12.5, 'product_note' => 'Kiểm tra đường may',
                'seller' => 'Shop QA', 'shop_name' => 'Shop QA', 'sku_required' => true,
            ]]];
    }

    private function authenticate(string $suffix = 'customer'): CustomerAccount
    {
        $account = $this->account($suffix);
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);

        return $account;
    }

    private function account(string $suffix): CustomerAccount
    {
        $customer = Customer::query()->create(['code' => 'KH'.Str::upper(Str::random(8)), 'name' => 'Khách '.$suffix,
            'phone' => '+849'.random_int(10000000, 99999999), 'email' => $suffix.'-'.Str::uuid().'@example.test', 'status' => 'active']);

        return CustomerAccount::query()->create(['customer_id' => $customer->id, 'email' => $customer->email,
            'phone_e164' => $customer->phone, 'password' => 'Matkhauantoan123', 'status' => 'active', 'email_verified_at' => now()]);
    }

    private function staff(string $suffix): User
    {
        return User::query()->create([
            'name' => 'Nhân viên test '.$suffix,
            'email' => $suffix.'-'.Str::uuid().'@example.test',
            'password' => 'Matkhauantoan123',
            'role_id' => DB::table('roles')->value('id'),
            'status' => 'active',
        ]);
    }
}
