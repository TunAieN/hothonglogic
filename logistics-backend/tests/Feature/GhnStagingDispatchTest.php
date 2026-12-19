<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\ShippingTaskResolver;
use App\Models\GhnStagingDispatch;
use App\Models\Role;
use App\Models\ShippingTask;
use App\Models\User;
use App\Models\VnPackage;
use App\Services\Shipping\DispatchEligibilityService;
use App\Services\Shipping\GhnClient;
use App\Services\Shipping\GhnStagingDispatchService;
use App\Services\Shipping\GhnTaskStagingLabel;
use App\Services\Shipping\ShippingDispatchDraft;
use App\Services\Shipping\ShippingTaskGhnPreviewService;
use App\Services\Shipping\ShippingTaskService;
use GraphQL\Error\UserError;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class GhnStagingDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(str_repeat('g', 32)),
            'business.writes_enabled' => true,
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.token' => 'fixture-secret', 'services.ghn.shop_id' => 242498,
            'services.ghn.from_district_id' => 10, 'services.ghn.from_ward_code' => 'W10',
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_create_order_enabled' => true,
            'services.ghn.staging_task_label_enabled' => false,
            'services.ghn.demo_simulation_enabled' => true,
            'payment_collection.deposit_cod' => true, 'payment_collection.cod_limit_vnd' => 70000,
            'payment_collection.vip_cod_staging_limit_vnd' => GhnClient::MAX_COD_VND,
        ]);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        DB::unprepared(<<<'SQL'
            CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, address TEXT, deleted_at TEXT, status TEXT);
            CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT, deleted_at TEXT);
            CREATE TABLE roles (id INTEGER PRIMARY KEY, permissions TEXT);
            CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, order_code TEXT, product_total_vnd NUMERIC, deleted_at TEXT);
            CREATE TABLE cn_packages (id INTEGER PRIMARY KEY, order_id INTEGER, deleted_at TEXT);
            CREATE TABLE shipping_tasks (id INTEGER PRIMARY KEY, task_code TEXT, status TEXT, vn_warehouse_id INTEGER, delivery_staff_id INTEGER, carrier_code TEXT, carrier_name TEXT, scheduled_delivery_date TEXT, service_type TEXT, delivery_method TEXT, estimated_shipping_fee NUMERIC, cod_amount NUMERIC, note TEXT, transport_note TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT);
            CREATE TABLE shipping_task_orders (id INTEGER PRIMARY KEY, shipping_task_id INTEGER, order_id INTEGER, package_count INTEGER, total_weight NUMERIC, total_value NUMERIC, created_at TEXT, updated_at TEXT);
            CREATE TABLE exports (id INTEGER PRIMARY KEY, export_code TEXT, shipping_task_id INTEGER, invoice_id INTEGER, customer_id INTEGER, delivery_address TEXT, delivery_staff_id INTEGER, created_by INTEGER, scheduled_delivery_date TEXT, status TEXT, note TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE export_items (id INTEGER PRIMARY KEY AUTOINCREMENT, export_id INTEGER, vn_package_id INTEGER UNIQUE, created_at TEXT, updated_at TEXT);
            CREATE TABLE payment_vouchers (id INTEGER PRIMARY KEY, customer_id INTEGER, vn_warehouse_id INTEGER, status TEXT, paid_amount NUMERIC, total_amount NUMERIC);
            CREATE TABLE payment_voucher_packages (id INTEGER PRIMARY KEY, vn_package_id INTEGER, total_amount NUMERIC);
            CREATE TABLE payment_voucher_items (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, item_type TEXT, amount NUMERIC);
            CREATE TABLE invoices (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, deleted_at TEXT);
            CREATE TABLE vn_warehouses (id INTEGER PRIMARY KEY, address TEXT);
            CREATE TABLE vn_batch_receipts (id INTEGER PRIMARY KEY, vn_warehouse_id INTEGER);
            CREATE TABLE vn_packages (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, received_at TEXT, inspection_status TEXT, error_resolution_status TEXT, delivery_status TEXT, payment_status TEXT, actual_weight NUMERIC, actual_length NUMERIC, actual_width NUMERIC, actual_height NUMERIC, created_at TEXT, updated_at TEXT);
            ALTER TABLE vn_packages ADD COLUMN cn_package_id INTEGER;
            CREATE TABLE delivery_requests (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, shipping_task_id INTEGER, delivery_method TEXT, preferred_carrier TEXT, status TEXT, deleted_at TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE delivery_addresses (id INTEGER PRIMARY KEY, delivery_request_id INTEGER, receiver_name TEXT, receiver_phone TEXT, address_line TEXT, ward_name TEXT, district_name TEXT, province_name TEXT, district_code TEXT, ward_code TEXT, full_address TEXT);
            CREATE TABLE shipments (id INTEGER PRIMARY KEY, delivery_request_id INTEGER, carrier_code TEXT, service_code TEXT, carrier_order_id TEXT, tracking_number TEXT, shipping_fee NUMERIC, cod_amount NUMERIC, weight NUMERIC, length NUMERIC, width NUMERIC, height NUMERIC, status TEXT, raw_response TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE shipment_tracking_events (id INTEGER PRIMARY KEY, shipment_id INTEGER, carrier_status TEXT, internal_status TEXT, description TEXT, occurred_at TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE customer_payment_intents (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, provider TEXT, status TEXT, expires_at TEXT);
            CREATE TABLE payment_transactions (id INTEGER PRIMARY KEY);
            CREATE TABLE customer_balance_ledgers (id INTEGER PRIMARY KEY);
            CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, before_data TEXT, after_data TEXT, ip TEXT, user_agent TEXT, created_at TEXT);
            INSERT INTO customers VALUES (1, 'Fixture', 'Số 1', NULL, 'active');
            INSERT INTO users VALUES (1, 'active', NULL);
            ALTER TABLE users ADD COLUMN role_id INTEGER;
            INSERT INTO roles VALUES (1, '["all"]');
            UPDATE users SET role_id=1;
            INSERT INTO orders VALUES (1, 1, 'REQ-001', 90000, NULL);
            INSERT INTO cn_packages VALUES (1, 1, NULL);
            INSERT INTO vn_warehouses VALUES (1, 'Kho thử nghiệm');
            INSERT INTO vn_batch_receipts VALUES (1, 1);
            INSERT INTO payment_vouchers VALUES (1, 1, 1, 'partial_paid', 10000, 70000);
            INSERT INTO vn_packages VALUES (1, 1, '2026-01-01 00:00:00', 'inspected', NULL, 'waiting_payment', 'unpaid', 1, 10, 10, 10, NULL, NULL, 1);
            ALTER TABLE vn_packages ADD COLUMN vn_batch_receipt_id INTEGER;
            UPDATE vn_packages SET vn_batch_receipt_id=1;
            ALTER TABLE payment_vouchers ADD COLUMN voucher_code TEXT;
            UPDATE payment_vouchers SET voucher_code='PT-FIXTURE';
            INSERT INTO delivery_requests VALUES (1, 1, NULL, 'delivery', 'GHN', 'awaiting_payment', NULL, NULL, NULL);
            INSERT INTO delivery_addresses VALUES (1, 1, 'Receiver Fixture', '0900000000', 'Số 1', 'Phường A', 'Quận B', 'Tỉnh C', '12', 'W12', 'Số 1');
            ALTER TABLE delivery_addresses ADD COLUMN province_code TEXT;
            UPDATE delivery_addresses SET province_code='235';
            CREATE TABLE customer_accounts (id INTEGER PRIMARY KEY, customer_id INTEGER, status TEXT);
            INSERT INTO customer_accounts VALUES (1, 1, 'active');
            ALTER TABLE orders ADD COLUMN submitted_by_customer_account_id INTEGER;
            ALTER TABLE orders ADD COLUMN creation_source TEXT;
            UPDATE orders SET submitted_by_customer_account_id=1, creation_source='customer_portal';
            ALTER TABLE delivery_requests ADD COLUMN customer_id INTEGER;
            ALTER TABLE delivery_requests ADD COLUMN order_id INTEGER;
            UPDATE delivery_requests SET customer_id=1, order_id=1;
            SQL);
        (require database_path('migrations/2026_11_29_000060_create_payment_collection_authorizations.php'))->up();
        (require database_path('migrations/2026_11_29_000061_add_ghn_staging_dispatch.php'))->up();
        DB::table('customer_collection_policies')->insert(['customer_id' => 1, 'cod_allowed' => true]);
        DB::table('payment_collection_authorizations')->insert([
            'payment_voucher_id' => 1, 'customer_id' => 1, 'method' => 'deposit_cod', 'status' => 'requested',
            'requested_vnd' => 60000, 'approved_vnd' => 60000, 'approval_expires_at' => now()->addDay(),
        ]);
    }

    public function test_queue_is_limited_to_approved_cod_with_unchanged_remaining_amount(): void
    {
        $this->assertSame([], $this->eligiblePackages());
        DB::table('payment_collection_authorizations')->update(['status' => 'approved']);
        $this->assertSame([1], $this->eligiblePackages());
        DB::table('payment_vouchers')->update(['paid_amount' => 20000]);
        $this->assertSame([], $this->eligiblePackages());
        DB::table('payment_vouchers')->update(['paid_amount' => 10000]);
        DB::table('payment_collection_authorizations')->update(['status' => 'revoked']);
        $this->assertSame([], $this->eligiblePackages());
    }

    public function test_quote_and_create_task_keep_cod_server_derived_and_prevent_duplicate_export(): void
    {
        $actor = (new User(['status' => 'active']))->forceFill(['id' => 1]);
        $actor->setRelation('role', new Role(['permissions' => ['all']]));
        Auth::setUser($actor);
        DB::table('payment_collection_authorizations')->update(['status' => 'approved']);
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/leadtime')
            ? Http::response(['code' => 200, 'data' => ['leadtime' => 0]])
            : $this->ghnResponse($request));
        $shipping = app(ShippingTaskService::class);
        $quote = $shipping->ghnPreview(['order_ids' => [1]]);
        $this->assertSame(60000.0, $quote['cod_amount']);
        $this->assertSame(12000.0, $quote['current_fee']);
        $this->assertSame(1.0, $quote['total_weight']);
        $this->assertNull($quote['estimated_delivery_at']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/fee')
            && $request['weight'] === 1000 && $request['cod_value'] === 60000 && $request['service_type_id'] === 2);
        $input = [
            'order_ids' => [1], 'delivery_staff_id' => 1, 'carrier_code' => 'ghn', 'vn_warehouse_id' => 1,
            'delivery_method' => 'door_delivery', 'scheduled_delivery_date' => now()->addDay()->format('Y-m-d'),
            'cod_amount' => 0, 'staging_cargo_description' => 'Nội dung hàng đã kiểm',
            'estimated_shipping_fee' => 12000,
            'ghn_confirmation_key' => '9cd0bb49-09b2-442f-b5bc-e743cad34277',
        ];
        $actor->setRelation('role', new Role(['permissions' => ['shipping_tasks.create']]));
        try {
            app(ShippingTaskResolver::class)->issueDispatchDraft(null, ['input' => $input]);
            $this->fail('Expected GHN Staging permission to be enforced.');
        } catch (UserError $error) {
            $this->assertStringContainsString('quyền', $error->getMessage());
            $this->assertDatabaseCount('shipping_tasks', 0);
        }
        $actor->setRelation('role', new Role(['permissions' => ['all']]));
        config(['services.ghn.staging_recipient_account_ids' => []]);
        $this->reject(fn () => $shipping->create($input), 422);
        config(['services.ghn.staging_recipient_account_ids' => [1]]);
        $this->reject(fn () => $shipping->create($input), 422);
        $this->assertDatabaseCount('shipping_tasks', 0);
        $input['company_pays_ghn_difference'] = true;
        $task = $shipping->create($input);
        $this->assertSame(60000.0, $task->cod_amount);
        $this->assertSame(1, DB::table('export_items')->count());
        $this->assertSame($task->id, $shipping->create($input)->id);
        $this->assertSame($task->id, $shipping->creationTask($input['ghn_confirmation_key'])->id);
        $this->reject(fn () => $shipping->create(array_replace($input, ['ghn_confirmation_key' => 'db988530-cc0b-4949-9137-af05eb3b86b1'])), 422);
        $this->assertSame(1, DB::table('shipping_tasks')->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/create'));
    }

    public static function wizardScenarios(): array
    {
        return ['confirm' => ['confirm'], 'timeout recovery' => ['timeout'], 'carrier cancellation' => ['cancel'],
            'redispatch after two cancellations' => ['redispatch'], 'verified prepaid tracking' => ['prepaid_sync']];
    }

    #[DataProvider('wizardScenarios')]
    public function test_wizard_keeps_issued_label_separate_until_idempotent_confirmation(string $scenario): void
    {
        $actor = (new User(['status' => 'active']))->forceFill(['id' => 1]);
        $actor->setRelation('role', new Role(['permissions' => ['all']]));
        Auth::setUser($actor);
        DB::table('payment_collection_authorizations')->update(['status' => 'approved']);
        $prepaid = in_array($scenario, ['redispatch', 'prepaid_sync'], true);
        if ($prepaid) {
            DB::table('payment_collection_authorizations')->update(['status' => 'cancelled']);
            DB::table('payment_vouchers')->update(['status' => 'paid', 'paid_amount' => 70000]);
            DB::table('vn_packages')->update(['payment_status' => 'paid', 'delivery_status' => 'ready_for_delivery']);
            DB::table('delivery_requests')->update(['status' => 'ready_to_ship']);
        }
        config(['services.ghn.staging_task_label_enabled' => true, 'services.ghn.staging_recipient_account_ids' => [1],
            'services.ghn.staging_warehouse_pickups' => [1 => ['shop_id' => 242498, 'province_id' => 235,
                'district_id' => 10, 'ward_code' => 'W10', 'phone' => '0900000000']]]);
        $originalStorage = storage_path();
        $directory = sys_get_temp_dir().'/ghn-draft-'.bin2hex(random_bytes(8));
        app()->useStoragePath($directory);
        try {
            $reference = null;
            $detailAvailable = false;
            $canCancel = false;
            $count = 0;
            $carrierStatus = 'ready_to_pick';
            $commonOnRedispatch = false;
            $ambiguousLookup = false;
            $attemptReferences = [];
            Http::fake(function (Request $request) use (&$reference, &$detailAvailable, &$canCancel, &$count, &$carrierStatus,
                &$commonOnRedispatch, &$ambiguousLookup, &$attemptReferences, $scenario, $prepaid) {
                $endpoint = basename(parse_url($request->url(), PHP_URL_PATH));
                if ($endpoint === 'create') {
                    $reference = $request['client_order_code'];
                    $attemptReferences[] = $reference;
                    if ($commonOnRedispatch) {
                        $commonOnRedispatch = false;
                        return Http::response(['code' => 400, 'code_message' => 'SERVER_ERR_COMMON'], 400);
                    }
                    $count++;
                    $carrierStatus = 'ready_to_pick';
                    if ($scenario === 'timeout') {
                        return Http::response(['code' => 504], 504);
                    }
                }
                $code = 'FAKE-GHN-'.$count;
                if ($endpoint === 'detail-by-client-code' && ! $detailAvailable) {
                    if ($scenario === 'redispatch') {
                        return Http::response(['code' => 400, 'code_message' => 'SERVER_ERR_COMMON',
                            'message' => $ambiguousLookup ? 'GHN đang gặp lỗi' : 'Lỗi gọi API: fixture - Đơn hàng không tồn tại'], 400);
                    }
                    return Http::response(['code' => 400, 'code_message' => 'ORDER_NOT_FOUND'], 400);
                }
                if ($endpoint === 'cancel' && $scenario === 'redispatch') {
                    $carrierStatus = 'cancel';
                    $canCancel = true;
                }

                return match ($endpoint) {
                    'province' => Http::response(['code' => 200, 'data' => [['ProvinceID' => 235, 'ProvinceName' => 'Fixture']]]),
                    'district' => Http::response(['code' => 200, 'data' => [
                        ['DistrictID' => 10, 'ProvinceID' => 235, 'DistrictName' => 'Pickup district'],
                        ['DistrictID' => 12, 'ProvinceID' => 235, 'DistrictName' => 'Recipient district'],
                    ]]),
                    'ward' => Http::response(['code' => 200, 'data' => [
                        ['DistrictID' => 10, 'WardCode' => 'W10', 'WardName' => 'Pickup ward'],
                        ['DistrictID' => 12, 'WardCode' => 'W12', 'WardName' => 'Recipient ward'],
                    ]]),
                    'create', 'soc' => $this->ghnResponse($request, overrides: ['order_code' => $code]),
                    'detail', 'detail-by-client-code' => Http::response(['code' => 200, 'data' => ['order_code' => $code,
                        'client_order_code' => $carrierStatus === 'cancel' ? '' : $reference,
                        'shop_id' => 242498, 'cod_amount' => $prepaid ? 0 : 60000,
                        'payment_type_id' => 1, 'status' => $carrierStatus]]),
                    'cancel' => Http::response(['code' => 200, 'data' => [['order_code' => $code, 'result' => $canCancel]]]),
                    default => $this->ghnResponse($request),
                };
            });
            $ship = app(ShippingTaskService::class);
            $drafts = app(ShippingDispatchDraft::class);
            $ship->ghnPreview(['order_ids' => [1], 'check_only' => true]);
            Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/fee') || str_ends_with($r->url(), '/create'));
            $ship->ghnPreview(['order_ids' => [1]]);
            Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/create'));
            $input = ['order_ids' => [1], 'delivery_staff_id' => 1, 'carrier_code' => 'ghn', 'vn_warehouse_id' => 1,
                'delivery_method' => 'door_delivery', 'scheduled_delivery_date' => now()->addDay()->toDateString(),
                'ghn_service_id' => 1, 'estimated_shipping_fee' => 12000, 'company_pays_ghn_difference' => true,
                'staging_cargo_description' => 'Fixture parcel'];
            $draft = $drafts->issue($input, 1);
            if ($scenario === 'timeout') {
                $this->assertSame('unknown', $draft['state']);
                $this->assertSame('unknown', $drafts->issue($input, 1)['state']);
                $detailAvailable = true;
                $draft = $drafts->issue($input, 1);
            }
            $this->assertSame('FAKE-GHN-1', $draft['order_code']);
            $this->assertDatabaseCount('shipping_tasks', 0);
            $this->assertDatabaseCount('export_items', 0);
            $this->assertSame($draft['id'], $drafts->find([1], 1)['id']);
            $this->assertSame($draft['order_code'], $drafts->issue($input, 1)['order_code']);
            $this->reject(fn () => $drafts->issue($input, 2), 403);
            if ($scenario === 'cancel') {
                $this->reject(fn () => $drafts->cancel($draft['id'], 1, $ship), 409);
                $this->assertSame('cancellation_pending', $drafts->find([1], 1)['state']);
                $this->reject(fn () => $drafts->finish($draft['id'], 1, $ship), 409);
                $canCancel = true;
                $this->assertSame('cancelled', $drafts->cancel($draft['id'], 1, $ship)['state']);
                $this->assertNull($drafts->find([1], 1));
                $this->assertDatabaseCount('shipping_tasks', 0);

                return;
            }
            DB::table('vn_packages')->update(['actual_length' => 11]);
            $this->reject(fn () => $drafts->finish($draft['id'], 1, $ship), 409);
            DB::table('vn_packages')->update(['actual_length' => 10]);
            ['task' => $task, 'recovered' => $recovered] = $drafts->finish($draft['id'], 1, $ship);
            $this->assertFalse($recovered);
            $retry = $drafts->finish($draft['id'], 1, $ship);
            $this->assertTrue($retry['recovered']);
            $this->assertSame($task->id, $retry['task']->id);
            $this->assertSame($draft['order_code'], app(GhnTaskStagingLabel::class)->view($task)['order_code']);
            $this->assertDatabaseCount('shipping_tasks', 1);
            $this->assertDatabaseCount('payment_transactions', 0);
            $this->assertSame(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/create'))->count());
            $this->reject(fn () => $drafts->cancel($draft['id'], 1, $ship), 409);
            Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/cancel'));
            if ($scenario === 'prepaid_sync') {
                $labels = app(GhnTaskStagingLabel::class);
                $carrierStatus = 'cancel';
                $this->reject(fn () => $ship->updateStatus($task->id, 'in_transit', warehouseConfirmed: true), 409);
                $carrierStatus = 'ready_to_pick';
                $this->assertSame('handed_over', $ship->updateStatus($task->id, 'in_transit', warehouseConfirmed: true)['dispatch_phase']);
                $this->reject(fn () => $ship->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake'), 422);
                $this->reject(fn () => $ship->updateStatus($task->id, 'completed'), 409);
                $this->reject(fn () => $ship->updatePackages($task->id, 'failure', [1], 'Thử sửa tay'), 409);
                foreach (['delivering' => 'in_transit', 'delivery_fail' => 'delivery_failed', 'transporting' => 'in_transit',
                    'returning' => 'returning', 'returned' => 'returned'] as $remote => $internal) {
                    $carrierStatus = $remote;
                    $labels->manage($task, 'sync', false, 1);
                    $this->assertSame($internal, $task->fresh()->status);
                    $this->assertDatabaseCount('export_items', 1);
                }
                $ship->updatePackages($task->id, 'receive_return', [1], 'Kho đã nhận và kiểm tra kiện', true);
                $this->assertDatabaseCount('export_items', 0);
                $this->assertDatabaseHas('collection_released_exports', ['export_id' => $task->exportSlip->id, 'vn_package_id' => 1]);
                $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'paid_amount' => 70000, 'status' => 'paid']);
                $this->assertDatabaseCount('payment_transactions', 0);
            }
            if ($scenario === 'redispatch') {
                $draftFile = $directory.'/app/private/ghn-dispatch-drafts/'.$draft['id'].'.json';
                $interrupted = json_decode(file_get_contents($draftFile), true, flags: JSON_THROW_ON_ERROR);
                unset($interrupted['task_id']);
                $interrupted['state'] = 'issued';
                file_put_contents($draftFile, json_encode($interrupted, JSON_THROW_ON_ERROR));
                $previous = $task;
                for ($attempt = 2; $attempt <= 3; $attempt++) {
                    $this->assertNull($drafts->find([1], 1));
                    $this->reject(fn () => $drafts->issue($input, 1), 422);
                    $slipId = $previous->exportSlip->id;
                    if ($attempt === 3) {
                        $ship->updateStatus($previous->id, 'preparing');
                    }
                    $ship->updateStatus($previous->id, 'cancelled', null, true, 'created_by_mistake');
                    $this->assertDatabaseHas('exports', ['id' => $slipId, 'status' => 'cancelled']);
                    $this->assertDatabaseHas('collection_released_exports', ['export_id' => $slipId, 'vn_package_id' => 1]);
                    $this->reject(fn () => $drafts->finish($draft['id'], 1, $ship), 409);
                    $this->assertNull($drafts->find([1], 1));
                    if ($attempt === 2) {
                        $commonOnRedispatch = true;
                        $unknown = $drafts->issue($input, 1);
                        $this->assertSame('unknown', $unknown['state']);
                        $this->assertStringContainsString('SERVER_ERR_COMMON', $unknown['error']);
                        // Main already stored this response as failed before the fix.
                        $file = $directory.'/app/private/ghn-dispatch-drafts/'.$unknown['id'].'.json';
                        $legacy = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                        $legacy['state'] = 'failed';
                        file_put_contents($file, json_encode($legacy, JSON_THROW_ON_ERROR));
                        $this->assertSame('unknown', $drafts->find([1], 1)['state']);
                        $this->reject(fn () => $drafts->cancel($unknown['id'], 1, $ship), 409);
                        $ambiguousLookup = true;
                        $this->reject(fn () => $drafts->issue($input, 1), 422);
                        $ambiguousLookup = false;
                        $this->assertSame('retry_ready', $drafts->issue($input, 1)['state']);
                        $this->assertSame('retry_ready', $drafts->issue($input, 1)['state']);
                        $this->assertCount(2, $attemptReferences);
                        $next = $drafts->issue($input, 1, retry: true);
                        $this->assertSame($unknown['id'], $next['id']);
                        $this->assertSame($attemptReferences[1], $attemptReferences[2]);
                    } else {
                        $next = $drafts->issue($input, 1);
                    }
                    $this->assertNotSame($draft['id'], $next['id']);
                    $this->assertNotSame($draft['client_order_code'], $next['client_order_code']);
                    $this->assertSame('FAKE-GHN-'.$attempt, $next['order_code']);
                    $this->assertSame($next['id'], $drafts->issue($input, 1)['id']);
                    $previousId = $previous->id;
                    $previous = $drafts->finish($next['id'], 1, $ship)['task'];
                    $this->assertNotSame($previousId, $previous->id);
                    $this->assertNotSame($slipId, $previous->exportSlip->id);
                    $this->assertSame($previous->id, $drafts->finish($next['id'], 1, $ship)['task']->id);
                    $draft = $next;
                }
                $this->assertDatabaseCount('shipping_tasks', 3);
                $this->assertDatabaseCount('exports', 3);
                $this->assertDatabaseCount('export_items', 1);
                $this->assertDatabaseCount('collection_released_exports', 2);
                $this->assertDatabaseCount('payment_transactions', 0);
                $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'paid_amount' => 70000, 'status' => 'paid']);
                $this->assertSame(3, $count);
            }
        } finally {
            app()->useStoragePath($originalStorage);
            app(Filesystem::class)->deleteDirectory($directory);
        }
    }

    public function test_payment_context_survives_missing_pickup_and_does_not_call_carrier(): void
    {
        Http::fake(fn () => throw new \RuntimeException('Context must use internal data only.'));
        DB::table('vn_batch_receipts')->update(['vn_warehouse_id' => null]);
        $preview = app(ShippingTaskGhnPreviewService::class);
        $pending = $preview->context([1]);
        $this->assertNull($pending['warehouse']);
        $this->assertStringContainsString('phiếu nhập VN #1', $pending['warehouse_error']);
        $this->assertSame('cod_pending', $pending['payments'][0]['status']);
        $this->assertSame(60000.0, $pending['payments'][0]['remaining_vnd']);
        $this->assertNull($pending['payments'][0]['approved_cod_vnd']);
        DB::table('payment_collection_authorizations')->update(['status' => 'approved']);
        $approved = $preview->context([1]);
        $this->assertSame('cod_approved', $approved['payments'][0]['status']);
        $this->assertSame(60000, $approved['payments'][0]['approved_cod_vnd']);
        $this->reject(fn () => $preview->preview(['order_ids' => [1]]), 422);
        DB::table('payment_collection_authorizations')->delete();
        DB::table('payment_vouchers')->update(['status' => 'paid', 'paid_amount' => 70000]);
        $paid = $preview->context([1])['payments'][0];
        $this->assertSame('prepaid_complete', $paid['status']);
        $this->assertSame(0.0, $paid['remaining_vnd']);
        Http::assertNothingSent();
    }

    public function test_host_redirect_invalid_token_missing_token_and_wrong_shop_are_rejected(): void
    {
        $response = Http::response(['code' => 401, 'message' => 'fixture-secret'], 401);
        Http::fake(function () use (&$response) {
            return $response;
        });
        $client = app(GhnClient::class);
        config(['services.ghn.test_base_url' => 'https://online-gateway.ghn.vn/shiip/public-api']);
        $this->reject(fn () => $client->verifyStagingShop(), 503);
        $this->reject(fn () => $client->createOrder([]), 503);
        Http::assertNothingSent();
        config(['services.ghn.test_base_url' => GhnClient::STAGING_URL, 'services.ghn.token' => '']);
        $this->reject(fn () => $client->verifyStagingShop(), 503);
        Http::assertNothingSent();
        config(['services.ghn.token' => 'fixture-secret', 'services.ghn.shop_id' => 0]);
        $this->reject(fn () => $client->verifyStagingShop(), 503);
        Http::assertNothingSent();
        config(['services.ghn.shop_id' => 242498, 'services.ghn.mode' => 'production']);
        $this->reject(fn () => $client->createOrder([]), 403);
        Http::assertNothingSent();
        config(['services.ghn.mode' => 'test']);
        $this->reject(fn () => $client->verifyStagingShop(), 403);
        $response = Http::response(['code' => 200, 'data' => ['shops' => []]]);
        $this->reject(fn () => $client->verifyStagingShop(), 422);
        $response = Http::response('', 302, ['Location' => 'https://online-gateway.ghn.vn']);
        $this->reject(fn () => $client->verifyStagingShop(), 502);
        Http::assertNotSent(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === 'online-gateway.ghn.vn');
    }

    public function test_timeout_recovers_existing_order_and_preserves_cod_and_shipment_identity(): void
    {
        $this->prepareTask();
        $sends = 0;
        Http::fake(function (Request $request) use (&$sends) {
            $this->assertSame('dev-online-gateway.ghn.vn', parse_url($request->url(), PHP_URL_HOST));
            $this->assertSame(0, DB::transactionLevel());
            if (str_contains($request->url(), '/create')) {
                $sends++;
                $this->assertSame(60000, $request['cod_amount']);
                $this->assertSame(1000, $request['weight']);
                throw new ConnectionException('timeout with secret fixture-secret');
            }

            return $this->ghnResponse($request);
        });
        $service = app(GhnStagingDispatchService::class);
        $this->reject(fn () => $service->submit(1), 504);
        $this->assertDatabaseHas('ghn_staging_dispatches', ['state' => 'uncertain']);
        $this->assertTrue(GhnStagingDispatch::paymentHeld(1));
        $this->reject(fn () => GhnStagingDispatch::assertDirectPaymentAvailable(1), 409);
        $view = $service->submit(1);
        $this->assertSame('FAKE-GHN-1', $view['order_code']);
        $this->assertSame(60000, $view['cod_vnd']);
        $this->assertSame('FAKE-GHN-1', $service->submit(1)['order_code']);
        $this->assertSame(1, $sends);
        $this->assertSame(1, DB::table('shipments')->count());
        $this->assertDatabaseHas('shipping_tasks', ['id' => 1, 'status' => 'created']);
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid', 'paid_amount' => 10000]);
    }

    public function test_submit_success_then_webhook_is_authenticated_deduplicated_and_ignores_out_of_order_updates(): void
    {
        $this->prepareTask();
        config(['services.ghn.staging_webhook_enabled' => true, 'services.ghn.staging_webhook_secret' => str_repeat('s', 40)]);
        Http::fake(fn (Request $request) => $this->ghnResponse($request));
        $service = app(GhnStagingDispatchService::class);
        $view = $service->submit(1);
        $this->assertSame(12000.0, $view['shipping_fee_vnd']);
        $this->assertSame(1000, $view['actual_weight_g']);
        $this->assertSame(1500, $view['chargeable_weight_g']);
        $this->assertSame(1, $view['payment_type_id']);
        $event = [
            'OrderCode' => $view['order_code'], 'ClientOrderCode' => $view['client_order_code'], 'ShopID' => 242498,
            'Status' => 'delivering', 'Type' => 'switch_status', 'Time' => now()->toISOString(),
        ];
        $this->postJson('/api/webhooks/ghn-staging', $event)->assertUnauthorized();
        $headers = ['X-VietTrung-GHN-Staging' => str_repeat('s', 40)];
        $this->postJson('/api/webhooks/ghn-staging', $event, $headers)->assertNoContent();
        $this->postJson('/api/webhooks/ghn-staging', $event, $headers)->assertNoContent();
        $this->postJson('/api/webhooks/ghn-staging', array_replace($event, ['Status' => 'picked', 'Time' => now()->subSeconds(5)->toISOString()]), $headers)->assertNoContent();
        $this->assertSame(2, DB::table('shipment_tracking_events')->where('source', 'ghn_staging_webhook')->count());
        $this->assertDatabaseHas('shipment_tracking_events', ['source' => 'ghn_staging_webhook', 'carrier_status' => 'delivering', 'internal_status' => 'in_transit']);
        $this->assertSame('delivering', $service->view(1)['carrier_status']);
    }

    public function test_carrier_cod_callback_requires_verified_collection_and_keeps_bank_reconciliation_separate(): void
    {
        $this->prepareTask();
        config(['services.ghn.staging_webhook_enabled' => true, 'services.ghn.staging_webhook_secret' => str_repeat('s', 40)]);
        $status = 'ready_to_pick';
        $reportedAmount = 60000;
        $reportedFeePayer = 1;
        $transfer = null;
        Http::fake(function (Request $request) use (&$status, &$reportedAmount, &$reportedFeePayer, &$transfer) {
            if (! str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/detail')) {
                return $this->ghnResponse($request);
            }

            return $this->ghnResponse($request, $status, [
                'updated_date' => now()->toISOString(),
                'cod_amount' => $reportedAmount, 'payment_type_id' => $reportedFeePayer,
                'is_cod_collected' => true, 'cod_collect_date' => now()->subMinutes(2)->toISOString(),
                'is_cod_transferred' => $transfer !== null, 'cod_transfer_date' => $transfer,
            ]);
        });
        $service = app(GhnStagingDispatchService::class);
        $view = $service->submit(1);
        $this->assertSame('pending', $view['carrier_cod_state']);
        $status = 'delivery_fail';
        $this->assertSame('pending', $service->synchronize(1)['carrier_cod_state']);
        $status = 'delivered';
        $this->travel(2)->seconds();
        $reportedAmount = 59999;
        $this->reject(fn () => $service->synchronize(1), 502);
        $reportedAmount = 60000;
        $reportedFeePayer = 2;
        $this->reject(fn () => $service->synchronize(1), 502);
        $reportedFeePayer = 1;
        $this->assertSame('awaiting_carrier_transfer', $service->synchronize(1)['reconciliation_state']);
        $transfer = now()->toISOString();
        $event = ['OrderCode' => $view['order_code'], 'ClientOrderCode' => $view['client_order_code'], 'ShopID' => 242498,
            'Type' => 'cod', 'Status' => 'delivered', 'Time' => now()->toISOString(), 'CODAmount' => 60000, 'CODTransferDate' => $transfer];
        $headers = ['X-VietTrung-GHN-Staging' => str_repeat('s', 40)];
        $this->postJson('/api/webhooks/ghn-staging', $event, $headers)->assertNoContent();
        $this->postJson('/api/webhooks/ghn-staging', $event, $headers)->assertNoContent();
        $this->assertSame('awaiting_bank_reconciliation', $service->view(1)['reconciliation_state']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ghn_staging_carrier_cod_transferred')->count());
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid']);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseCount('customer_balance_ledgers', 0);
    }

    #[DataProvider('partialReturnCallbacks')]
    public function test_partial_return_webhook_holds_every_package_and_rejects_later_full_release(array $signal): void
    {
        $this->prepareTask();
        $second = VnPackage::query()->findOrFail(1)->replicate();
        $second->save();
        DB::table('export_items')->insert(['export_id' => 1, 'vn_package_id' => $second->id]);
        config(['services.ghn.staging_webhook_enabled' => true, 'services.ghn.staging_webhook_secret' => str_repeat('s', 40)]);
        Http::fake(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/available-services')
            ? Http::response(['code' => 200, 'data' => [['service_id' => 5, 'service_type_id' => 5]]])
            : $this->ghnResponse($request));
        $service = app(GhnStagingDispatchService::class);
        $view = $service->submit(1);
        $event = ['OrderCode' => $view['order_code'], 'ClientOrderCode' => $view['client_order_code'], 'ShopID' => 242498,
            'Status' => 'returned', 'Type' => 'switch_status', 'Time' => now()->toISOString()];
        $headers = ['X-VietTrung-GHN-Staging' => str_repeat('s', 40)];
        $partial = array_replace($event, $signal);
        $this->postJson('/api/webhooks/ghn-staging', $partial, $headers)->assertNoContent();
        $this->postJson('/api/webhooks/ghn-staging', $partial, $headers)->assertNoContent();
        $this->postJson('/api/webhooks/ghn-staging', $event, $headers)->assertNoContent();
        $this->reject(fn () => $service->receiveReturned(1, 'Kho đã kiểm'), 409);
        $this->assertTrue($service->view(1)['partial_return_pending']);
        $this->assertSame(1, DB::table('shipment_tracking_events')->where('internal_status', GhnStagingDispatch::PARTIAL_RETURN_REVIEW)->count());
        $this->assertDatabaseHas('shipping_tasks', ['id' => 1, 'status' => 'created']);
        $this->assertDatabaseHas('exports', ['id' => 1, 'status' => 'pending']);
        $this->assertDatabaseHas('shipments', ['id' => 1, 'status' => 'created']);
        $this->assertDatabaseHas('delivery_requests', ['id' => 1, 'shipping_task_id' => 1, 'status' => 'processing']);
        $this->assertDatabaseCount('export_items', 2);
        $this->assertDatabaseCount('collection_released_exports', 0);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid', 'paid_amount' => 10000]);
    }

    public static function partialReturnCallbacks(): array
    {
        return [
            'provider flag' => [['IsPartialReturn' => true]],
            'partial return code' => [['PartialReturnCode' => 'QA411-RETURN']],
            'partial return event type' => [['Type' => 'update_partial_return']],
        ];
    }

    public function test_partial_return_detected_during_release_blocks_even_if_later_detail_omits_it(): void
    {
        $this->prepareTask();
        $partial = false;
        $carrierStatus = 'ready_to_pick';
        Http::fake(function (Request $request) use (&$partial, &$carrierStatus) {
            return $this->ghnResponse($request, $carrierStatus, $partial
                ? ['is_partial_return' => true, 'cod_amount' => 20000, 'updated_date' => null] : []);
        });
        $service = app(GhnStagingDispatchService::class);
        $service->submit(1);
        $carrierStatus = 'returned';
        $partial = true;
        $this->reject(fn () => $service->receiveReturned(1, 'Kho đã kiểm'), 409);
        $partial = false;
        $this->assertTrue($service->synchronize(1)['partial_return_pending']);
        $this->reject(fn () => $service->receiveReturned(1, 'Kho đã kiểm'), 409);
        $this->assertDatabaseCount('export_items', 1);
        $this->assertDatabaseCount('collection_released_exports', 0);
    }

    public function test_demo_finishes_without_financial_writes_and_rejects_out_of_sequence_actions(): void
    {
        $this->prepareTask();
        Http::fake(fn (Request $request) => $this->ghnResponse($request));
        $service = app(GhnStagingDispatchService::class);
        $service->submit(1);
        $count = Http::recorded()->count();
        $this->reject(fn () => $service->simulate(1, 'delivered', null, null), 409);
        foreach (['prepared', 'handed_over', 'in_transit', 'out_for_delivery', 'refused', 'returning', 'returned', 'received_back',
            'prepared', 'handed_over', 'in_transit', 'out_for_delivery', 'delivered', 'cod_collected', 'settlement_pending'] as $step) {
            $service->simulate(1, $step, null, null);
        }
        $this->reject(fn () => $service->simulate(1, 'settled', 123, 3000), 422);
        $service->simulate(1, 'settled', 45000, 3000);
        $service->simulate(1, 'settled', 45000, 3000);
        $view = $service->simulate(1, 'completed', null, null);
        $this->assertSame('completed', $view['demo_state']);
        $this->assertSame('ready_to_pick', $view['carrier_status']);
        $this->assertSame(45000, $view['demo_received_vnd']);
        $this->assertSame($count, Http::recorded()->count());
        $this->assertSame(0, DB::table('payment_transactions')->count());
        $this->assertSame(0, DB::table('customer_balance_ledgers')->count());
        $this->assertSame(0, DB::table('customer_payment_intents')->count());
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid']);
        $this->assertSame(1, DB::table('shipment_tracking_events')->where('source', 'simulated')->where('internal_status', 'settled')->count());
        $this->postJson('/graphql', ['query' => 'mutation { simulateGhnStagingDispatch(task_id: 1, step: "settled") { enabled } }'])
            ->assertJsonStructure(['errors']);
        config(['services.ghn.demo_simulation_enabled' => false]);
        $this->reject(fn () => $service->simulate(1, 'completed', null, null), 403);
    }

    public function test_active_sepay_intent_prevents_reserving_cod_and_return_requires_verified_carrier_state(): void
    {
        $this->prepareTask();
        $carrierStatus = 'ready_to_pick';
        Http::fake(function (Request $request) use (&$carrierStatus) {
            return $this->ghnResponse($request, $carrierStatus);
        });
        DB::table('customer_payment_intents')->insert([
            'payment_voucher_id' => 1, 'provider' => 'sepay', 'status' => 'pending', 'expires_at' => now()->addHour(),
        ]);
        $service = app(GhnStagingDispatchService::class);
        $this->reject(fn () => $service->submit(1), 409);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/create'));
        DB::table('customer_payment_intents')->update(['status' => 'expired']);
        $service->submit(1);
        $this->reject(fn () => $service->receiveReturned(1, 'Đã kiểm'), 409);
        $this->assertTrue(GhnStagingDispatch::paymentHeld(1));
        $carrierStatus = 'returned';
        $this->assertSame('returned', $service->synchronize(1)['carrier_status']);
        $this->reject(fn () => $service->receiveReturned(1, ' '), 422);
        $this->assertSame([], $this->eligiblePackages());
        $this->assertSame('released', $service->receiveReturned(1, 'Đã kiểm lại hàng hoàn')['state']);
        $this->assertDatabaseHas('collection_released_exports', ['export_id' => 1, 'vn_package_id' => 1]);
        $this->assertSame([1], $this->eligiblePackages());
        $this->assertFalse(GhnStagingDispatch::paymentHeld(1));
        $released = $service->view(1);
        $service->acceptWebhook([
            'ShopID' => 242498, 'OrderCode' => $released['order_code'], 'ClientOrderCode' => $released['client_order_code'],
            'Type' => 'update_partial_return', 'Status' => 'returned', 'Time' => now()->toISOString(),
        ]);
        $this->assertTrue($service->view(1)['partial_return_pending']);
        $this->assertDatabaseCount('collection_released_exports', 1);
        $this->assertDatabaseCount('export_items', 0);
    }

    public function test_active_cod_shipment_cancels_from_the_task_and_keeps_financial_records(): void
    {
        $this->prepareTask();
        DB::table('vn_packages')->update(['delivery_status' => 'export_task_created']);
        $operator = User::query()->findOrFail(1);
        Auth::login($operator);
        $status = 'ready_to_pick';
        Http::fake(function (Request $request) use (&$status) {
            if (str_ends_with($request->url(), '/v2/switch-status/cancel')) {
                $status = 'cancel';

                return Http::response(['code' => 200, 'data' => [['order_code' => 'FAKE-GHN-1', 'result' => true]]]);
            }

            return $this->ghnResponse($request, $status, $status === 'cancel' ? ['client_order_code' => ''] : []);
        });
        app(GhnStagingDispatchService::class)->submit(1);
        DB::statement('ALTER TABLE payment_collection_authorizations ADD COLUMN vip_cod_snapshot TEXT');
        DB::statement('ALTER TABLE payment_collection_authorizations ADD COLUMN vip_cod_released_at TEXT');
        DB::table('payment_collection_authorizations')->update([
            'vip_cod_snapshot' => json_encode(['approved_vnd' => 60000]),
            'decision_reason' => 'Phê duyệt thử nghiệm',
        ]);
        $before = DB::table('payment_collection_authorizations')->first();
        $task = app(ShippingTaskService::class)->updateStatus(1, 'cancelled', null, true, 'created_by_mistake');
        $this->assertSame('cancelled', $task['status']);
        $this->assertDatabaseHas('exports', ['id' => 1, 'status' => 'cancelled']);
        $this->assertDatabaseHas('shipments', ['id' => 1, 'status' => 'cancelled', 'carrier_order_id' => 'FAKE-GHN-1']);
        $this->assertDatabaseHas('delivery_requests', ['id' => 1, 'status' => 'awaiting_payment', 'shipping_task_id' => null]);
        $this->assertDatabaseHas('vn_packages', ['id' => 1, 'delivery_status' => 'waiting_payment']);
        $this->assertDatabaseHas('collection_released_exports', ['export_id' => 1, 'vn_package_id' => 1]);
        $this->assertDatabaseMissing('export_items', ['vn_package_id' => 1]);
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid', 'paid_amount' => 10000]);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertFalse(GhnStagingDispatch::paymentHeld(1));
        $after = DB::table('payment_collection_authorizations')->first();
        $before->shipping_task_id = null;
        $before->updated_at = $after->updated_at;
        $this->assertEquals($before, $after);
        $this->assertNull($after->returned_at);
    }

    public function test_create_validation_failure_does_not_mark_order_delivered_or_paid(): void
    {
        $this->prepareTask();
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/create')
            ? Http::response(['code' => 400, 'message' => 'fixture-secret'], 400) : $this->ghnResponse($request));
        $this->reject(fn () => app(GhnStagingDispatchService::class)->submit(1), 422);
        $this->assertDatabaseHas('ghn_staging_dispatches', ['state' => 'uncertain', 'order_code' => null]);
        $this->assertDatabaseHas('shipments', ['status' => 'pending', 'carrier_order_id' => null]);
        $this->assertDatabaseHas('shipping_tasks', ['id' => 1, 'status' => 'created']);
        $this->assertDatabaseHas('payment_vouchers', ['status' => 'partial_paid', 'paid_amount' => 10000]);
    }

    public function test_migration_rollback_preserves_existing_shipping_and_payment_tables(): void
    {
        (require database_path('migrations/2026_11_29_000061_add_ghn_staging_dispatch.php'))->down();
        $this->assertFalse(Schema::hasTable('ghn_staging_dispatches'));
        $this->assertFalse(Schema::hasColumn('shipment_tracking_events', 'event_key'));
        $this->assertTrue(Schema::hasColumn('shipment_tracking_events', 'carrier_status'));
        $this->assertTrue(Schema::hasTable('payment_collection_authorizations'));
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'paid_amount' => 10000]);
    }

    private function prepareTask(): void
    {
        DB::table('payment_collection_authorizations')->update(['status' => 'approved']);
        DB::table('shipping_tasks')->insert(['id' => 1, 'status' => 'created', 'vn_warehouse_id' => 1, 'staging_cargo_description' => 'Sản phẩm thử nghiệm']);
        DB::table('exports')->insert(['id' => 1, 'shipping_task_id' => 1, 'status' => 'pending']);
        DB::transaction(function () {
            $eligible = app(DispatchEligibilityService::class);
            $task = ShippingTask::query()->findOrFail(1);
            $eligible->reserve($task, $eligible->allocation(VnPackage::query()->get()));
            DB::table('export_items')->insert(['id' => 1, 'export_id' => 1, 'vn_package_id' => 1]);
        });
    }

    private function eligiblePackages(): array
    {
        $query = VnPackage::query();
        app(DispatchEligibilityService::class)->constrain($query);

        return $query->pluck('id')->all();
    }

    private function ghnResponse(Request $request, string $status = 'ready_to_pick', array $overrides = [])
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $data = match (basename($path)) {
            'all' => ['shops' => [['_id' => 242498, 'status' => 1, 'district_id' => 10, 'ward_code' => 'W10', 'address' => 'Kho thử nghiệm', 'phone' => '0900000000']]],
            'available-services' => [['service_id' => 1, 'service_type_id' => 2]],
            'ward' => [['WardCode' => 'W12', 'WardName' => 'Phường A', 'DistrictID' => 12]],
            'fee' => ['total' => 12000],
            'leadtime' => ['leadtime' => now()->addDay()->getTimestamp()],
            'create' => ['order_code' => 'FAKE-GHN-1', 'total_fee' => 12000],
            'soc' => ['order_code' => 'FAKE-GHN-1', 'detail' => ['total' => 12000]],
            'detail', 'detail-by-client-code' => [
                'order_code' => 'FAKE-GHN-1', 'client_order_code' => GhnStagingDispatch::query()->firstOrFail()->client_order_code,
                'shop_id' => 242498, 'cod_amount' => 60000, 'status' => $status, 'updated_date' => now()->subSeconds($status === 'returned' ? 1 : 10)->toISOString(),
                'payment_type_id' => 1, 'weight' => 1000, 'calculate_weight' => 1500,
                'is_cod_collected' => false, 'is_cod_transferred' => false,
            ],
            default => throw new \RuntimeException('Unexpected fake endpoint.'),
        };

        return Http::response(['code' => 200, 'data' => array_replace($data, $overrides)]);
    }

    private function reject(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('Expected the operation to fail.');
        } catch (HttpException $failure) {
            $this->assertSame($status, $failure->getStatusCode(), $failure->getMessage());
            $this->assertStringNotContainsString('fixture-secret', $failure->getMessage());
        }
    }
}
