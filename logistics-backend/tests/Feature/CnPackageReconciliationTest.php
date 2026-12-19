<?php

namespace Tests\Feature;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\GraphQL\Resolvers\CnExpectedInboundResolver;
use App\GraphQL\Resolvers\CnPackageResolver;
use App\GraphQL\Resolvers\CnTrackingPurchaseLinkResolver;
use App\GraphQL\Resolvers\OrderResolver;
use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Nuwave\Lighthouse\Schema\Types\Scalars\DateTime;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CnPackageReconciliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        foreach ([
            'roles' => 'id INTEGER PRIMARY KEY, permissions TEXT',
            'users' => 'id INTEGER PRIMARY KEY, role_id INTEGER, name TEXT, status TEXT, department TEXT',
            'customers' => 'id INTEGER PRIMARY KEY, name TEXT, code TEXT',
            'orders' => 'id INTEGER PRIMARY KEY, customer_id INTEGER, order_code TEXT, status TEXT, updated_at TEXT',
            'order_items' => 'id INTEGER PRIMARY KEY, order_id INTEGER, quantity INTEGER, price_cny DECIMAL(8, 2), product_name TEXT',
            'order_trackings' => 'id INTEGER PRIMARY KEY, order_id INTEGER, tracking_number TEXT UNIQUE, declared_value REAL, status TEXT, carrier TEXT, dispatched_at TEXT, note TEXT, created_at TEXT, updated_at TEXT',
            'order_tracking_items' => 'id INTEGER PRIMARY KEY, order_tracking_id INTEGER, order_item_id INTEGER, quantity INTEGER, created_at TEXT, updated_at TEXT',
            'taobao_purchase_orders' => 'id INTEGER PRIMARY KEY, order_id INTEGER, external_order_code TEXT, shop_name TEXT, shop_id TEXT, status TEXT',
            'taobao_purchase_order_trackings' => 'taobao_purchase_order_id INTEGER, order_tracking_id INTEGER, linked_by INTEGER, created_at TEXT, updated_at TEXT',
            'taobao_purchase_order_items' => 'id INTEGER PRIMARY KEY, taobao_purchase_order_id INTEGER, order_item_id INTEGER, quantity INTEGER',
            'cn_warehouses' => 'id INTEGER PRIMARY KEY, name TEXT, status TEXT, code TEXT',
            'cn_packages' => 'id INTEGER PRIMARY KEY, warehouse_id INTEGER, receiver_user_id INTEGER, receiver_name TEXT, created_by INTEGER, tracking_number TEXT UNIQUE, order_id INTEGER, order_tracking_id INTEGER, declared_value REAL, weight REAL, actual_length REAL, actual_width REAL, actual_height REAL, volume REAL, volumetric_weight REAL, chargeable_weight REAL, carrier TEXT, package_condition TEXT, status TEXT, note TEXT, received_at TEXT, created_at TEXT, updated_at TEXT',
            'cn_package_items' => 'id INTEGER PRIMARY KEY, cn_package_id INTEGER, order_item_id INTEGER, quantity INTEGER, created_at TEXT, updated_at TEXT',
            'cn_batch_packages' => 'id INTEGER PRIMARY KEY, cn_package_id INTEGER UNIQUE, cn_batch_id INTEGER, created_at TEXT, updated_at TEXT',
            'cn_batches' => 'id INTEGER PRIMARY KEY, warehouse_id INTEGER, batch_code TEXT, destination_warehouse_name TEXT, journey_status TEXT, journey_required INTEGER DEFAULT 0, tax_confirmation_required INTEGER DEFAULT 0, status TEXT, shipping_type TEXT, expected_arrival_at TEXT, note TEXT, total_packages INTEGER, total_weight REAL, created_at TEXT, updated_at TEXT',
            'vn_warehouses' => 'id INTEGER PRIMARY KEY, code TEXT, name TEXT, address TEXT',
            'vn_packages' => 'id INTEGER PRIMARY KEY, cn_package_id INTEGER',
            'audit_logs' => 'id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, before_data TEXT, after_data TEXT, ip TEXT, user_agent TEXT, created_at TEXT',
        ] as $table => $definition) {
            DB::statement("CREATE TABLE {$table} ({$definition})");
        }

        // Preserve uniqueness with an explicit SQLite index: Laravel 12's table
        // rebuild must not try to recreate a reserved sqlite_autoindex name.
        DB::statement('CREATE UNIQUE INDEX cn_batches_batch_code_unique ON cn_batches (batch_code)');

        DB::table('roles')->insert(['id' => 1, 'permissions' => '["all"]']);
        DB::table('users')->insert([
            ['id' => 1, 'role_id' => 1, 'name' => 'Input operator', 'status' => 'active', 'department' => 'china_warehouse'],
            ['id' => 2, 'role_id' => 1, 'name' => 'Actual receiver', 'status' => 'active', 'department' => 'china_warehouse'],
        ]);
        $this->actingAs(User::query()->findOrFail(1));
        DB::table('cn_warehouses')->insert(['id' => 7, 'name' => 'CN test', 'status' => 'active']);
        DB::table('customers')->insert(['id' => 1, 'name' => 'Fixture buyer', 'code' => 'BUYER']);
        DB::table('orders')->insert(['id' => 5, 'customer_id' => 1, 'order_code' => 'REQ-FIXTURE', 'status' => 'waiting_cn_warehouse']);
        DB::table('order_trackings')->insert([
            ['id' => 1, 'order_id' => 5, 'tracking_number' => 'YT-EXPECTED', 'status' => 'pending'],
            ['id' => 2, 'order_id' => 5, 'tracking_number' => 'YT-CORRECT', 'status' => 'pending'],
        ]);
        DB::table('taobao_purchase_orders')->insert([
            ['id' => 1, 'order_id' => 5, 'external_order_code' => 'TB-FIXTURE', 'shop_name' => 'Fixture shop'],
            ['id' => 2, 'order_id' => 5, 'external_order_code' => 'TB-SECOND', 'shop_name' => 'Second shop'],
        ]);
        DB::table('taobao_purchase_order_trackings')->insert([
            ['taobao_purchase_order_id' => 1, 'order_tracking_id' => 1],
            ['taobao_purchase_order_id' => 2, 'order_tracking_id' => 1],
            ['taobao_purchase_order_id' => 2, 'order_tracking_id' => 2],
        ]);
    }

    public function test_batch_destination_catalog_and_atomic_membership(): void
    {
        DB::table('vn_warehouses')->insert(['id' => 1, 'code' => 'VN-FIX', 'name' => 'Fixture destination']);
        DB::table('cn_batches')->insert(['id' => 10, 'warehouse_id' => 7, 'batch_code' => 'LEGACY',
            'destination_warehouse_name' => 'Historic warehouse', 'status' => 'pending', 'note' => 'retain legacy']);
        $migration = require database_path('migrations/2026_11_28_000058_add_cn_batch_destination_warehouse.php');
        $migration->up();
        DB::table('vn_warehouses')->insert(['id' => 2, 'code' => 'OFF', 'name' => 'Inactive warehouse', 'status' => 'inactive']);
        DB::table('cn_warehouses')->where('id', 7)->update(['code' => 'QC']);
        DB::table('cn_packages')->insert([
            ['id' => 1, 'warehouse_id' => 7, 'tracking_number' => 'A', 'weight' => 4.25, 'status' => 'matched', 'received_at' => now()],
            ['id' => 2, 'warehouse_id' => 7, 'tracking_number' => 'B', 'weight' => 2.5, 'status' => 'matched', 'received_at' => now()],
        ]);
        DB::table('cn_package_items')->insert([
            ['cn_package_id' => 1, 'quantity' => 1], ['cn_package_id' => 2, 'quantity' => 1],
        ]);
        $resolver = app(CnBatchResolver::class);
        $catalog = $resolver->receivingOptions(null, ['warehouse_id' => 7]);
        $this->assertEquals([1], $catalog['destinations']->pluck('id')->all());
        $this->assertEquals('Historic warehouse', $resolver->show(null, ['id' => 10])->destination_warehouse_name);
        $this->assertNull($resolver->show(null, ['id' => 10])->destination_warehouse_id);
        foreach ([999, 2] as $destination) {
            try {
                $resolver->addPackages(null, ['input' => ['cn_package_ids' => [1], 'destination_warehouse_id' => $destination]]);
                $this->fail('Destination must exist and be active.');
            } catch (CnPackageInputException $error) {
                $this->assertSame('destination_warehouse_id', $error->field);
            }
        }
        $this->assertDatabaseCount('cn_batches', 1);
        $batch = $resolver->addPackages(null, ['input' => ['cn_package_ids' => [1], 'destination_warehouse_id' => 1,
            'shipping_type' => 'fast', 'expected_arrival_at' => '2027-01-12 00:00:00', 'note' => 'original note']]);
        $this->assertSame('pending', $batch->status);
        $this->assertSame($catalog['preview_code'], $batch->batch_code);
        $this->assertEquals(1, $batch->destination_warehouse_id);
        $this->assertSame('Fixture destination', $batch->destinationWarehouse->name);
        $this->assertSame('2027-01-12', $batch->expected_arrival_at->toDateString());
        $updated = $resolver->addPackages(null, ['input' => ['cn_package_ids' => [2], 'cn_batch_id' => $batch->id,
            'destination_warehouse_id' => 2, 'note' => 'must not replace original']]);
        $this->assertEquals(1, $updated->destination_warehouse_id);
        $this->assertEquals(2, $updated->total_packages);
        $this->assertEquals(6.75, $updated->total_weight);
        $this->assertSame('original note', $updated->note);
        $this->assertDatabaseCount('cn_batch_packages', 2);
        Sanctum::actingAs(User::query()->findOrFail(1), ['*'], 'api');
        $this->postJson('/graphql', ['query' => '{ cnBatchesForPackages(warehouse_id: "7", search: "original", first: 1) {
            data { batch_code destination_warehouse { name } } paginatorInfo { total } } }'])
            ->assertOk()->assertJsonPath('data.cnBatchesForPackages.paginatorInfo.total', 1)
            ->assertJsonPath('data.cnBatchesForPackages.data.0.destination_warehouse.name', 'Fixture destination');
        $this->expectExceptionMessage('Một hoặc nhiều kiện đã thuộc lô hoặc đã nhập kho Việt Nam.');
        $resolver->addPackages(null, ['input' => ['cn_package_ids' => [1], 'destination_warehouse_id' => 1]]);
    }

    public function test_batch_write_rechecks_eligibility_and_rolls_back_the_whole_batch(): void
    {
        $migration = require database_path('migrations/2026_11_28_000058_add_cn_batch_destination_warehouse.php');
        $migration->up();
        DB::table('vn_warehouses')->insert(['id' => 1, 'code' => 'VN-FIX', 'name' => 'Fixture destination']);
        DB::table('cn_warehouses')->where('id', 7)->update(['code' => 'QC']);
        DB::table('cn_packages')->insert([
            ['id' => 1, 'warehouse_id' => 7, 'tracking_number' => 'A', 'weight' => 1, 'status' => 'matched', 'received_at' => now()],
            ['id' => 2, 'warehouse_id' => 7, 'tracking_number' => 'B', 'weight' => 1, 'status' => 'matched', 'received_at' => now()],
            ['id' => 3, 'warehouse_id' => 8, 'tracking_number' => 'C', 'weight' => 1, 'status' => 'matched', 'received_at' => now()],
            ['id' => 4, 'warehouse_id' => 7, 'tracking_number' => 'D', 'weight' => 1, 'status' => 'matched', 'received_at' => now()],
        ]);
        DB::table('cn_package_items')->insert([
            ['cn_package_id' => 1, 'quantity' => 1], ['cn_package_id' => 2, 'quantity' => 1], ['cn_package_id' => 3, 'quantity' => 1],
        ]);
        DB::table('cn_batches')->insert([
            ['id' => 10, 'warehouse_id' => 7, 'batch_code' => 'LOCKED', 'status' => 'exporting'],
            ['id' => 11, 'warehouse_id' => 8, 'batch_code' => 'OTHER', 'status' => 'pending'],
        ]);
        $resolver = app(CnBatchResolver::class);
        $this->assertSame(['LOCKED'], $resolver->listForPackages(null, ['warehouse_id' => 7, 'status' => 'all'])->pluck('batch_code')->all());
        $this->assertEmpty($resolver->listForPackages(null, ['warehouse_id' => 7])->get());
        foreach ([
            [['cn_package_ids' => [1, 3]], 'cùng một kho'],
            [['cn_package_ids' => [4]], 'xác nhận sản phẩm'],
            [['cn_package_ids' => [1], 'cn_batch_id' => 10], 'không còn nhận'],
            [['cn_package_ids' => [1], 'cn_batch_id' => 11], 'kho Trung Quốc khác'],
        ] as [$input, $message]) {
            try {
                $resolver->addPackages(null, ['input' => $input]);
                $this->fail('Ineligible batch selection should fail.');
            } catch (CnPackageInputException $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
        DB::unprepared("CREATE TRIGGER reject_second_package BEFORE INSERT ON cn_batch_packages WHEN NEW.cn_package_id=2 BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try {
            $resolver->addPackages(null, ['input' => ['cn_package_ids' => [1, 2], 'destination_warehouse_id' => 1]]);
            $this->fail('Expected second attachment to fail.');
        } catch (QueryException) {
            $this->assertDatabaseCount('cn_batch_packages', 0);
            $this->assertDatabaseCount('cn_batches', 2);
        }
    }

    public function test_dispatch_revalidates_review_and_records_only_one_handover(): void
    {
        (require database_path('migrations/2026_11_28_000058_add_cn_batch_destination_warehouse.php'))->up();
        (require database_path('migrations/2026_11_28_000059_add_cn_batch_dispatch_progress.php'))->up();
        foreach (['departed_at', 'handed_over_at', 'handed_over_by', 'packaging_type', 'transport_container_count',
            'actual_batch_weight', 'package_material_weight', 'actual_length', 'actual_width', 'actual_height',
            'actual_volume', 'carrier_name', 'transport_code', 'route_name', 'vehicle_plate', 'driver_name',
            'driver_phone', 'freight_cost', 'dispatch_snapshot', 'dispatch_note'] as $column) {
            DB::statement("ALTER TABLE cn_batches ADD COLUMN {$column} TEXT");
        }
        DB::table('vn_warehouses')->insert(['id' => 1, 'code' => 'VN', 'name' => 'Kho Việt Nam']);
        DB::table('cn_batches')->insert(['id' => 10, 'warehouse_id' => 7, 'batch_code' => 'DISPATCH', 'status' => 'pending']);
        DB::table('cn_batches')->insert(['id' => 11, 'warehouse_id' => 8, 'batch_code' => 'OTHER', 'status' => 'pending']);
        DB::table('cn_packages')->insert(['id' => 7, 'warehouse_id' => 7, 'tracking_number' => 'READY', 'weight' => 2,
            'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10,
            'status' => 'matched', 'received_at' => now(), 'package_condition' => 'other']);
        DB::table('cn_package_items')->insert(['cn_package_id' => 7, 'quantity' => 1]);
        DB::table('cn_batch_packages')->insert(['cn_batch_id' => 10, 'cn_package_id' => 7]);
        config(['cn_warehouse.batch_warehouse_assignments' => [1 => [7]]]);
        $resolver = app(CnBatchResolver::class);
        $this->assertSame(['DISPATCH'], $resolver->list()->pluck('batch_code')->all());
        $review = $resolver->dispatchReview(null, ['id' => 10]);
        $this->assertSame([], $review['packages'][0]['issues']);
        $this->assertNotEmpty($review['packages'][0]['warnings']);
        $this->assertFalse($review['destination_ready']);
        $this->assertNull($review['progress']);
        $saveInput = [
            'expected_revision' => 0, 'review_version' => $review['version'], 'reviewed_package_ids' => [7],
            'review_checks' => ['reviewedList', 'reviewedIssues', 'reviewedRoute'], 'step' => 1, 'complete' => true,
            'fields' => ['destination_warehouse_id' => 1, 'shipping_type' => 'normal', 'packaging_type' => 'bag'],
        ];
        $save = fn (array $override = []) => $resolver->saveDispatchProgress(null, [
            'id' => 10, 'input' => array_replace($saveInput, $override),
        ]);
        $assertRejected = function (callable $action, string $expected): void {
            try {
                $action();
                $this->fail('The operation should be rejected.');
            } catch (CnPackageInputException $failure) {
                $this->assertStringContainsString($expected, $failure->getMessage());
            }
        };
        $assertRejected(fn () => $save(['step' => 2]), 'hoàn thành lại bước trước');
        $first = $save();
        $this->assertSame(1, $first['completed_through']);
        $this->assertSame('1', $first['saved_by']);
        $assertRejected(fn () => $save(), 'người khác cập nhật');

        DB::table('roles')->insert(['id' => 2, 'permissions' => '["cn_batches.read","cn_batches.update"]']);
        DB::table('users')->where('id', 2)->update(['role_id' => 2]);
        config(['cn_warehouse.batch_warehouse_assignments' => [1 => [7], 2 => [7]]]);
        Sanctum::actingAs(User::query()->findOrFail(2), ['*'], 'api');
        $this->assertSame(1, $resolver->dispatchReview(null, ['id' => 10])['progress']['completed_through']);
        $packing = $saveInput['fields'] + ['transport_container_count' => 1, 'actual_batch_weight' => 2,
            'actual_length' => 25, 'actual_width' => 25, 'actual_height' => 25];
        $this->postJson('/graphql', [
            'query' => 'mutation($input: SaveCnBatchDispatchProgressInput!) { saveCnBatchDispatchProgress(id: "10", input: $input) { revision completed_through saved_by } }',
            'variables' => ['input' => array_replace($saveInput, ['step' => 2, 'expected_revision' => 1, 'fields' => $packing])],
        ])->assertOk()->assertJsonPath('data.saveCnBatchDispatchProgress.revision', 2)
            ->assertJsonPath('data.saveCnBatchDispatchProgress.completed_through', 2)
            ->assertJsonPath('data.saveCnBatchDispatchProgress.saved_by', '2');
        $draftFields = $packing + ['route_name' => 'Fixture route', 'dispatch_note' => 'Retain draft', 'departed_at' => now()->utc()->subMinute()->toDateTimeString()];
        $draft = $save(['step' => 3, 'complete' => false, 'expected_revision' => 2, 'fields' => $draftFields]);
        $this->assertSame(2, $draft['completed_through']);
        $this->assertSame(3, $draft['last_step']);
        $this->assertDatabaseHas('cn_batches', ['id' => 10, 'status' => 'pending', 'departed_at' => null,
            'handed_over_at' => null, 'actual_batch_weight' => null, 'destination_warehouse_id' => null]);
        $this->postJson('/graphql', [
            'query' => '{ cnBatchDispatchReview(id: "10") { progress { revision completed_through review_checks fields { route_name departed_at } } } }',
        ])->assertOk()->assertJsonPath('data.cnBatchDispatchReview.progress.revision', 3)
            ->assertJsonPath('data.cnBatchDispatchReview.progress.completed_through', 2)
            ->assertJsonPath('data.cnBatchDispatchReview.progress.fields.route_name', 'Fixture route')
            ->assertJsonPath('data.cnBatchDispatchReview.progress.fields.departed_at', $draftFields['departed_at']);
        $this->postJson('/graphql', [
            'query' => 'mutation { dispatchCnBatch(id: "10", input: {progress_revision: 3}) { status } }',
        ])->assertOk()->assertJsonPath('errors.0.message', 'Bạn không có quyền thực hiện thao tác này.');

        Sanctum::actingAs(User::query()->findOrFail(1), ['*'], 'api');
        $assertRejected(fn () => $resolver->dispatch(null, ['id' => 11, 'input' => ['progress_revision' => 3]]), 'không có quyền');
        $assertRejected(fn () => $resolver->dispatch(null, ['id' => 10, 'input' => ['progress_revision' => 3]]), 'hoàn thành ba bước');
        DB::table('cn_package_items')->where('cn_package_id', 7)->update(['quantity' => 2]);
        $stale = $resolver->dispatchReview(null, ['id' => 10])['progress'];
        $this->assertTrue($stale['needs_review']);
        $this->assertSame(0, $stale['completed_through']);
        $this->assertSame([], $stale['review_checks']);
        $this->assertSame('Retain draft', $stale['fields']['dispatch_note']);
        $assertRejected(fn () => $save(['expected_revision' => 3]), 'Dữ liệu lô đã thay đổi');
        $fresh = $resolver->dispatchReview(null, ['id' => 10])['version'];
        $assertRejected(fn () => $save(['expected_revision' => 3, 'review_version' => $fresh, 'step' => 2,
            'fields' => $draftFields]), 'hoàn thành lại bước trước');
        $rechecked = $save(['expected_revision' => 3, 'review_version' => $fresh, 'fields' => $draftFields]);
        $this->assertSame(1, $rechecked['completed_through']);
        $repacked = $save(['expected_revision' => $rechecked['revision'], 'review_version' => $fresh,
            'step' => 2, 'fields' => $draftFields]);
        $this->assertSame(2, $repacked['completed_through']);

        $transport = $draftFields + ['carrier_name' => 'Fixture carrier',
            'expected_arrival_at' => now()->utc()->addDays(3)->toDateTimeString()];
        $ready = $save(['step' => 3, 'expected_revision' => $repacked['revision'], 'review_version' => $fresh, 'fields' => $transport]);
        $this->assertSame(3, $ready['completed_through']);
        $assertRejected(fn () => $resolver->dispatch(null, ['id' => 10, 'input' => ['progress_revision' => 3]]), 'tiến độ mới nhất');
        $input = ['progress_revision' => $ready['revision']];
        $this->assertDatabaseCount('audit_logs', 6);
        DB::table('cn_package_items')->where('cn_package_id', 7)->update(['quantity' => 3]);
        $assertRejected(fn () => $resolver->dispatch(null, ['id' => 10, 'input' => $input]), 'Dữ liệu lô đã thay đổi');
        DB::table('cn_package_items')->where('cn_package_id', 7)->update(['quantity' => 2]);
        DB::unprepared("CREATE TRIGGER reject_dispatch_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $resolver->dispatch(null, ['id' => 10, 'input' => $input]);
            $this->fail('A failed audit must roll back the handover.');
        } catch (QueryException) {
            $this->assertDatabaseHas('cn_batches', ['id' => 10, 'status' => 'pending', 'handed_over_at' => null]);
            $this->assertDatabaseCount('audit_logs', 6);
        }
        DB::statement('DROP TRIGGER reject_dispatch_audit');
        $saved = $resolver->dispatch(null, ['id' => 10, 'input' => $input]);
        $this->assertSame('exporting', $saved->status);
        $this->assertEquals(1, $saved->handed_over_by);
        $this->assertNotNull($saved->handed_over_at);
        $this->assertSame(['7'], $saved->dispatch_snapshot['item_reviewed_package_ids']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => 1, 'action' => 'cn_batch_dispatched', 'entity_id' => 10]);
        $assertRejected(fn () => $save(['expected_revision' => $ready['revision']]), 'Chỉ lô chờ xuất kho');
        $this->assertSame($ready['revision'], $resolver->dispatchReview(null, ['id' => 10])['progress']['revision']);
        $this->assertDatabaseCount('vn_packages', 0);
        $this->assertDatabaseCount('cn_batch_packages', 1);
        $this->expectExceptionMessage('Chỉ lô đang chờ xuất kho');
        $resolver->dispatch(null, ['id' => 10, 'input' => $input]);
    }

    public function test_expected_receipt_disappears_and_second_operator_sees_existing_package(): void
    {
        $expected = app(CnExpectedInboundResolver::class);
        $this->assertCount(2, $expected->list(null, [])['data']);
        $resolver = app(CnPackageResolver::class);
        $input = $this->receipt(' yt-expected ') + ['expected_tracking_id' => '1', 'expected_order_id' => '5'];
        $package = $resolver->create(null, ['input' => $input]);
        $this->assertSame('matched', $package->status);
        $this->assertEquals(1, $package->created_by);
        $this->assertEquals(1, $package->receiver_user_id);
        $this->assertSame('Input operator', $package->receiver_name);
        $this->assertEmpty($package->packageItems);
        $this->assertNull($package->currentBatchPackage);
        $this->assertSame(['YT-CORRECT'], array_column($expected->list(null, [])['data'], 'tracking_number'));
        $this->assertEquals($package->id, $resolver->trackingInputValidation(null, ['tracking_number' => 'YT-EXPECTED'])['existing_package_id']);
        $this->expectExceptionMessage('Mã vận đơn đã tồn tại trong kho Trung Quốc.');
        $resolver->create(null, ['input' => $input]);
    }

    public function test_create_graphql_distinguishes_tracking_preview_validation_and_committed_receipt(): void
    {
        Sanctum::actingAs(User::query()->findOrFail(1), ['*'], 'api');
        $this->postJson('/graphql', [
            'query' => '{ cnPackageTrackingValidation(tracking_number: "YT-EXPECTED") { valid matched existing_package_id } }',
        ])->assertOk()
            ->assertJsonPath('data.cnPackageTrackingValidation.valid', true)
            ->assertJsonPath('data.cnPackageTrackingValidation.matched', true)
            ->assertJsonPath('data.cnPackageTrackingValidation.existing_package_id', null);
        $this->assertDatabaseCount('cn_packages', 0);

        $mutation = 'mutation ReceiveCnPackage($input: CreateCnPackageInput!) { createCnPackage(input: $input) { id } }';
        $input = $this->receipt('YT-EXPECTED') + ['status' => 'matched'];
        unset($input['receiver_user_id']);
        $submit = fn (array $values) => $this->postJson('/graphql', ['query' => $mutation, 'variables' => ['input' => $values]]);
        $submit(array_replace($input, ['weight' => 0]))->assertOk()
            ->assertJsonPath('data.createCnPackage', null)
            ->assertJsonPath('errors.0.extensions.status', 422)
            ->assertJsonPath('errors.0.extensions.field', 'weight');
        $this->assertDatabaseCount('cn_packages', 0);

        $created = $submit($input)->assertOk()->assertJsonMissingPath('errors')->json('data.createCnPackage.id');
        $this->assertNotEmpty($created);
        $this->assertDatabaseHas('cn_packages', ['id' => $created, 'receiver_user_id' => 1, 'created_by' => 1]);
        $submit($input)->assertOk()
            ->assertJsonPath('data.createCnPackage', null)
            ->assertJsonPath('errors.0.extensions.code', 'CN_PACKAGE_DUPLICATE_TRACKING')
            ->assertJsonPath('errors.0.extensions.status', 409);
        $this->assertDatabaseCount('cn_packages', 1);
    }

    public function test_receipt_checks_actor_permission_and_warehouse_scope(): void
    {
        $resolver = app(CnPackageResolver::class);
        DB::table('roles')->insert(['id' => 2, 'permissions' => '[]']);
        DB::table('users')->where('id', 2)->update(['role_id' => 2]);
        $this->actingAs(User::findOrFail(2));

        foreach ([
            [2, [], 'Tài khoản hiện tại không có quyền nhập kiện tại kho Trung Quốc.'],
            [1, [1 => [8]], 'Bạn không được phân công kho này.'],
        ] as [$actorId, $assignments, $message]) {
            $this->actingAs(User::findOrFail($actorId));
            config(['cn_warehouse.batch_warehouse_assignments' => $assignments]);
            try {
                $resolver->create(null, ['input' => $this->receipt('YT-EXPECTED')]);
                self::fail('The receipt should be forbidden.');
            } catch (HttpException $exception) {
                self::assertSame(403, $exception->getStatusCode());
                self::assertSame($message, $exception->getMessage());
            }
            $this->assertDatabaseCount('cn_packages', 0);
        }

        config(['cn_warehouse.batch_warehouse_assignments' => [1 => [7]]]);
        DB::table('users')->where('id', 1)->update(['department' => 'operations']);
        $this->actingAs(User::findOrFail(1));
        $received = $resolver->create(null, ['input' => $this->receipt('YT-EXPECTED')]);
        self::assertEquals(1, $received->receiver_user_id);
        self::assertEquals(1, $received->created_by);
    }

    public function test_edit_preserves_historical_receiver_even_when_client_sends_another_receiver(): void
    {
        $resolver = app(CnPackageResolver::class);
        $package = $resolver->create(null, ['input' => $this->receipt('YT-EXPECTED')]);
        DB::table('cn_packages')->where('id', $package->id)->update([
            'receiver_name' => 'Historical snapshot',
            'receiver_user_id' => null,
        ]);
        $this->actingAs(User::findOrFail(2));

        $updated = $resolver->update(null, ['id' => $package->id, 'input' => [
            'receiver_user_id' => 2,
            'receiver_name' => 'Replacement name',
            'note' => 'Updated receiving note',
        ]]);

        self::assertSame('Updated receiving note', $updated->note);
        self::assertSame('Historical snapshot', $updated->receiver_name);
        self::assertNull($updated->receiver_user_id);
        self::assertEquals(1, $updated->created_by);
    }

    public function test_create_compares_receipt_instants_in_utc_across_local_midnight(): void
    {
        $resolver = app(CnPackageResolver::class);
        $scalar = new DateTime;
        try {
            Carbon::setTestNow(Carbon::parse('2026-11-27 23:30:00', 'Asia/Ho_Chi_Minh'));
            $package = $resolver->create(null, ['input' => array_replace($this->receipt('YT-EXPECTED'), [
                'received_at' => $scalar->parseValue('2026-11-27 16:29:00'),
            ])]);
            $this->assertSame('2026-11-27 16:29:00', $scalar->serialize($package->received_at));

            Carbon::setTestNow(Carbon::parse('2026-11-28 00:00:00', 'Asia/Shanghai'));
            foreach (['2026-11-27 15:59:59', '2026-11-27 16:00:00'] as $index => $receivedAt) {
                $package = $resolver->create(null, ['input' => array_replace($this->receipt("YT-MIDNIGHT-{$index}"), [
                    'received_at' => $scalar->parseValue($receivedAt),
                    'note' => 'Fixture handover',
                ])]);
                $this->assertSame($receivedAt, $scalar->serialize($package->received_at));
            }
            try {
                $resolver->create(null, ['input' => array_replace($this->receipt('YT-CORRECT'), [
                    'received_at' => $scalar->parseValue('2026-11-27 16:00:01'),
                ])]);
                $this->fail('A receipt one second in the future must be rejected.');
            } catch (CnPackageInputException $exception) {
                $this->assertSame('received_at', $exception->field);
                $this->assertSame('Thời gian nhận hàng không được ở tương lai.', $exception->getMessage());
            }
            $this->assertDatabaseCount('cn_packages', 3);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_unmatched_package_is_audited_and_reconciled_using_verified_tracking_only(): void
    {
        $resolver = app(CnPackageResolver::class);
        $package = $resolver->create(null, ['input' => $this->receipt('YT-TYPO') + ['note' => 'Handover record']]);
        $this->assertSame('unmatched', $package->status);
        $this->assertNull($package->order_id);
        $this->assertSame('REQ-FIXTURE', $resolver->reconciliationOrders(null, ['search' => 'TB-FIXTURE'])[0]['order_code']);
        $package = $resolver->update(null, ['id' => $package->id, 'input' => ['reconciliation' => [
            'original_tracking_number' => 'YT-TYPO', 'original_note' => 'Handover record',
            'verified_tracking_number' => 'YT-CORRECT', 'reason' => 'Compared original label',
        ]]]);
        $this->assertSame('matched', $package->status);
        $this->assertEquals(2, $package->order_tracking_id);
        $this->assertEmpty($package->packageItems);
        $audit = AuditLog::query()->sole();
        $this->assertEquals(1, $audit->user_id);
        $this->assertSame('YT-TYPO', $audit->before_data['tracking_number']);
        $this->assertSame('YT-CORRECT', $audit->after_data['tracking_number']);
        $this->assertSame('Compared original label', $audit->after_data['reason']);
    }

    public function test_failed_audit_rolls_back_the_code_and_order_link(): void
    {
        $resolver = app(CnPackageResolver::class);
        $package = $resolver->create(null, ['input' => $this->receipt('YT-TYPO') + ['note' => 'Evidence']]);
        DB::unprepared("CREATE TRIGGER reject_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $resolver->update(null, ['id' => $package->id, 'input' => ['reconciliation' => [
                'original_tracking_number' => 'YT-TYPO', 'original_note' => 'Evidence',
                'verified_tracking_number' => 'YT-CORRECT', 'reason' => 'Verified label',
            ]]]);
            $this->fail('Expected the audit insert to fail.');
        } catch (QueryException) {
            $current = CnPackage::query()->findOrFail($package->id);
            $this->assertSame('YT-TYPO', $current->tracking_number);
            $this->assertNull($current->order_id);
            $this->assertSame('unmatched', $current->status);
        }
    }

    public function test_unknown_tracking_requires_handover_note(): void
    {
        $this->expectException(CnPackageInputException::class);
        app(CnPackageResolver::class)->create(null, ['input' => $this->receipt('YT-UNKNOWN')]);
    }

    public function test_unmatched_with_batch_allows_notes_but_rejects_code_change(): void
    {
        $resolver = app(CnPackageResolver::class);
        $package = $resolver->create(null, ['input' => $this->receipt('YT-TYPO') + ['note' => 'Evidence']]);
        DB::table('cn_batches')->insert(['id' => 2, 'warehouse_id' => 7]);
        DB::table('cn_batch_packages')->insert(['cn_package_id' => $package->id, 'cn_batch_id' => 2]);
        $update = [
            'original_tracking_number' => 'YT-TYPO', 'original_note' => 'Evidence',
            'reason' => 'Supplier cannot verify', 'note' => 'Awaiting confirmation',
        ];
        $saved = $resolver->update(null, ['id' => $package->id, 'input' => ['reconciliation' => $update]]);
        $this->assertSame('unmatched', $saved->status);
        $this->assertSame('Awaiting confirmation', $saved->note);
        $this->expectException(CnPackageInputException::class);
        $resolver->update(null, ['id' => $package->id, 'input' => [
            'reconciliation' => array_replace($update, ['original_note' => $saved->note, 'verified_tracking_number' => 'YT-CORRECT']),
        ]]);
    }

    public function test_stale_expected_link_is_not_received(): void
    {
        $this->expectExceptionMessage('Tracking dự kiến đã thay đổi.');
        app(CnPackageResolver::class)->create(null, ['input' => $this->receipt('YT-EXPECTED') + ['expected_tracking_id' => 2]]);
    }

    public function test_inspection_splits_one_sku_across_packages_and_records_excess_as_exception(): void
    {
        DB::table('order_items')->insert(['id' => 20, 'order_id' => 5, 'quantity' => 10, 'price_cny' => 8]);
        DB::table('taobao_purchase_order_trackings')->delete();
        DB::table('taobao_purchase_orders')->delete(); // Preserve manual inspection for legacy orders with no purchase data.
        $resolver = app(CnPackageResolver::class);
        $first = $resolver->create(null, ['input' => $this->receipt('YT-EXPECTED')]);
        $second = $resolver->create(null, ['input' => $this->receipt('YT-CORRECT')]);
        $this->assertSame('matched', $first->status);
        $resolver->confirmItems(null, ['package_id' => $first->id, 'items' => [['order_item_id' => 20, 'quantity' => 4]], 'expected_items' => []]);
        try {
            $resolver->confirmItems(null, ['package_id' => $second->id, 'items' => [['order_item_id' => 20, 'quantity' => 7]]]);
            $this->fail('Expected the cumulative limit to reject excess.');
        } catch (CnPackageInputException $exception) {
            $this->assertStringContainsString('6 đơn vị', $exception->getMessage());
        }
        $resolver->confirmItems(null, ['package_id' => $second->id, 'items' => [['order_item_id' => 20, 'quantity' => 6]], 'inspection_note' => 'One extra unit held for review']);
        $resolver->confirmItems(null, ['package_id' => $second->id, 'items' => [], 'inspection_note' => 'Extra unit reported to buyer']);
        $this->assertEquals(10, DB::table('cn_package_items')->sum('quantity'));
        $this->assertEquals(6, DB::table('order_tracking_items')->where('order_tracking_id', 2)->value('quantity'));
        $this->assertDatabaseCount('taobao_purchase_order_trackings', 0);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_verification_updates_only_links_with_audit_and_rejects_stale_or_foreign_choices(): void
    {
        $this->domesticFixture();
        DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',1)->delete();
        $warehouse=app(CnPackageResolver::class);
        $package=$warehouse->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        $resolver=app(CnTrackingPurchaseLinkResolver::class);
        $input=['package_id'=>$package->id,'tracking_id'=>1,'expected_purchase_ids'=>[],'purchase_ids'=>[1],'reason'=>'Seller manifest'];
        $this->assertSame(['1'],$resolver->update(null,['input'=>$input])['purchase_ids']);
        $this->assertSame(['1'],$resolver->update(null,['input'=>[...$input,'expected_purchase_ids'=>[1]]])['purchase_ids']);
        $this->assertDatabaseCount('audit_logs',1);
        $warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>[['order_item_id'=>20,'quantity'=>1]]]);
        foreach([
            [$input,'người khác cập nhật'],
            [[...$input,'expected_purchase_ids'=>[1],'purchase_ids'=>[99]],'đã kiểm item'],
            [[...$input,'expected_purchase_ids'=>[1],'purchase_ids'=>[2]],'đã kiểm item'],
            [[...$input,'purchase_ids'=>[1,2]],'tối đa một'],
        ] as [$bad,$message]) {
            try{$resolver->update(null,['input'=>$bad]);$this->fail('Invalid relink accepted');}
            catch(CnPackageInputException $error){$this->assertStringContainsString($message,$error->getMessage());}
        }
        $this->assertDatabaseCount('audit_logs',1);
        $this->assertEquals(1,$package->packageItems()->sum('quantity'));
    }

    public function test_order_tracking_sync_keeps_receipt_evidence_and_rejects_new_tracking_without_purchase(): void
    {
        $this->domesticFixture();
        $warehouse=app(CnPackageResolver::class);
        $package=$warehouse->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        $warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>[['order_item_id'=>20,'quantity'=>1]]]);
        $sync=new ReflectionMethod(OrderResolver::class,'syncOrderTrackings');$resolver=app(OrderResolver::class);$order=Order::findOrFail(5);
        $existing=[['id'=>1,'tracking_number'=>'YT-EXPECTED','note'=>'Keep receipt'],['id'=>2,'tracking_number'=>'YT-CORRECT','taobao_purchase_order_ids'=>[2]]];
        try{DB::transaction(fn()=>$sync->invoke($resolver,$order,[...$existing,['tracking_number'=>'YT-NO-PURCHASE','taobao_purchase_order_ids'=>[]]]));$this->fail('Missing purchase accepted');}
        catch(CnPackageInputException $error){$this->assertStringContainsString('Chọn một đơn mua',$error->getMessage());}
        $this->assertEquals(1,$package->packageItems()->sum('quantity'));
        $this->assertEquals(1,DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',2)->count());
        try{DB::transaction(fn()=>$sync->invoke($resolver,$order,[$existing[1]]));$this->fail('Received tracking deleted');}
        catch(HttpException $error){$this->assertStringContainsString('đã được kho tiếp nhận',$error->getMessage());}
        $this->assertDatabaseCount('order_trackings',2);
    }

    public function test_warehouse_inspector_without_order_permissions_cannot_verify_purchase_links(): void
    {
        DB::table('roles')->insert(['id' => 2, 'permissions' => '["cn_packages.read","cn_packages.inspect"]']);
        DB::table('users')->where('id', 2)->update(['role_id' => 2]);
        $this->actingAs(User::query()->findOrFail(2));
        try {
            app(CnTrackingPurchaseLinkResolver::class)->show(null, ['package_id' => 1]);
            $this->fail('Expected permission check before loading the package.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_inspection_review_finds_candidates_without_writing_links_and_respects_existing_links(): void
    {
        $this->domesticFixture();DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',1)->delete();
        $package=app(CnPackageResolver::class)->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        $resolver=app(CnTrackingPurchaseLinkResolver::class);
        $view=$resolver->inspectionReview(null,['package_id'=>$package->id]);
        $this->assertSame('candidates',$view['status']);$this->assertCount(2,$view['candidates']);$this->assertSame([],$view['linked_purchases']);
        $this->assertTrue(collect($view['quantities'])->every(fn($line)=>!$line['eligible']&&$line['remaining']===0));
        $this->assertDatabaseCount('taobao_purchase_order_trackings',1);
        $resolver->update(null,['input'=>['package_id'=>$package->id,'tracking_id'=>1,'expected_purchase_ids'=>[],'purchase_ids'=>[1],'reason'=>'Manifest']]);
        $view=$resolver->inspectionReview(null,['package_id'=>$package->id]);
        $this->assertSame('linked',$view['status']);$this->assertSame([],$view['candidates']);$this->assertSame([1],array_column($view['linked_purchases'],'id'));
        $this->assertSame([20,21],array_column($view['linked_purchases'][0]['items'],'order_item_id'));
        DB::table('roles')->insert(['id'=>2,'permissions'=>'["cn_packages.read","cn_packages.inspect"]']);DB::table('users')->where('id',2)->update(['role_id'=>2]);$this->actingAs(User::findOrFail(2));
        $restricted=$resolver->inspectionReview(null,['package_id'=>$package->id]);
        $this->assertSame([],$restricted['purchase_ids']);$this->assertSame([],$restricted['linked_purchases']);$this->assertSame([],$restricted['candidates']);
        $this->expectException(HttpException::class);$resolver->update(null,['input'=>['package_id'=>$package->id]]);
    }

    public function test_partial_inspection_and_add_only_verification_preserve_existing_rows(): void
    {
        $this->domesticFixture();$warehouse=app(CnPackageResolver::class);$package=$warehouse->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        $old=[['order_item_id'=>20,'quantity'=>1],['order_item_id'=>21,'quantity'=>1]];
        $warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>$old]);$unchanged=DB::table('cn_package_items')->where('order_item_id',21)->first();
        $warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>[['order_item_id'=>20,'quantity'=>1]],'expected_items'=>$old,'preserve_unselected'=>true]);
        $this->assertEquals($unchanged,DB::table('cn_package_items')->where('order_item_id',21)->first());$this->assertEquals(2,$package->packageItems()->sum('quantity'));
        try{app(CnTrackingPurchaseLinkResolver::class)->update(null,['input'=>['package_id'=>$package->id,'tracking_id'=>1,'expected_purchase_ids'=>[1],'purchase_ids'=>[1,2],'reason'=>'Exception cannot merge shops','add_only'=>true]]);$this->fail('Mixed purchase accepted');}
        catch(CnPackageInputException $error){$this->assertStringContainsString('tối đa một',$error->getMessage());}
        DB::table('cn_batches')->insert(['id'=>2,'warehouse_id'=>7]);DB::table('cn_batch_packages')->insert(['cn_package_id'=>$package->id,'cn_batch_id'=>2]);
        $this->expectExceptionMessage('Package is already assigned to a batch.');$warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>[['order_item_id'=>20,'quantity'=>1]]]);
    }

    public function test_one_purchase_can_split_across_trackings_but_cannot_receive_the_same_sku_twice(): void
    {
        $this->domesticFixture();
        DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',2)->update(['taobao_purchase_order_id'=>1]);
        $warehouse=app(CnPackageResolver::class);
        $first=$warehouse->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        $second=$warehouse->create(null,['input'=>$this->receipt('YT-CORRECT')]);
        $warehouse->confirmItems(null,['package_id'=>$first->id,'items'=>[['order_item_id'=>20,'quantity'=>1]]]);
        $view=app(CnTrackingPurchaseLinkResolver::class)->inspectionReview(null,['package_id'=>$second->id]);
        $quantities=collect($view['quantities'])->keyBy('order_item_id');
        $this->assertSame(0,$quantities[20]['remaining']);$this->assertSame(1,$quantities[21]['remaining']);$this->assertFalse($quantities[22]['eligible']);
        $this->assertSame(1,\App\Models\TaobaoPurchaseOrder::findOrFail(1)->domestic_receipt_remaining);
        foreach([20,22] as $invalid){
            try{$warehouse->confirmItems(null,['package_id'=>$second->id,'items'=>[['order_item_id'=>$invalid,'quantity'=>1]]]);$this->fail('Invalid SKU receipt accepted');}
            catch(CnPackageInputException){$this->assertEquals(1,DB::table('cn_package_items')->sum('quantity'));}
        }
        $request=['package_id'=>$second->id,'items'=>[['order_item_id'=>21,'quantity'=>1]]];
        $warehouse->confirmItems(null,$request);$warehouse->confirmItems(null,$request);
        $this->assertDatabaseCount('cn_package_items',2);$this->assertEquals(2,DB::table('cn_package_items')->sum('quantity'));
        $this->assertSame(0,\App\Models\TaobaoPurchaseOrder::findOrFail(1)->domestic_receipt_remaining);
        DB::table('order_trackings')->insert(['id'=>3,'order_id'=>5,'tracking_number'=>'SPLIT-EXCESS']);
        $this->expectExceptionMessage('Không thể thêm mã vận đơn mới');
        app(\App\Services\Orders\DomesticTrackingPurchase::class)->validateLink(\App\Models\OrderTracking::findOrFail(3),[1]);
    }

    public function test_tracking_payload_rejects_multiple_draft_or_foreign_purchases_atomically(): void
    {
        $this->domesticFixture();
        $sync=new ReflectionMethod(OrderResolver::class,'syncOrderTrackings');
        foreach([[1,2],[1,1],[99]] as $ids){
            try{DB::transaction(fn()=>$sync->invoke(app(OrderResolver::class),Order::findOrFail(5),[
                ['id'=>1,'tracking_number'=>'YT-EXPECTED','taobao_purchase_order_ids'=>$ids],['id'=>2,'tracking_number'=>'YT-CORRECT']
            ]));$this->fail('Forged tracking link accepted');}
            catch(CnPackageInputException){$this->assertDatabaseCount('taobao_purchase_order_trackings',2);}
        }
        DB::table('taobao_purchase_orders')->where('id',1)->update(['status'=>'recorded']);
        $this->expectExceptionMessage('Đơn mua phải đã xác nhận');
        DB::transaction(fn()=>$sync->invoke(app(OrderResolver::class),Order::findOrFail(5),[
            ['id'=>1,'tracking_number'=>'YT-EXPECTED','taobao_purchase_order_ids'=>[1]],['id'=>2,'tracking_number'=>'YT-CORRECT']
        ]));
    }

    public function test_missing_or_legacy_multi_link_never_auto_matches_order_purchases(): void
    {
        $this->domesticFixture();DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',1)->delete();
        $warehouse=app(CnPackageResolver::class);$package=$warehouse->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        try{$warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>[['order_item_id'=>20,'quantity'=>1]]]);$this->fail('Unlinked SKU received');}
        catch(CnPackageInputException){$this->assertDatabaseCount('cn_package_items',0);}
        DB::table('taobao_purchase_order_trackings')->insert([['taobao_purchase_order_id'=>1,'order_tracking_id'=>1],['taobao_purchase_order_id'=>2,'order_tracking_id'=>1]]);
        $view=app(CnTrackingPurchaseLinkResolver::class)->inspectionReview(null,['package_id'=>$package->id]);
        $this->assertSame('conflict',$view['status']);$this->assertSame([],$view['linked_purchases']);
        $this->assertTrue(collect($view['quantities'])->every(fn($line)=>$line['remaining']===0));
        $this->expectExceptionMessage('lịch sử đang liên kết nhiều');
        app(CnTrackingPurchaseLinkResolver::class)->update(null,['input'=>['package_id'=>$package->id,'tracking_id'=>1,'expected_purchase_ids'=>[1,2],'purchase_ids'=>[1],'reason'=>'Cannot silently repair history']]);
    }

    public function test_link_audit_failure_rolls_back_without_touching_inspections(): void
    {
        $this->domesticFixture();DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',1)->delete();
        $package=app(CnPackageResolver::class)->create(null,['input'=>$this->receipt('YT-EXPECTED')]);
        DB::unprepared("CREATE TRIGGER reject_link_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try{app(CnTrackingPurchaseLinkResolver::class)->update(null,['input'=>['package_id'=>$package->id,'tracking_id'=>1,'expected_purchase_ids'=>[],'purchase_ids'=>[1],'reason'=>'Manifest']]);$this->fail('Audit failure ignored');}
        catch(QueryException){$this->assertDatabaseMissing('taobao_purchase_order_trackings',['order_tracking_id'=>1]);$this->assertDatabaseCount('cn_package_items',0);}
    }

    public function test_stale_tracking_purchase_changes_cannot_overwrite_another_operator(): void
    {
        $this->domesticFixture();
        $sync=new ReflectionMethod(OrderResolver::class,'syncOrderTrackings');$order=Order::findOrFail(5);
        DB::table('taobao_purchase_order_items')->insert(['taobao_purchase_order_id'=>2,'order_item_id'=>20,'quantity'=>1]);
        $changed=[['id'=>1,'tracking_number'=>'YT-EXPECTED','taobao_purchase_order_ids'=>[2],'expected_taobao_purchase_order_ids'=>[1]],['id'=>2,'tracking_number'=>'YT-CORRECT']];
        DB::transaction(fn()=>$sync->invoke(app(OrderResolver::class),$order,$changed));
        $this->assertEquals([2],DB::table('taobao_purchase_order_trackings')->where('order_tracking_id',1)->pluck('taobao_purchase_order_id')->all());
        try{DB::transaction(fn()=>$sync->invoke(app(OrderResolver::class),$order,$changed));$this->fail('Stale expected link accepted');}
        catch(CnPackageInputException $error){$this->assertStringContainsString('đã thay đổi',$error->getMessage());}
        $this->assertDatabaseCount('taobao_purchase_order_trackings',2);
    }
    public function test_purchase_three_sku_accepts_one_or_three_tracking_without_declaring_items(): void
    {
        $this->quotaFixture([1, 1, 1]);
        $this->syncQuota([['tracking_number'=>'QUOTA-1','taobao_purchase_order_ids'=>[1]]]);
        $this->assertDatabaseCount('order_trackings',1);
        $this->assertDatabaseCount('order_tracking_items',0);
        $this->assertDatabaseCount('cn_packages',0);
        $this->syncQuota([...$this->quotaRows(),['tracking_number'=>'QUOTA-2','taobao_purchase_order_ids'=>[1]],['tracking_number'=>'QUOTA-3','taobao_purchase_order_ids'=>[1]]]);
        $this->assertDatabaseCount('order_trackings',3);
        $this->assertDatabaseCount('taobao_purchase_order_trackings',3);
        $this->assertSame(['sku_count'=>3,'tracking_count'=>3,'remaining'=>0,'over_limit'=>false],\App\Models\TaobaoPurchaseOrder::findOrFail(1)->domestic_tracking_quota);
        try{$this->syncQuota([...$this->quotaRows(),['tracking_number'=>'QUOTA-4','taobao_purchase_order_ids'=>[1]]]);$this->fail('Fourth tracking accepted');}
        catch(CnPackageInputException $error){$this->assertStringContainsString('có 3 sản phẩm',$error->getMessage());}
        $this->assertDatabaseCount('order_trackings',3);
    }

    public function test_tracking_batch_counts_existing_omitted_rows_and_rolls_back_the_entire_request(): void
    {
        $this->quotaFixture([1,1,1]);
        $this->syncQuota([['tracking_number'=>'QUOTA-1','taobao_purchase_order_ids'=>[1]],['tracking_number'=>'QUOTA-2','taobao_purchase_order_ids'=>[1]]]);
        foreach ([true,false] as $includeExisting) {
            try{$this->syncQuota([...($includeExisting?$this->quotaRows():[]),['tracking_number'=>'QUOTA-3','taobao_purchase_order_ids'=>[1]],['tracking_number'=>'QUOTA-4','taobao_purchase_order_ids'=>[1]]]);$this->fail('Bulk over-limit accepted');}
            catch(CnPackageInputException){$this->assertDatabaseCount('order_trackings',2);$this->assertDatabaseCount('taobao_purchase_order_trackings',2);}
        }
    }

    public function test_tracking_limits_are_per_purchase_and_count_lines_instead_of_units(): void
    {
        $this->quotaFixture([3,2]);
        $this->syncQuota([['tracking_number'=>'SHOP-A-1','taobao_purchase_order_ids'=>[1]],['tracking_number'=>'SHOP-A-2','taobao_purchase_order_ids'=>[1]]]);
        try{$this->syncQuota([...$this->quotaRows(),['tracking_number'=>'SHOP-A-3','taobao_purchase_order_ids'=>[1]]]);$this->fail('Other shop quota borrowed');}
        catch(CnPackageInputException){$this->assertDatabaseCount('order_trackings',2);}
        $this->syncQuota([...$this->quotaRows(),['tracking_number'=>'SHOP-B-1','taobao_purchase_order_ids'=>[2]]]);
        $this->assertDatabaseCount('order_trackings',3);
        $this->assertEquals(1,\App\Models\TaobaoPurchaseOrder::findOrFail(2)->domestic_tracking_quota['sku_count']);
    }

    public function test_one_sku_with_five_units_still_has_one_tracking_slot(): void
    {
        $this->quotaFixture([5]);
        $this->syncQuota([['tracking_number'=>'FIVE-1','taobao_purchase_order_ids'=>[1]]]);
        $this->expectExceptionMessage('có 1 sản phẩm');
        $this->syncQuota([...$this->quotaRows(),['tracking_number'=>'FIVE-2','taobao_purchase_order_ids'=>[1]]]);
    }

    public function test_full_warehouse_receipt_blocks_new_tracking_but_preserves_predeclared_tracking(): void
    {
        $this->quotaFixture([1,1,1]);
        $this->syncQuota([['tracking_number'=>'FULL-1','taobao_purchase_order_ids'=>[1]],['tracking_number'=>'FULL-2','taobao_purchase_order_ids'=>[1]]]);
        $warehouse=app(CnPackageResolver::class);$package=$warehouse->create(null,['input'=>$this->receipt('FULL-1')]);
        $warehouse->confirmItems(null,['package_id'=>$package->id,'items'=>array_map(fn($id)=>['order_item_id'=>$id,'quantity'=>1],[20,21,22])]);
        $this->assertDatabaseCount('cn_package_items',3);
        $this->syncQuota($this->quotaRows());
        try{$this->syncQuota([...$this->quotaRows(),['tracking_number'=>'FULL-3','taobao_purchase_order_ids'=>[1]]]);$this->fail('Fully received purchase accepted new tracking');}
        catch(CnPackageInputException $error){$this->assertStringContainsString('nhận đủ',$error->getMessage());}
        $this->assertDatabaseCount('order_trackings',2);$this->assertDatabaseCount('cn_package_items',3);
    }

    public function test_warehouse_can_split_three_sku_across_two_predeclared_tracking_and_reject_duplicate_receipt(): void
    {
        $this->quotaFixture([1,1,1]);
        $this->syncQuota([['tracking_number'=>'SPLIT-Q1','taobao_purchase_order_ids'=>[1]],['tracking_number'=>'SPLIT-Q2','taobao_purchase_order_ids'=>[1]]]);
        $warehouse=app(CnPackageResolver::class);$first=$warehouse->create(null,['input'=>$this->receipt('SPLIT-Q1')]);$second=$warehouse->create(null,['input'=>$this->receipt('SPLIT-Q2')]);
        $warehouse->confirmItems(null,['package_id'=>$first->id,'items'=>[['order_item_id'=>20,'quantity'=>1],['order_item_id'=>21,'quantity'=>1]]]);
        try{$warehouse->confirmItems(null,['package_id'=>$second->id,'items'=>[['order_item_id'=>20,'quantity'=>1]]]);$this->fail('Duplicate received');}
        catch(CnPackageInputException){$this->assertDatabaseCount('cn_package_items',2);}
        $request=['package_id'=>$second->id,'items'=>[['order_item_id'=>22,'quantity'=>1]]];
        $warehouse->confirmItems(null,$request);$warehouse->confirmItems(null,$request);
        $this->assertDatabaseCount('cn_package_items',3);$this->assertEquals(3,DB::table('cn_package_items')->sum('quantity'));
    }

    public function test_warehouse_verification_cannot_bypass_tracking_quota(): void
    {
        $this->quotaFixture([5]);
        $this->syncQuota([['tracking_number'=>'LIMIT-1','taobao_purchase_order_ids'=>[1]]]);
        $other=\App\Models\OrderTracking::create(['order_id'=>5,'tracking_number'=>'LEGACY-UNLINKED','status'=>'pending']);
        $package=app(CnPackageResolver::class)->create(null,['input'=>$this->receipt('LEGACY-UNLINKED')]);
        try{app(CnTrackingPurchaseLinkResolver::class)->update(null,['input'=>['package_id'=>$package->id,'tracking_id'=>$other->id,'purchase_ids'=>[1],'expected_purchase_ids'=>[],'reason'=>'Cannot bypass quota']]);$this->fail('Verification bypassed quota');}
        catch(CnPackageInputException){$this->assertDatabaseCount('taobao_purchase_order_trackings',1);$this->assertDatabaseCount('cn_package_items',0);}
    }

    public function test_existing_over_limit_links_are_not_deleted_or_silently_reassigned(): void
    {
        $this->quotaFixture([5]);
        foreach(['OLD-1','OLD-2'] as $number){$tracking=\App\Models\OrderTracking::create(['order_id'=>5,'tracking_number'=>$number,'status'=>'received']);$tracking->taobaoPurchaseOrders()->attach(1);}
        $this->syncQuota($this->quotaRows());
        $this->assertTrue(\App\Models\TaobaoPurchaseOrder::findOrFail(1)->domestic_tracking_quota['over_limit']);
        $this->expectException(CnPackageInputException::class);
        $this->syncQuota([...$this->quotaRows(),['tracking_number'=>'OLD-3','taobao_purchase_order_ids'=>[1]]]);
    }

    public function test_retry_tracking_bulk_request_does_not_duplicate_rows_or_links(): void
    {
        $this->quotaFixture([1,1,1]);$request=[['tracking_number'=>'RETRY-1','taobao_purchase_order_ids'=>[1]]];
        $this->syncQuota($request);$this->syncQuota($this->quotaRows());
        try{$this->syncQuota($request);$this->fail('Old create request accepted again');}catch(HttpException){}
        $this->assertDatabaseCount('order_trackings',1);$this->assertDatabaseCount('taobao_purchase_order_trackings',1);
        $this->assertDatabaseCount('cn_packages',0);$this->assertDatabaseCount('order_tracking_items',0);
    }

    private function quotaFixture(array $quantities): void
    {
        $this->domesticFixture();DB::table('taobao_purchase_order_trackings')->delete();DB::table('order_trackings')->delete();
        DB::table('taobao_purchase_order_items')->where('taobao_purchase_order_id',1)->delete();
        foreach($quantities as $i=>$quantity){DB::table('order_items')->where('id',20+$i)->update(['quantity'=>$quantity]);DB::table('taobao_purchase_order_items')->insert(['taobao_purchase_order_id'=>1,'order_item_id'=>20+$i,'quantity'=>$quantity]);}
    }

    private function quotaRows(): array
    {
        return \App\Models\OrderTracking::where('order_id',5)->orderBy('id')->get()->map(fn($t)=>['id'=>$t->id,'tracking_number'=>$t->tracking_number])->all();
    }

    private function syncQuota(array $payload): void
    {
        DB::transaction(function()use($payload){$order=Order::whereKey(5)->lockForUpdate()->firstOrFail();(new ReflectionMethod(OrderResolver::class,'syncOrderTrackings'))->invoke(app(OrderResolver::class),$order,$payload);});
    }

    private function domesticFixture(): void
    {
        DB::table('taobao_purchase_order_trackings')->delete();
        DB::table('taobao_purchase_orders')->update(['status'=>'confirmed']);
        DB::table('order_items')->insert([
            ['id'=>20,'order_id'=>5,'quantity'=>1,'price_cny'=>8,'product_name'=>'SKU A'],
            ['id'=>21,'order_id'=>5,'quantity'=>1,'price_cny'=>6,'product_name'=>'SKU B'],
            ['id'=>22,'order_id'=>5,'quantity'=>1,'price_cny'=>4,'product_name'=>'SKU C'],
        ]);
        DB::table('taobao_purchase_order_items')->insert([
            ['taobao_purchase_order_id'=>1,'order_item_id'=>20,'quantity'=>1],
            ['taobao_purchase_order_id'=>1,'order_item_id'=>21,'quantity'=>1],
            ['taobao_purchase_order_id'=>2,'order_item_id'=>22,'quantity'=>1],
        ]);
        DB::table('taobao_purchase_order_trackings')->insert([
            ['taobao_purchase_order_id'=>1,'order_tracking_id'=>1],['taobao_purchase_order_id'=>2,'order_tracking_id'=>2],
        ]);
    }

    private function receipt(string $trackingNumber): array
    {
        return [
            'warehouse_id' => 7, 'receiver_user_id' => 2, 'tracking_number' => $trackingNumber,
            'weight' => 1.25, 'received_at' => now()->subMinute()->toDateTimeString(),
        ];
    }
}
