<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\PaymentCollectionResolver;
use App\Models\CnPackage;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Models\Role;
use App\Models\ShippingTask;
use App\Models\User;
use App\Models\VnPackage;
use App\Services\Delivery\DeliveryRequestService;
use App\Services\Payments\PaymentCollectionService;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Payments\VipCodPolicy;
use App\Services\Shipping\DispatchEligibilityService;
use App\Services\Shipping\GhnClient;
use App\Services\Shipping\GhnTaskStagingLabel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class PaymentCollectionWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'payment_collection.checkout_cod_approval_accounts' => []]);
        DB::purge('sqlite');
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::unprepared(<<<'SQL'
            CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, status TEXT);
            CREATE TABLE users (id INTEGER PRIMARY KEY);
            CREATE TABLE shipping_tasks (id INTEGER PRIMARY KEY, status TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE exports (id INTEGER PRIMARY KEY, shipping_task_id INTEGER, status TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE export_items (id INTEGER PRIMARY KEY AUTOINCREMENT, export_id INTEGER, vn_package_id INTEGER UNIQUE, created_at TEXT, updated_at TEXT);
            CREATE TABLE payment_vouchers (id INTEGER PRIMARY KEY, customer_id INTEGER, voucher_type TEXT, voucher_code TEXT, status TEXT, paid_amount NUMERIC, total_amount NUMERIC, created_at TEXT, updated_at TEXT);
            CREATE TABLE payment_voucher_items (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, item_type TEXT, amount NUMERIC);
            CREATE TABLE vn_packages (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, received_at TEXT, inspection_status TEXT, error_resolution_status TEXT, delivery_status TEXT, payment_status TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE delivery_requests (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, delivery_method TEXT, preferred_carrier TEXT, status TEXT, shipping_task_id INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT);
            CREATE TABLE delivery_addresses (id INTEGER PRIMARY KEY, delivery_request_id INTEGER, district_code TEXT, ward_code TEXT, receiver_phone TEXT);
            CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, before_data TEXT, after_data TEXT, created_at TEXT);
            INSERT INTO customers VALUES (1, 'Fixture', 'active'), (2, 'Other', 'active');
            INSERT INTO users VALUES (1);
            SQL);
        (require database_path('migrations/2026_11_29_000060_create_payment_collection_authorizations.php'))->up();
        (require database_path('migrations/2026_11_29_000062_add_checkout_selection_to_delivery_requests.php'))->up();
        $operator = (new User(['status' => 'active']))->forceFill(['id' => 1]);
        $operator->setRelation('role', new Role(['permissions' => ['all']]));
        Auth::setUser($operator);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
    }

    public function test_legacy_paid_dispatches_with_flags_off_while_unpaid_does_not(): void
    {
        $this->voucher(1);
        $this->voucher(2);
        DB::table('payment_vouchers')->where('id', 1)->update(['status' => 'paid', 'paid_amount' => 70000]);
        DB::table('vn_packages')->where('id', 1)->update(['delivery_status' => 'ready_for_delivery', 'payment_status' => 'paid']);
        $this->assertSame([1], $this->eligible());
    }

    public function test_vip_cod_holds_the_actual_balance_and_rechecks_before_dispatch(): void
    {
        $this->configureVipCod();
        $this->codVoucher(1, 3_000_000);
        $this->codVoucher(2, 4_000_000);
        $first = PaymentVoucher::query()->findOrFail(1);
        $second = PaymentVoucher::query()->findOrFail(2);
        $this->assertTrue(app(VipCodPolicy::class)->enabled());
        DB::transaction(fn () => $this->service()->inheritCheckout($first, 'cod'));
        DB::transaction(fn () => $this->service()->inheritCheckout($second, 'cod'));

        $this->assertSame('approved', $first->collectionAuthorization->status, (string) $first->collectionAuthorization->decision_reason);
        $this->assertNotNull(DB::table('payment_collection_authorizations')->where('payment_voucher_id', 1)->value('vip_cod_snapshot'));
        $this->assertSame(3_000_000, $first->collectionAuthorization->vip_cod_snapshot['approved_vnd']);
        $this->assertSame('requested', $second->collectionAuthorization->status);
        $policy = app(VipCodPolicy::class);
        $this->assertSame(2_000_000, $policy->prepaymentAmount($second));
        $this->assertSame([1], $this->eligible());
        DB::table('vn_packages')->insert(['id' => 3, 'payment_voucher_id' => 1, 'payment_status' => 'unpaid']);
        try {
            app(DispatchEligibilityService::class)->allocation(VnPackage::query()->whereKey(1)->get(), lock: false);
            $this->fail('An approved payable must not be allocated to multiple shipments.');
        } catch (HttpException $failure) {
            $this->assertStringContainsString('chưa chọn đủ kiện', $failure->getMessage());
        }
        DB::table('vn_packages')->where('id', 3)->delete();
        try {
            $this->service()->decide(2, 'approve', 'Pending customer payment');
            $this->fail('COD must stay blocked while the supplemental payment is missing.');
        } catch (HttpException $failure) {
            $this->assertStringContainsString('2.000.000', $failure->getMessage());
        }
        $payments = app(PaymentVoucherService::class);
        try {
            $payments->confirmExactCustomerPayment(2, 1_999_999, 'customer_balance', 'QA-COD-WRONG', vipCodPrepayment: true);
            $this->fail('An incorrect supplemental amount must not be recorded.');
        } catch (HttpException $failure) {
            $this->assertSame(422, $failure->getStatusCode());
            $this->assertSame(0, DB::table('payment_transactions')->count());
        }
        $recorded = $payments->confirmExactCustomerPayment(2, 2_000_000, 'customer_balance', 'QA-COD-EXACT', vipCodPrepayment: true);
        $this->assertSame(PaymentVoucher::STATUS_PARTIAL_PAID, $recorded['voucher']->status);
        $this->assertSame(2_000_000, (int) $recorded['voucher']->remaining_amount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'confirm_customer_payment_transaction', 'user_id' => null]);
        $this->assertSame($recorded['transaction']->id,
            $payments->confirmExactCustomerPayment(2, 2_000_000, 'customer_balance', 'QA-COD-EXACT', vipCodPrepayment: true)['transaction']->id);
        $approved = $this->service()->decide(2, 'approve', 'Supplemental payment confirmed by fixture');
        $this->assertSame(2_000_000, $approved->vip_cod_snapshot['approved_vnd']);
        $this->assertSame(0, $policy->assess(1)['available_vnd']);

        DB::table('vip_tiers')->where('id', 1)->update(['cod_shipment_limit_vnd' => 1_000_000]);
        $this->expectException(HttpException::class);
        app(DispatchEligibilityService::class)->assertCodAmount($approved, $second->fresh());
    }

    public function test_checkout_cod_reserves_internal_limit_before_carrier_is_enabled(): void
    {
        $this->configureVipCod();
        config(['services.ghn.staging_create_order_enabled' => false, 'payment_collection.cod_limit_vnd' => 0,
            'payment_collection.vip_cod_staging_limit_vnd' => 0]);
        $this->codVoucher(1, 423_400);
        $voucher = PaymentVoucher::query()->findOrFail(1);

        $this->service()->inheritCheckout($voucher, 'cod');
        $this->service()->inheritCheckout($voucher, 'cod');

        $case = $voucher->collectionAuthorization;
        $dispatch = app(DispatchEligibilityService::class);
        $this->assertSame('approved', $case->status);
        $this->assertSame(423_400, $case->vip_cod_snapshot['approved_vnd']);
        $this->assertSame('ready', $dispatch->voucherReadiness($voucher, $case));
        $this->assertSame([1], $this->eligible());
        $this->assertSame($case->id, $this->service()->decide(1, 'approve', 'Kiểm tra lại')->id);
        $this->assertDatabaseCount('payment_collection_authorizations', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'payment_collection_approve')->count());
        $this->assertSame(PaymentVoucher::STATUS_PARTIAL_PAID, $voucher->fresh()->status);
        $this->assertSame(423_400, $dispatch->assertCodAmount($case, $voucher, requireCarrier: false));
        $package = VnPackage::query()->findOrFail(1);
        $package->setRelation('cnPackage', (new CnPackage)->setRelation('order', Order::query()->findOrFail(1)));
        $this->assertSame(423_400, (int) $dispatch->allocation($package->newCollection([$package]), lock: false)->approved_vnd);
        try {
            $dispatch->assertCodAmount($case, $voucher);
            $this->fail('Preparation must not enable carrier submission.');
        } catch (HttpException $failure) {
            $this->assertStringContainsString('GHN Staging', $failure->getMessage());
        }

        DB::table('orders')->where('id', 1)->update(['deposit_remaining_amount_vnd' => 1000]);
        $this->assertSame([], $this->eligible());
        $this->assertSame('cod_blocked', $dispatch->voucherReadiness($voucher, $case));
        $this->expectExceptionMessage('tiền đặt cọc');
        $dispatch->assertCodAmount($case, $voucher, requireCarrier: false);
    }

    public function test_cancelling_and_reassigning_vip_cod_preserves_the_single_approval_and_exposure(): void
    {
        $this->configureVipCod();
        DB::statement('ALTER TABLE ghn_staging_dispatches ADD COLUMN updated_at TEXT');
        $this->codVoucher(1, 423_400);
        $voucher = PaymentVoucher::query()->findOrFail(1);
        $this->service()->inheritCheckout($voucher, 'cod');
        $case = $voucher->collectionAuthorization;
        $dispatch = app(DispatchEligibilityService::class);
        $policy = app(VipCodPolicy::class);
        $approvalFields = ['status', 'approved_vnd', 'approved_by', 'approved_at', 'approval_expires_at', 'vip_cod_released_at', 'decision_reason'];
        $approval = $case->only($approvalFields);
        $financial = $voucher->fresh()->getRawOriginal();
        $package = VnPackage::query()->findOrFail(1);
        $package->setRelation('cnPackage', (new CnPackage)->setRelation('order', Order::query()->findOrFail(1)));
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            DB::table('shipping_tasks')->insert(['id' => $attempt, 'status' => $attempt === 2 ? 'preparing' : 'created']);
            DB::table('exports')->insert(['id' => $attempt, 'shipping_task_id' => $attempt]);
            $task = ShippingTask::query()->findOrFail($attempt);
            DB::transaction(function () use ($dispatch, $task, $package) {
                $dispatch->reserve($task, $dispatch->allocation($package->newCollection([$package])));
                DB::table('export_items')->insert(['export_id' => $task->id, 'vn_package_id' => $package->id]);
            });
            $this->assertSame(423_400, $policy->assess(1)['exposure_vnd']);
            DB::transaction(function () use ($dispatch, $task) {
                $this->assertSame('waiting_payment', $dispatch->transition($task->fresh('exportSlip.items'), ShippingTask::STATUS_CANCELLED));
                DB::table('delivery_requests')->update(['shipping_task_id' => null, 'status' => 'awaiting_payment']);
            });
            $this->assertEquals($approval, $case->fresh()->only($approvalFields));
            $this->assertNull($case->fresh()->shipping_task_id);
            $this->assertSame([1], $this->eligible());
            $this->assertSame(423_400, $policy->assess(1)['exposure_vnd']);
        }
        $this->assertDatabaseCount('export_items', 0);
        $this->assertDatabaseCount('collection_released_exports', 3);
        $this->assertDatabaseCount('payment_collection_authorizations', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
        $this->assertSame($financial, $voucher->fresh()->getRawOriginal());
        $expiresAt = $case->approval_expires_at;
        $case->update(['approval_expires_at' => now()->subMinute()]);
        $this->assertSame([], $this->eligible());
        $this->assertSame(0, $policy->assess(1)['exposure_vnd']);
        $case->update(['approval_expires_at' => $expiresAt, 'status' => 'revoked']);
        $this->assertSame([], $this->eligible());
        $this->assertSame(0, $policy->assess(1)['exposure_vnd']);
    }

    public function test_existing_checkout_request_requires_a_valid_recipient_phone_without_otp(): void
    {
        $this->configureVipCod();
        config(['payment_collection.cod' => false, 'services.ghn.staging_create_order_enabled' => false]);
        $this->codVoucher(1, 423_400);
        $voucher = PaymentVoucher::query()->findOrFail(1);
        $this->service()->inheritCheckout($voucher, 'cod');
        $case = $voucher->collectionAuthorization;
        $this->assertSame('requested', $case->status);
        $this->assertTrue($this->service()->canRecheckCheckout($voucher, $case));
        $this->assertStringContainsString('đang tắt', $this->service()->codBlockReason($voucher, $case));

        config(['payment_collection.cod' => true]);
        DB::table('customer_accounts')->where('id', 1)->update(['phone_verified_at' => null]);
        DB::table('delivery_addresses')->where('delivery_request_id', 1)->update(['receiver_phone' => '123']);
        $this->assertStringContainsString('điện thoại', $this->service()->codBlockReason($voucher->fresh(), $case));
        DB::table('delivery_addresses')->where('delivery_request_id', 1)->update(['receiver_phone' => '0900000000']);
        $this->assertNull($this->service()->codBlockReason($voucher->fresh(), $case));
        $this->assertSame('approved', $this->service()->decide(1, 'approve', 'Kiểm tra lại')->status);
        $this->assertNull(DB::table('customer_accounts')->where('id', 1)->value('phone_verified_at'));
        $this->assertSame([1], $this->eligible());
    }

    public function test_scoped_checkout_cod_recheck_reports_all_blockers_and_approves_only_the_allowed_account(): void
    {
        $this->configureVipCod();
        config(['payment_collection.cod' => false, 'payment_collection.vip_cod' => false,
            'payment_collection.checkout_cod_approval_accounts' => ['1'],
            'services.ghn.staging_create_order_enabled' => false,
            'payment_collection.vip_cod_staging_limit_vnd' => 0]);
        $this->codVoucher(1, 423_400);
        DB::table('vip_tiers')->where('id', 1)->update(['cod_enabled' => false]);
        DB::table('customer_accounts')->where('id', 1)->update(['phone_verified_at' => null]);
        DB::table('delivery_addresses')->where('delivery_request_id', 1)->update(['receiver_phone' => null]);
        $voucher = PaymentVoucher::query()->findOrFail(1);
        $this->service()->inheritCheckout($voucher, 'cod');

        $args = ['voucher_id' => 1];
        $resolver = app(PaymentCollectionResolver::class);
        $view = $resolver->recheckCheckoutCod(null, $args);
        $this->assertSame('cod_blocked', $view['dispatch_readiness']);
        $this->assertEqualsCanonicalizing([
            'Hạng VIP chưa có chính sách COD đang hiệu lực.',
            'Số điện thoại người nhận không hợp lệ.',
        ], $view['cod_block_reasons']);
        $this->assertSame([], $this->eligible());
        $this->assertDatabaseCount('payment_collection_authorizations', 1);

        DB::table('vip_tiers')->where('id', 1)->update(['cod_enabled' => true]);
        DB::table('delivery_addresses')->where('delivery_request_id', 1)->update(['receiver_phone' => '0900000000']);
        $view = $resolver->recheckCheckoutCod(null, $args);
        $this->assertSame('ready', $view['dispatch_readiness']);
        $this->assertSame(423_400, $view['authorization']['approved_vnd']);
        $this->assertSame([1], $this->eligible());

        config(['payment_collection.checkout_cod_approval_accounts' => ['99']]);
        $this->assertSame([], $this->eligible());
        $this->assertDatabaseCount('payment_collection_authorizations', 1);
        $this->assertDatabaseCount('payment_transactions', 0);
    }

    public static function stagingCreateResponses(): array
    {
        return ['500k' => [500_000, false], '692962 with timeout' => [692_962, true], 'Bronze limit with empty code' => [5_000_000, true, true]];
    }

    #[DataProvider('stagingCreateResponses')]
    public function test_task_staging_label_uses_checkout_address_and_never_updates_logistics_or_money(int $amount, bool $loseResponse, bool $emptyCode = false): void
    {
        $this->configureVipCod();
        $this->codVoucher(1, $amount);
        $this->service()->inheritCheckout(PaymentVoucher::query()->findOrFail(1), 'cod');
        DB::statement('ALTER TABLE shipping_tasks ADD COLUMN task_code TEXT');
        DB::unprepared(<<<'SQL'
            ALTER TABLE shipping_tasks ADD COLUMN carrier_code TEXT;
            ALTER TABLE shipping_tasks ADD COLUMN delivery_method TEXT;
            ALTER TABLE shipping_tasks ADD COLUMN vn_warehouse_id INTEGER;
            ALTER TABLE shipping_tasks ADD COLUMN cod_amount INTEGER;
            ALTER TABLE shipping_tasks ADD COLUMN staging_cargo_description TEXT;
            ALTER TABLE delivery_requests ADD COLUMN delivery_note TEXT;
            ALTER TABLE delivery_requests ADD COLUMN customer_id INTEGER;
            ALTER TABLE delivery_requests ADD COLUMN order_id INTEGER;
            ALTER TABLE orders ADD COLUMN submitted_by_customer_account_id INTEGER;
            ALTER TABLE orders ADD COLUMN creation_source TEXT;
            ALTER TABLE delivery_addresses ADD COLUMN receiver_name TEXT;
            ALTER TABLE delivery_addresses ADD COLUMN province_code TEXT;
            ALTER TABLE delivery_addresses ADD COLUMN address_line TEXT;
            ALTER TABLE delivery_addresses ADD COLUMN full_address TEXT;
            ALTER TABLE ghn_staging_dispatches ADD COLUMN shipping_task_id INTEGER;
            ALTER TABLE vn_packages ADD COLUMN cn_package_id INTEGER;
            ALTER TABLE vn_packages ADD COLUMN vn_batch_receipt_id INTEGER;
            CREATE TABLE cn_packages (id INTEGER PRIMARY KEY, order_id INTEGER, deleted_at TEXT);
            CREATE TABLE vn_warehouses (id INTEGER PRIMARY KEY, address TEXT, deleted_at TEXT);
            CREATE TABLE vn_batch_receipts (id INTEGER PRIMARY KEY, vn_warehouse_id INTEGER);
            INSERT INTO cn_packages VALUES (1, 1, NULL);
            INSERT INTO vn_warehouses VALUES (1, 'Warehouse for GHN test', NULL);
            INSERT INTO vn_batch_receipts VALUES (1, 1);
            UPDATE vn_packages SET cn_package_id=1, vn_batch_receipt_id=1;
            UPDATE delivery_requests SET delivery_note='Leave at reception', customer_id=1, order_id=1;
            UPDATE orders SET submitted_by_customer_account_id=1, creation_source='customer_portal';
            UPDATE delivery_addresses SET receiver_name='Snapshot recipient', province_code='235', district_code='1617',
                ward_code='290101', address_line='Snapshot street', full_address='Snapshot full address';
            SQL);
        foreach (['actual_weight', 'actual_length', 'actual_width', 'actual_height'] as $column) {
            DB::statement("ALTER TABLE vn_packages ADD COLUMN {$column} NUMERIC DEFAULT 10");
        }
        DB::table('vn_packages')->where('id', 1)->update(['actual_weight' => 0.8]);
        DB::table('shipping_tasks')->insert(['id' => 1, 'task_code' => 'FIXTURE-TASK', 'status' => 'created',
            'carrier_code' => 'ghn', 'delivery_method' => 'door_delivery', 'vn_warehouse_id' => 1,
            'cod_amount' => $amount, 'staging_cargo_description' => 'Textiles']);
        DB::table('exports')->insert(['id' => 1, 'shipping_task_id' => 1, 'status' => 'pending']);
        DB::table('export_items')->insert(['id' => 1, 'export_id' => 1, 'vn_package_id' => 1]);
        DB::table('payment_collection_authorizations')->update(['shipping_task_id' => 1]);
        DB::table('delivery_requests')->update(['shipping_task_id' => 1, 'status' => DeliveryRequest::STATUS_PROCESSING]);
        $storage = storage_path();
        $folder = sys_get_temp_dir().'/ghn-task-label-'.bin2hex(random_bytes(8));
        $files = app(Filesystem::class);
        $files->ensureDirectoryExists($folder, 0700);
        app()->useStoragePath($folder);
        try {
            config(['services.ghn.staging_task_label_enabled' => true, 'services.ghn.staging_create_order_enabled' => false,
                'services.ghn.token' => 'fixture-token', 'services.ghn.shop_id' => 242498,
                'services.ghn.from_district_id' => 10, 'services.ghn.from_ward_code' => 'W10',
                'services.ghn.staging_warehouse_pickups' => [1 => ['shop_id' => 242498, 'province_id' => 235,
                    'district_id' => 10, 'ward_code' => 'W10', 'phone' => '+84980000000']],
                'payment_collection.vip_cod_staging_limit_vnd' => GhnClient::MAX_COD_VND, 'payment_collection.vip_cod_carrier_limit_vnd' => 0]);
            $reference = null;
            $remoteStatus = 'ready_to_pick';
            $canFindRemote = false;
            Http::preventStrayRequests();
            Http::fake(function (Request $request) use (&$reference, &$remoteStatus, &$canFindRemote, $loseResponse, $emptyCode, $amount) {
                $this->assertStringStartsWith(GhnClient::STAGING_URL.'/', $request->url());
                $endpoint = basename(parse_url($request->url(), PHP_URL_PATH));
                if ($endpoint === 'detail-by-client-code' && ! $canFindRemote) {
                    return Http::response(['code' => 400, 'message' => 'Đơn hàng không tồn tại'], 400);
                }
                if ($endpoint === 'create') {
                    $this->assertNull($reference);
                    $reference = $request['client_order_code'];
                    $this->assertSame('Snapshot recipient', $request['to_name']);
                    $this->assertSame('0900000000', $request['to_phone']);
                    $this->assertSame('Snapshot full address', $request['to_address']);
                    $this->assertSame(1617, $request['to_district_id']);
                    $this->assertSame('290101', $request['to_ward_code']);
                    $this->assertFalse($request['is_new_from_address']);
                    $this->assertSame('Warehouse for GHN test', $request['from_address']);
                    $this->assertSame('Pickup ward', $request['from_ward_name']);
                    $this->assertSame('Leave at reception', $request['note']);
                    $this->assertSame($amount, $request['cod_amount']);
                    $this->assertSame(1, $request['payment_type_id']);
                    if ($loseResponse) {
                        if ($emptyCode) {
                            return Http::response(['code' => 200, 'data' => ['order_code' => '']]);
                        }

                        return Http::response(['code' => 504], 504);
                    }
                }
                if ($endpoint === 'fee') {
                    $this->assertSame(1617, $request['to_district_id']);
                    $this->assertSame('290101', $request['to_ward_code']);
                    $this->assertArrayNotHasKey('to_phone', $request->data());
                }

                return Http::response(['code' => 200, 'data' => match ($endpoint) {
                    'all' => ['shops' => [['_id' => 242498, 'status' => 1, 'district_id' => 10, 'ward_code' => 'W10', 'address' => 'Warehouse for GHN test', 'phone' => '0980000000']]],
                    'province' => [['ProvinceID' => 235, 'ProvinceName' => 'Province']],
                    'district' => [['DistrictID' => 1617, 'ProvinceID' => 235, 'DistrictName' => 'District'],
                        ['DistrictID' => 10, 'ProvinceID' => 235, 'DistrictName' => 'Pickup district']],
                    'ward' => [['WardCode' => '290101', 'DistrictID' => 1617, 'WardName' => 'Ward'],
                        ['WardCode' => 'W10', 'DistrictID' => 10, 'WardName' => 'Pickup ward']],
                    'available-services' => [['service_id' => 123, 'service_type_id' => 2, 'short_name' => 'GHN']],
                    'fee' => ['total' => 12000],
                    'leadtime' => ['leadtime' => now()->addDay()->timestamp],
                    'create' => ['order_code' => 'FIXTUREGHN', 'total_fee' => 12500],
                    'detail', 'detail-by-client-code' => ['order_code' => 'FIXTUREGHN', 'client_order_code' => $reference, 'shop_id' => 242498,
                        'status' => $remoteStatus, 'cod_amount' => $amount, 'payment_type_id' => 1, 'updated_date' => now()->toISOString()],
                    'soc' => ['order_code' => 'FIXTUREGHN', 'detail' => ['total' => 13000]],
                    'gen-token' => ['token' => 'staging-print-token'],
                    default => throw new \RuntimeException('Unexpected GHN request'),
                }]);
            });
            $task = ShippingTask::query()->findOrFail(1);
            $labels = app(GhnTaskStagingLabel::class);
            config(['services.ghn.staging_recipient_account_ids' => []]);
            try {
                $labels->manage($task, 'create', true, 1);
                $this->fail('Expected authorized Staging account.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
                Http::assertNothingSent();
            }
            config(['services.ghn.staging_recipient_account_ids' => [1]]);
            DB::table('delivery_requests')->update(['customer_id' => 2]);
            try {
                $labels->manage($task, 'create', true, 1);
                $this->fail('Expected a mismatched recipient owner to be rejected.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
                Http::assertNothingSent();
            }
            DB::table('delivery_requests')->update(['customer_id' => 1]);
            $this->assertSame(12000, $labels->manage($task, 'quote', false, 1)['quoted_fee_vnd']);
            try {
                $labels->manage($task, 'create', true, 1);
                $this->fail('Expected the positive fee difference to require a decision.');
            } catch (HttpException $error) {
                $this->assertStringContainsString('doanh nghiệp chịu chênh lệch', $error->getMessage());
                Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/create'));
            }
            try {
                $labels->manage($task, 'create', false, 1);
                $this->fail('Expected explicit confirmation.');
            } catch (HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
                Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/create'));
            }
            if ($loseResponse) {
                foreach ([502, 409] as $status) {
                    try {
                        $labels->manage($task, 'create', true, 1, companyPaysDifference: true);
                        $this->fail('Expected the previous POST to stay pending.');
                    } catch (HttpException $error) {
                        $this->assertSame($status, $error->getStatusCode());
                        $this->assertArrayNotHasKey('order_code', $labels->view($task));
                    }
                }
                $canFindRemote = true;
            }
            $this->assertSame('FIXTUREGHN', $labels->manage($task, 'create', true, 1, companyPaysDifference: true)['order_code']);
            $label = $labels->manage($task, 'create', true, 1, companyPaysDifference: true);
            $this->assertSame('FIXTUREGHN', $label['order_code']);
            $this->assertSame($loseResponse ? null : 12500, $label['create_fee_vnd'] ?? null);
            $this->assertSame(13000, $label['soc_fee_vnd']);
            $this->assertSame(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/create'))->count());
            $this->assertSame('https://dev-online-gateway.ghn.vn/a5/public-api/printA5?token=staging-print-token',
                $labels->manage($task, 'print', false, 1)['print_url']);
            $remoteStatus = 'delivered';
            $this->assertSame('delivered', $labels->manage($task, 'sync', false, 1)['carrier_status']);
            $this->assertSame('created', $task->fresh()->status);
            $this->assertDatabaseHas('delivery_requests', ['id' => 1, 'status' => DeliveryRequest::STATUS_PROCESSING]);
            $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'paid_amount' => 10000, 'status' => PaymentVoucher::STATUS_PARTIAL_PAID]);
            $this->assertDatabaseCount('shipments', 0);
            $this->assertDatabaseCount('payment_transactions', 0);
        } finally {
            app()->useStoragePath($storage);
            $files->deleteDirectory($folder);
        }
    }

    public function test_vip_limits_and_exceptions_are_separate_from_deposit_and_credit(): void
    {
        $this->configureVipCod();
        $policy = app(VipCodPolicy::class);
        foreach ([1 => 5_000_000, 2 => 10_000_000, 3 => 25_000_000, 4 => 50_000_000] as $tier => $expected) {
            DB::table('customers')->where('id', 1)->update(['vip_tier_id' => $tier]);
            $this->assertSame($expected, $policy->assess(1)['limit_vnd']);
        }
        DB::table('customers')->where('id', 1)->update(['vip_tier_id' => 1]);
        DB::table('customer_collection_policies')->where('customer_id', 1)->update([
            'cod_exception_vnd' => 12_000_000, 'cod_exception_until' => now()->addDay(), 'credit_limit_vnd' => 123,
        ]);
        $this->assertSame(12_000_000, $policy->assess(1)['limit_vnd']);
        $this->assertSame(5_000_000, $policy->assess(1)['shipment_limit_vnd']);
        config(['payment_collection.vip_cod_staging_limit_vnd' => 2_000_000, 'payment_collection.vip_cod_carrier_limit_vnd' => 0]);
        $this->assertSame(2_000_000, $policy->assess(1)['max_cod_vnd']);
        $this->assertDatabaseHas('customer_collection_policies', ['customer_id' => 1, 'credit_limit_vnd' => 123]);

        DB::table('customers')->where('id', 1)->update(['vip_tier_id' => null]);
        $this->assertStringContainsString('Hạng VIP', $policy->assess(1)['reason']);
        DB::table('customers')->where('id', 1)->update(['vip_tier_id' => 1]);
        DB::table('customer_accounts')->where('customer_id', 1)->update(['phone_verified_at' => null]);
        $this->assertNull($policy->assess(1)['reason']);
        DB::table('customer_accounts')->where('customer_id', 1)->update(['phone_verified_at' => now()]);
        DB::table('customer_collection_policies')->where('customer_id', 1)->update(['cod_allowed' => false]);
        $this->assertStringContainsString('hạn chế', $policy->assess(1)['reason']);
    }

    public function test_vip_cod_checks_deposit_and_retains_exposure_after_delivery_until_release(): void
    {
        $this->configureVipCod();
        $this->codVoucher(1, 3_000_000);
        $this->codVoucher(2, 4_000_000);
        $policy = app(VipCodPolicy::class);
        $second = PaymentVoucher::query()->findOrFail(2);
        DB::table('orders')->where('id', 2)->update(['deposit_remaining_amount_vnd' => 1]);
        $this->assertStringContainsString('đặt cọc', $policy->assess(1, $second)['reason']);
        DB::table('orders')->where('id', 2)->update(['deposit_remaining_amount_vnd' => 0]);
        $first = PaymentVoucher::query()->findOrFail(1);
        DB::transaction(fn () => $this->service()->inheritCheckout($first, 'cod'));
        $case = $first->collectionAuthorization;
        $case->update(['handed_over_at' => now()->subDays(9), 'delivered_at' => now()->subDays(8), 'approval_expires_at' => now()->subDay()]);
        $this->assertSame(3_000_000, $policy->assess(1)['exposure_vnd']);
        DB::table('payment_vouchers')->where('id', 1)->update(['status' => 'paid', 'paid_amount' => 3_010_000]);
        $this->assertSame(3_000_000, $policy->assess(1)['exposure_vnd'], 'A paid flag is not proof of carrier reconciliation.');
        $case->forceFill(['returned_at' => now(), 'vip_cod_released_at' => now()])->save();
        $this->assertSame(0, $policy->assess(1)['exposure_vnd']);
    }

    public function test_checkout_cod_auto_approves_the_remaining_amount_only_when_eligible(): void
    {
        config([
            'payment_collection.cod' => true, 'payment_collection.cod_limit_vnd' => 70000,
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_create_order_enabled' => true,
        ]);
        DB::statement('CREATE TABLE ghn_staging_dispatches (id INTEGER PRIMARY KEY)');
        DB::table('customer_collection_policies')->insert(['customer_id' => 1, 'cod_allowed' => true]);
        $this->voucher(1);
        $this->voucher(2);
        DB::table('delivery_requests')->update(['checkout_selection' => json_encode(['collection_method' => 'cod'])]);
        $voucher = PaymentVoucher::query()->findOrFail(1);
        $this->service()->inheritCheckout($voucher, 'cod');
        $this->assertSame('partial_paid', $voucher->fresh()->status);
        $this->assertDatabaseHas('payment_collection_authorizations', ['payment_voucher_id' => 1, 'status' => 'approved', 'approved_vnd' => 60000]);
        $this->assertSame([1], $this->eligible());

        $second = PaymentVoucher::query()->findOrFail(2);
        $this->service()->inheritCheckout($second, 'cod');
        $this->assertDatabaseHas('payment_collection_authorizations', ['payment_voucher_id' => 2, 'status' => 'requested', 'approved_vnd' => null]);
        $this->assertSame([], $this->service()->options($second));
        $this->assertSame([1], $this->eligible());

        $cancelled = $this->service()->cancelRequest(1, 1);
        $this->assertSame('revoked', $cancelled->status);
        $this->assertFalse($this->service()->canRecheckCheckout($voucher, $cancelled));
        $this->assertTrue($this->service()->checkoutCodPaymentFallback($voucher, $cancelled));
        $this->assertSame([], $this->eligible());
    }

    public function test_postpaid_approval_uses_remaining_balance_and_reserves_credit(): void
    {
        config(['payment_collection.postpaid' => true]);
        $this->voucher(1);
        $this->voucher(2);
        $this->service()->setPolicy(1, false, 100000, 14);
        $this->service()->request(1, 'postpaid', 1);
        $this->service()->request(2, 'postpaid', 1);
        $this->assertSame([], $this->eligible());
        $first = $this->service()->decide(1, 'approve', 'Verified terms');
        $this->assertSame(60000, (int) $first->approved_vnd);
        $this->assertSame([1], $this->eligible());
        $dispatch = app(DispatchEligibilityService::class);
        $this->assertSame($first->id, $dispatch->allocation(VnPackage::query()->whereKey(1)->get(), lock: false)?->id);
        $this->assertNull($first->fresh()->shipping_task_id);
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid']);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Hạn mức khả dụng');
        $this->service()->decide(2, 'approve', 'Would exceed limit');
    }

    public function test_postpaid_reservation_can_be_released_and_delivery_does_not_set_paid(): void
    {
        config(['payment_collection.postpaid' => true]);
        $this->voucher(1);
        $this->service()->setPolicy(1, false, 100000, 14);
        $this->service()->request(1, 'postpaid', 1);
        $this->service()->decide(1, 'approve', 'Terms accepted');
        DB::table('shipping_tasks')->insert(['id' => 1]);
        DB::table('exports')->insert(['id' => 1, 'shipping_task_id' => 1]);
        $task = ShippingTask::query()->findOrFail(1);
        $dispatch = app(DispatchEligibilityService::class);
        DB::transaction(function () use ($dispatch, $task) {
            $case = $dispatch->allocation(VnPackage::query()->get());
            $dispatch->reserve($task, $case);
            DB::table('export_items')->insert(['export_id' => 1, 'vn_package_id' => 1]);
        });
        $this->assertSame([], $this->eligible());
        $this->assertSame('waiting_payment', DB::transaction(fn () => $dispatch->transition($task->fresh('exportSlip.items'), ShippingTask::STATUS_CANCELLED)));
        $this->assertDatabaseHas('collection_released_exports', ['export_id' => 1, 'vn_package_id' => 1]);
        $this->assertSame([1], $this->eligible());
        // ShippingTaskService restores the linked delivery request before a retry.
        DB::table('delivery_requests')->update(['shipping_task_id' => null, 'status' => 'awaiting_payment']);
        $case = \App\Models\PaymentCollectionAuthorization::query()->where('payment_voucher_id', 1)->firstOrFail();
        $expiresAt = $case->approval_expires_at;
        $case->update(['approval_expires_at' => now()->subMinute()]);
        $this->assertSame([], $this->eligible());
        $package = VnPackage::query()->with(['paymentVoucher.collectionAuthorization', 'paymentVoucher.deliveryRequest'])->findOrFail(1);
        $this->assertSame('Quyền trả sau đã hết hạn.', $dispatch->releasedPackageBlockReason($package));
        $case->update(['approval_expires_at' => $expiresAt]);

        DB::table('shipping_tasks')->insert(['id' => 2]);
        DB::table('exports')->insert(['id' => 2, 'shipping_task_id' => 2]);
        $task = ShippingTask::query()->findOrFail(2);
        DB::transaction(function () use ($dispatch, $task) {
            $dispatch->reserve($task, $dispatch->allocation(VnPackage::query()->get()));
            DB::table('export_items')->insert(['id' => 2, 'export_id' => 2, 'vn_package_id' => 1]);
            $dispatch->transition($task->fresh('exportSlip.items'), ShippingTask::STATUS_IN_TRANSIT);
            $dispatch->transition($task->fresh('exportSlip.items'), ShippingTask::STATUS_COMPLETED);
        });
        $case = $this->service()->confirmReceipt(1, 1);
        $this->assertNotNull($case->due_at);
        $this->assertNotNull($case->receipt_confirmed_at);
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid']);
        DB::table('delivery_requests')->update(['status' => 'delivered']);
        app(DeliveryRequestService::class)->markVoucherPaid(PaymentVoucher::query()->findOrFail(1));
        $this->assertDatabaseHas('delivery_requests', ['id' => 1, 'status' => 'delivered']);
    }

    public function test_cod_is_hidden_and_cannot_be_requested_before_carrier_integration(): void
    {
        config(['payment_collection.deposit_cod' => true, 'payment_collection.cod_limit_vnd' => 70000]);
        $this->voucher(1);
        $this->service()->setPolicy(1, true, 0, 0);
        $voucher = PaymentVoucher::query()->findOrFail(1);
        $this->assertSame([], $this->service()->options($voucher));
        $this->assertSame([], $this->eligible());
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Luồng giao nhận COD chưa khả dụng');
        $this->service()->request(1, 'deposit_cod', 1);
    }

    public function test_request_confirmation_is_idempotent_and_shows_admin_decision_to_the_customer(): void
    {
        config(['payment_collection.postpaid' => true]);
        $this->voucher(1);
        $this->service()->setPolicy(1, false, 100000, 14);
        $voucher = PaymentVoucher::query()->findOrFail(1);
        $initial = $this->service()->present($voucher, null, true);
        $this->assertSame('delivery', $initial['delivery_method']);
        $this->assertSame(14, $initial['postpaid_term_days']);
        $this->assertSame(['postpaid'], $initial['available_methods']);
        try {
            $this->service()->request(1, 'postpaid', 1, 'pickup_at_warehouse');
            $this->fail('Confirmed delivery method must match the issued voucher.');
        } catch (HttpException $failure) {
            $this->assertSame(409, $failure->getStatusCode());
        }
        $first = $this->service()->request(1, 'postpaid', 1, 'delivery');
        $repeated = $this->service()->request(1, 'postpaid', 1, 'delivery');
        $this->assertSame($first->id, $repeated->id);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'payment_collection_request')->count());
        $approved = $this->service()->decide(1, 'approve', 'Verified terms');
        $view = $this->service()->present($voucher, $approved, true);
        $this->assertSame('approved', $view['authorization']['status']);
        $this->assertSame(['approve', 'request'], array_column($view['history'], 'action'));
        $this->assertArrayNotHasKey('actor', $view['history'][0]);
        $this->assertSame('ready', app(DispatchEligibilityService::class)->voucherReadiness($voucher, $approved));
    }

    public function test_pickup_requires_correct_code_and_payment_and_creates_no_shipping_task(): void
    {
        config(['payment_collection.pickup' => true]);
        $this->voucher(1, 'pickup_at_warehouse');
        $this->service()->request(1, 'pickup', 1);
        $case = $this->service()->decide(1, 'approve', 'Counter pickup');
        try {
            $this->service()->pickup(1, $case->pickup_code, 'Recipient', 'Receipt');
            $this->fail('An unpaid voucher cannot be handed over.');
        } catch (HttpException $failure) {
            $this->assertSame(422, $failure->getStatusCode());
        }
        DB::table('payment_vouchers')->update(['status' => 'paid', 'paid_amount' => 70000]);
        DB::table('vn_packages')->update(['delivery_status' => 'ready_for_delivery', 'payment_status' => 'paid']);
        DB::table('delivery_requests')->update(['status' => DeliveryRequest::STATUS_READY_TO_SHIP]);
        $this->assertSame([], $this->eligible());
        try {
            $this->service()->pickup(1, str_repeat('X', 16), 'Recipient', 'Receipt');
            $this->fail('An invalid pickup code cannot release a paid package.');
        } catch (HttpException $failure) {
            $this->assertSame(422, $failure->getStatusCode());
        }
        $this->service()->pickup(1, $case->pickup_code, 'Recipient', 'Receipt');
        $this->assertDatabaseHas('vn_packages', ['id' => 1, 'delivery_status' => 'delivered']);
        $this->assertSame(0, DB::table('shipping_tasks')->count());
    }

    public function test_operator_without_permission_cannot_approve(): void
    {
        config(['payment_collection.postpaid' => true]);
        $this->voucher(1);
        $this->service()->setPolicy(1, false, 100000, 14);
        $this->service()->request(1, 'postpaid', 1);
        Auth::user()->setRelation('role', new Role(['permissions' => ['payment_vouchers.read']]));
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('không có quyền');
        $this->service()->decide(1, 'approve', 'Attempt');
    }

    public function test_overdue_credit_blocks_approval_even_with_unused_limit(): void
    {
        config(['payment_collection.postpaid' => true]);
        $this->voucher(1);
        $this->voucher(2);
        $this->service()->setPolicy(1, false, 200000, 14);
        $this->service()->request(1, 'postpaid', 1);
        $this->service()->request(2, 'postpaid', 1);
        $first = $this->service()->decide(1, 'approve', 'Verified terms');
        DB::table('shipping_tasks')->insert(['id' => 1, 'status' => ShippingTask::STATUS_COMPLETED]);
        $first->update(['shipping_task_id' => 1, 'delivered_at' => now()->subDays(15), 'due_at' => now()->subDay()]);
        $this->assertSame([], $this->service()->options(PaymentVoucher::query()->findOrFail(2)));
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('quá hạn');
        $this->service()->decide(2, 'approve', 'Attempt with overdue credit');
    }

    public function test_return_requires_failed_delivery_and_preserves_financial_state(): void
    {
        config(['payment_collection.postpaid' => true]);
        $this->voucher(1);
        $this->service()->setPolicy(1, false, 100000, 14);
        $this->service()->request(1, 'postpaid', 1);
        $case = $this->service()->decide(1, 'approve', 'Terms accepted');
        DB::table('shipping_tasks')->insert(['id' => 1, 'status' => 'in_transit']);
        DB::table('exports')->insert(['id' => 1, 'shipping_task_id' => 1, 'status' => 'in_transit']);
        DB::table('export_items')->insert(['export_id' => 1, 'vn_package_id' => 1]);
        DB::table('delivery_requests')->update(['shipping_task_id' => 1, 'status' => 'shipped']);
        $case->update(['shipping_task_id' => 1, 'handed_over_at' => now()]);
        $this->service()->recordDeliveryException(1, 'failure', 'Carrier refused receipt');
        $returned = $this->service()->recordDeliveryException(1, 'return', 'Warehouse receipt');
        $this->assertNotNull($returned->returned_at);
        $this->assertNull($returned->due_at);
        $this->assertDatabaseHas('vn_packages', ['id' => 1, 'inspection_status' => 'pending', 'delivery_status' => 'returned']);
        $this->assertDatabaseHas('payment_vouchers', ['id' => 1, 'status' => 'partial_paid']);
        $this->assertSame([], $this->eligible());
    }

    private function eligible(): array
    {
        $packages = VnPackage::query();
        app(DispatchEligibilityService::class)->constrain($packages, settledVoucherRequired: true);

        return $packages->orderBy('id')->pluck('id')->all();
    }

    private function service(): PaymentCollectionService
    {
        return app(PaymentCollectionService::class);
    }

    private function voucher(int $id, string $method = 'delivery'): void
    {
        DB::table('payment_vouchers')->insert([
            'id' => $id, 'customer_id' => 1, 'voucher_type' => 'order_payment', 'voucher_code' => 'PT'.$id,
            'status' => 'partial_paid',
            'paid_amount' => 10000, 'total_amount' => 70000,
        ]);
        DB::table('payment_voucher_items')->insert(['payment_voucher_id' => $id, 'item_type' => PaymentVoucherItem::TYPE_DEPOSIT_APPLIED, 'amount' => -20000]);
        DB::table('vn_packages')->insert([
            'id' => $id, 'payment_voucher_id' => $id, 'received_at' => now(), 'inspection_status' => 'inspected',
            'delivery_status' => 'waiting_payment', 'payment_status' => 'unpaid',
        ]);
        DB::table('delivery_requests')->insert([
            'id' => $id, 'payment_voucher_id' => $id, 'delivery_method' => $method, 'preferred_carrier' => 'GHN', 'status' => 'awaiting_payment',
        ]);
        DB::table('delivery_addresses')->insert(['delivery_request_id' => $id, 'district_code' => '1', 'ward_code' => 'W1', 'receiver_phone' => '0900000000']);
    }

    private function configureVipCod(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE vip_tiers (id INTEGER PRIMARY KEY, code TEXT, name TEXT, is_active INTEGER);
            INSERT INTO vip_tiers VALUES (1,'bronze','Bronze',1),(2,'silver','Silver',1),(3,'gold','Gold',1),(4,'platinum','Platinum',1);
            ALTER TABLE customers ADD COLUMN vip_tier_id INTEGER;
            UPDATE customers SET vip_tier_id=1;
            CREATE TABLE customer_accounts (id INTEGER PRIMARY KEY, customer_id INTEGER, status TEXT, phone_verified_at TEXT);
            INSERT INTO customer_accounts VALUES (1,1,'active','2025-01-01 00:00:00');
            CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, deposit_amount_vnd INTEGER, deposit_paid_amount_vnd INTEGER, deposit_remaining_amount_vnd INTEGER);
            CREATE TABLE order_deposit_policy_snapshots (id INTEGER PRIMARY KEY, order_id INTEGER);
            ALTER TABLE payment_vouchers ADD COLUMN order_id INTEGER;
            CREATE TABLE ghn_staging_dispatches (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, state TEXT);
            CREATE TABLE payment_transactions (id INTEGER PRIMARY KEY, transaction_code TEXT, payment_voucher_id INTEGER,
                amount NUMERIC, payment_method TEXT, bank_name TEXT, bank_transaction_code TEXT, received_at TEXT, confirmed_by INTEGER,
                confirmation_source TEXT, provider TEXT, provider_transaction_id TEXT, verification_details TEXT, status TEXT, note TEXT,
                created_at TEXT, updated_at TEXT);
            CREATE TABLE payment_voucher_packages (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER, order_id INTEGER);
            CREATE TABLE shipments (id INTEGER PRIMARY KEY, delivery_request_id INTEGER, deleted_at TEXT);
            CREATE TABLE invoices (id INTEGER PRIMARY KEY, payment_voucher_id INTEGER);
            ALTER TABLE audit_logs ADD COLUMN ip TEXT;
            ALTER TABLE audit_logs ADD COLUMN user_agent TEXT;
            SQL);
        (require database_path('migrations/2026_11_29_000063_add_vip_cod_policy.php'))->up();
        $this->assertSame(4, DB::table('vip_tiers')->where('cod_enabled', false)->count());
        DB::table('vip_tiers')->update(['cod_enabled' => true, 'cod_effective_at' => now()->subDay()]);
        DB::table('customer_collection_policies')->insert(['customer_id' => 1, 'cod_allowed' => true]);
        config([
            'payment_collection.cod' => true, 'payment_collection.cod_limit_vnd' => 50_000_000,
            'payment_collection.vip_cod' => true, 'payment_collection.vip_cod_staging_limit_vnd' => 50_000_000,
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_create_order_enabled' => true,
        ]);
    }

    private function codVoucher(int $id, int $remaining): void
    {
        $this->voucher($id);
        DB::table('orders')->insert(['id' => $id, 'customer_id' => 1, 'deposit_amount_vnd' => 20_000,
            'deposit_paid_amount_vnd' => 20_000, 'deposit_remaining_amount_vnd' => 0]);
        DB::table('payment_voucher_packages')->insert(['payment_voucher_id' => $id, 'order_id' => $id]);
        DB::table('payment_vouchers')->where('id', $id)->update(['total_amount' => $remaining + 10_000]);
        DB::table('delivery_requests')->where('id', $id)->update(['checkout_selection' => json_encode(['collection_method' => 'cod'])]);
    }
}
