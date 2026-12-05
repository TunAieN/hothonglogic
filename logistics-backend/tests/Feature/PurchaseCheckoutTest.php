<?php

namespace Tests\Feature;

use App\Models\CnPackage;
use App\Models\Order;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Orders\CustomerPurchaseRequestService;
use App\Services\Orders\OrderPricingService;
use App\Services\Orders\PurchaseCheckout;
use App\Services\Payments\CustomerNotificationService;
use App\Services\Shipping\GhnClient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class PurchaseCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'business.writes_enabled' => true]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        DB::unprepared(<<<'SQL'
            CREATE TABLE customers (id INTEGER PRIMARY KEY, status TEXT, vip_tier_id INTEGER);
            CREATE TABLE vip_tiers (id INTEGER PRIMARY KEY, code TEXT, name TEXT, is_active INTEGER);
            CREATE TABLE users (id INTEGER PRIMARY KEY);
            CREATE TABLE shipping_tasks (id INTEGER PRIMARY KEY);
            CREATE TABLE payment_vouchers (id INTEGER PRIMARY KEY, status TEXT, total_amount NUMERIC, paid_amount NUMERIC);
            CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, order_code TEXT UNIQUE, creation_source TEXT,
                submitted_by_customer_account_id INTEGER, submitted_at TEXT, note TEXT, status TEXT, total_amount NUMERIC,
                product_total_cny NUMERIC, product_total_vnd NUMERIC, currency TEXT, created_by INTEGER, account_manager_id INTEGER,
                created_at TEXT, updated_at TEXT);
            CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER, product_name TEXT, product_link TEXT, price_cny NUMERIC,
                quantity INTEGER, note TEXT, product_image TEXT, seller TEXT, shop_id TEXT, shop_name TEXT, size TEXT, color TEXT,
                subtotal_cny NUMERIC, subtotal_vnd NUMERIC, unit_price_vnd NUMERIC, created_at TEXT, updated_at TEXT);
            CREATE TABLE vn_warehouses (id INTEGER PRIMARY KEY, name TEXT, address TEXT, status TEXT);
            CREATE TABLE payment_voucher_packages (id INTEGER PRIMARY KEY, order_id INTEGER, payment_voucher_id INTEGER);
            CREATE TABLE customer_addresses (id INTEGER PRIMARY KEY, customer_id INTEGER, receiver_name TEXT, receiver_phone TEXT,
                country_code TEXT, country_name TEXT, province_code TEXT, province_name TEXT, district_code TEXT, district_name TEXT,
                ward_code TEXT, ward_name TEXT, address_line TEXT, full_address TEXT, delivery_note TEXT, deleted_at TEXT);
            CREATE TABLE delivery_requests (id INTEGER PRIMARY KEY, customer_id INTEGER, payment_voucher_id INTEGER,
                order_id INTEGER, delivery_method TEXT, delivery_note TEXT, status TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE delivery_addresses (id INTEGER PRIMARY KEY, delivery_request_id INTEGER UNIQUE,
                source_customer_address_id INTEGER, receiver_name TEXT, receiver_phone TEXT, country_code TEXT, country_name TEXT,
                province_code TEXT, province_name TEXT, district_code TEXT, district_name TEXT, ward_code TEXT, ward_name TEXT,
                address_line TEXT, full_address TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT,
                entity_id INTEGER, before_data TEXT, after_data TEXT, created_at TEXT);
            CREATE TABLE customer_notifications (id INTEGER PRIMARY KEY, customer_id INTEGER, order_id INTEGER, type TEXT,
                title TEXT, body TEXT, action_url TEXT, idempotency_key TEXT UNIQUE, metadata TEXT,
                channel TEXT, status TEXT, sent_at TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE ghn_staging_dispatches (id INTEGER PRIMARY KEY);
            INSERT INTO vip_tiers VALUES (1, 'bronze', 'Bronze', 1);
            INSERT INTO customers VALUES (1, 'active', 1), (2, 'active', 1);
            INSERT INTO vn_warehouses VALUES (5, 'Kho VN', 'Địa chỉ kho', 'active'), (6, 'Kho đóng', 'Địa chỉ cũ', 'inactive');
            INSERT INTO customer_addresses VALUES
                (10, 1, 'Khách A', '0900000001', 'VN', 'Việt Nam', '1', 'Tỉnh', '2', 'Quận', '3', 'Phường', 'Số 1', 'Số 1, Phường', NULL, NULL),
                (11, 2, 'Khách B', '0900000002', 'VN', 'Việt Nam', '1', 'Tỉnh', '2', 'Quận', '3', 'Phường', 'Số 2', 'Số 2, Phường', NULL, NULL);
            SQL);
        (require database_path('migrations/2026_11_29_000060_create_payment_collection_authorizations.php'))->up();
        (require database_path('migrations/2026_11_29_000062_add_checkout_selection_to_delivery_requests.php'))->up();
        (require database_path('migrations/2026_11_29_000063_add_vip_cod_policy.php'))->up();
        config(['payment_collection.cod_checkout' => null]);
        $this->mock(OrderPricingService::class, function ($mock) {
            $mock->shouldReceive('recalculateOrderItemAmounts')->andReturnUsing(fn ($item) => $item);
            $mock->shouldReceive('recalculateOrderTotals')->andReturnUsing(fn ($order) => $order);
        });
    }

    public function test_home_delivery_uses_owned_snapshot_and_replays_idempotently(): void
    {
        $input = $this->input(['delivery_method' => 'delivery', 'collection_method' => 'prepaid', 'customer_address_id' => 10]);
        $service = app(CustomerPurchaseRequestService::class);
        $first = $service->submit(1, 41, $input);
        DB::table('customer_addresses')->where('id', 10)->update(['full_address' => 'Địa chỉ mới']);
        $replay = $service->submit(1, 41, $input);
        $this->assertFalse($replay['created']);
        $this->assertSame($first['order']->id, $replay['order']->id);
        $this->assertSame('Số 1, Phường', $replay['order']->deliveryRequest->address->full_address);
        $this->assertSame(41, $replay['order']->deliveryRequest->checkout_selection['confirmed_by_account_id']);

        $this->assertHttp(409, fn () => $service->submit(1, 41, [...$input, 'collection_method' => 'cod']));
        $this->assertHttp(422, fn () => $service->submit(1, 41, $this->input(['delivery_method' => 'delivery', 'collection_method' => 'prepaid', 'customer_address_id' => 11])));
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_pickup_needs_active_warehouse_confirmation_but_no_home_address(): void
    {
        config(['payment_collection.pickup' => true]);
        $selection = ['delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'pickup', 'vn_warehouse_id' => 5];
        $service = app(CustomerPurchaseRequestService::class);
        $this->assertHttp(422, fn () => $service->submit(1, 41, $this->input($selection)));
        $this->assertHttp(422, fn () => $service->submit(1, 41, $this->input([...$selection, 'warehouse_confirmed' => true, 'vn_warehouse_id' => 6])));

        $order = $service->submit(1, 41, $this->input([...$selection, 'warehouse_confirmed' => true]))['order'];
        $this->assertNull($order->deliveryRequest->address);
        $this->assertSame('Địa chỉ kho', $order->deliveryRequest->checkout_warehouse['address']);
        $this->assertSame([5], app(PurchaseCheckout::class)->options(1)['warehouses']->modelKeys());
    }

    public function test_cod_requires_customer_policy_without_creating_a_payment(): void
    {
        $selection = ['delivery_method' => 'delivery', 'collection_method' => 'cod', 'customer_address_id' => 10];
        $service = app(CustomerPurchaseRequestService::class);
        $this->assertHttp(422, fn () => $service->submit(1, 41, $this->input($selection)));
        config([
            'payment_collection.cod' => true, 'payment_collection.cod_limit_vnd' => 100000,
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_create_order_enabled' => true,
        ]);
        $this->assertHttp(422, fn () => $service->submit(1, 41, $this->input($selection)));
        DB::table('customer_collection_policies')->insert(['customer_id' => 1, 'cod_allowed' => true]);
        $this->assertTrue(app(PurchaseCheckout::class)->options(1)['cod_available']);
        $order = $service->submit(1, 41, $this->input($selection))['order'];
        $this->assertSame('verify_at_voucher', $order->deliveryRequest->checkout_selection['eligibility']);
        $this->assertDatabaseCount('payment_vouchers', 0);
    }

    public function test_conditional_cod_checkout_does_not_require_an_active_carrier_or_allow_locked_customers(): void
    {
        config(['payment_collection.cod_checkout' => true, 'payment_collection.cod' => false,
            'payment_collection.cod_limit_vnd' => 0, 'payment_collection.vip_cod_carrier_limit_vnd' => 0,
            'services.ghn.mode' => 'test', 'services.ghn.staging_create_order_enabled' => false]);
        DB::table('customer_collection_policies')->insert(['customer_id' => 1, 'cod_allowed' => true]);
        $checkout = app(PurchaseCheckout::class);
        $this->assertTrue($checkout->options(1)['cod_available']);
        $this->assertFalse($checkout->options(1)['cod_carrier_ready']);
        $this->assertSame(5_000_000, $checkout->options(1)['vip_cod']['max_cod_vnd']);
        $this->assertFalse($checkout->options(2)['cod_available']);
        $selection = ['delivery_method' => 'delivery', 'collection_method' => 'cod', 'customer_address_id' => 10];
        $service = app(CustomerPurchaseRequestService::class);
        $input = $this->input($selection);
        $order = $service->submit(1, 41, $input)['order'];
        $replay = $service->submit(1, 41, $input);
        $this->assertFalse($replay['created']);
        $this->assertSame($order->id, $replay['order']->id);
        $this->assertSame(Order::SOURCE_CUSTOMER_PORTAL, $order->creation_source);
        $this->assertSame('pending', $order->status);
        $this->assertSame('Số 1, Phường', $order->deliveryRequest->address->full_address);
        $this->assertSame('cod', $order->deliveryRequest->checkout_method);
        $this->assertSame('verify_at_voucher', $order->deliveryRequest->checkout_selection['eligibility']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payment_vouchers', 0);
        $this->assertDatabaseCount('payment_collection_authorizations', 0);
        Http::assertNothingSent();
        DB::table('customers')->where('id', 1)->update(['status' => 'inactive']);
        $this->assertFalse($checkout->options(1)['cod_available']);
        $this->assertStringContainsString('bị khóa', $checkout->options(1)['cod_unavailable_reason']);
        $this->assertHttp(422, fn () => app(CustomerPurchaseRequestService::class)->submit(1, 41, $this->input($selection)));
    }

    public function test_edits_are_versioned_and_blocked_after_voucher_issuance(): void
    {
        $order = app(CustomerPurchaseRequestService::class)->submit(1, 41, $this->input([
            'delivery_method' => 'delivery', 'collection_method' => 'prepaid', 'customer_address_id' => 10,
        ]))['order'];
        $checkout = app(PurchaseCheckout::class);
        $pickup = ['delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'prepaid',
            'vn_warehouse_id' => 5, 'warehouse_confirmed' => true, 'version' => 1];
        $checkout->update($order, 41, $pickup);
        $this->assertDatabaseCount('delivery_requests', 1);
        $this->assertDatabaseCount('delivery_addresses', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'purchase_checkout_updated']);
        $this->assertSame(2, $order->fresh()->deliveryRequest->checkout_version);
        $this->assertHttp(409, fn () => $checkout->update($order, 41, $pickup));
        DB::table('payment_vouchers')->insert(['id' => 55, 'status' => 'waiting_payment']);
        DB::table('payment_voucher_packages')->insert(['order_id' => $order->id, 'payment_voucher_id' => 55]);
        $this->assertHttp(409, fn () => $checkout->update($order, 41, [...$pickup, 'version' => 2]));
        DB::table('payment_vouchers')->where('id', 55)->update(['status' => 'cancelled']);
        $checkout->update($order, 41, [...$pickup, 'version' => 2]);
        $this->assertSame(3, $order->fresh()->deliveryRequest->checkout_version);
    }

    public function test_voucher_packages_require_compatible_selections_and_actual_pickup_warehouse(): void
    {
        $service = app(CustomerPurchaseRequestService::class);
        $pickup = $service->submit(1, 41, $this->input(['delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'prepaid', 'vn_warehouse_id' => 5, 'warehouse_confirmed' => true]))['order'];
        $home = $service->submit(1, 41, $this->input(['delivery_method' => 'delivery', 'collection_method' => 'prepaid', 'customer_address_id' => 10]))['order'];
        $this->assertSame(5, PurchaseCheckout::forPackages(new Collection([$this->package($pickup, 5)]))['warehouse']['id']);
        $this->assertHttp(422, fn () => PurchaseCheckout::forPackages(new Collection([$this->package($pickup, 6)])));
        $this->assertHttp(422, fn () => PurchaseCheckout::forPackages(new Collection([$this->package($pickup, 5), $this->package($home, 5)])));
        DB::table('vn_warehouses')->where('id', 5)->update(['address' => 'Địa chỉ mới']);
        $this->assertHttp(422, fn () => PurchaseCheckout::forPackages(new Collection([$this->package($pickup, 5)])));
    }

    public function test_pickup_reconfirmation_notice_is_deduplicated(): void
    {
        $order = app(CustomerPurchaseRequestService::class)->submit(1, 41, $this->input([
            'delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'prepaid', 'vn_warehouse_id' => 5, 'warehouse_confirmed' => true,
        ]))['order'];
        $notices = app(CustomerNotificationService::class);
        $warehouse = ['id' => 7, 'name' => 'Kho thay đổi', 'address' => 'Địa chỉ mới'];
        $first = $notices->pickupWarehouseConfirmation($order, $warehouse, 1);
        $next = $notices->pickupWarehouseConfirmation($order, $warehouse, 1);
        $this->assertSame($first->id, $next->id);
        $this->assertStringContainsString('Địa chỉ mới', $first->body);
        $this->assertSame(1, $first->customer_id);
        $this->assertDatabaseCount('customer_notifications', 1);
    }

    private function package(Order $order, int $warehouseId): VnPackage
    {
        $order->load('deliveryRequest.address');

        return (new VnPackage)->setRelation('receipt', new VnBatchReceipt(['vn_warehouse_id' => $warehouseId]))
            ->setRelation('cnPackage', (new CnPackage)->setRelation('order', $order));
    }

    private function input(array $selection): array
    {
        return $selection + ['idempotency_key' => (string) Str::uuid(), 'items' => [[
            'local_item_id' => 'fixture', 'product_url' => 'https://item.taobao.com/item.htm?id=1',
            'platform' => 'Taobao', 'title' => 'Sản phẩm', 'quantity' => 1,
        ]]];
    }

    private function assertHttp(int $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected an HTTP exception.');
        } catch (HttpException $exception) {
            $this->assertSame($code, $exception->getStatusCode());
        }
    }
}
