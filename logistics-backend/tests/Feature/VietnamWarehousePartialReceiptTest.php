<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\VietnamWarehouseResolver;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VietnamWarehousePartialReceiptTest extends TestCase
{
    use DatabaseTransactions;

    public function test_receipt_lookup_distinguishes_tracking_unknown_and_customs_blockers(): void
    {
        $this->assertApprovedMysqlTestConnection();
        [$batch, $receipt, $packages] = $this->createReceiptScenario(['inspected']);
        $role = \App\Models\Role::create(['name' => 'QA VN receipt '.Str::uuid(), 'permissions' => ['all']]);
        Sanctum::actingAs(\App\Models\User::query()->create(['name' => 'QA warehouse', 'email' => Str::uuid().'@example.test', 'password' => 'warehouse-test-password', 'role_id' => $role->id, 'status' => 'active']), ['*'], 'api');
        $query = 'query Receipt($code: String!) { vietnamWarehouseReceipt(batch_code: $code) { batch { batch_code } receipt { status } expectedPackages { tracking_number } } }';
        $lookup = fn (string $code) => $this->postJson('/graphql', ['query' => $query, 'variables' => ['code' => $code]])->assertOk();

        $tracking = $packages->first()->tracking_number_snapshot;
        $lookup($tracking)->assertJsonPath('errors.0.message', 'Đây là mã vận đơn của kiện hàng. Vui lòng nhập mã lô hàng để tiếp tục.');
        $lookup('UNKNOWN-'.Str::uuid())->assertJsonPath('errors.0.message', 'Không tìm thấy mã lô hàng. Vui lòng kiểm tra lại mã lô Trung Quốc.');

        $batch->forceFill(['journey_required' => true, 'journey_status' => 'import_customs_processing'])->save();
        $lookup($batch->batch_code)->assertJsonPath('errors.0.message', 'Lô hàng chưa hoàn tất thông quan nhập khẩu, chưa thể tiếp nhận tại kho Việt Nam.');

        $batch->forceFill(['journey_status' => 'import_customs_cleared'])->save();
        $lookup($batch->batch_code)->assertJsonPath('errors.0.message', 'Lô hàng đã thông quan nhập khẩu nhưng chưa xác nhận vận chuyển về kho Việt Nam.');

        $batch->forceFill(['journey_required' => false, 'journey_status' => null])->save();
        $lookup(strtolower($batch->batch_code))->assertJsonMissingPath('errors')
            ->assertJsonPath('data.vietnamWarehouseReceipt.expectedPackages.0.tracking_number', $tracking);

        $batch->update(['status' => CnBatch::STATUS_COMPLETED]);
        $receipt->update(['status' => VnBatchReceipt::STATUS_CONFIRMED]);
        $lookup($batch->batch_code)->assertJsonMissingPath('errors')
            ->assertJsonPath('data.vietnamWarehouseReceipt.receipt.status', VnBatchReceipt::STATUS_CONFIRMED);
    }

    public function test_vietnam_overview_uses_native_read_permission_and_keeps_batch_scope(): void
    {
        $this->assertApprovedMysqlTestConnection();
        [$batch] = $this->createReceiptScenario(['inspected']);
        $role = \App\Models\Role::create(['name' => 'QA native VN read only', 'permissions' => ['vn_warehouse.read']]);
        $actor = \App\Models\User::query()->create(['name' => 'QA warehouse', 'email' => Str::uuid().'@example.test', 'password' => 'warehouse-test-password', 'role_id' => $role->id, 'status' => 'active', 'department' => 'vietnam_warehouse']);
        \Laravel\Sanctum\Sanctum::actingAs($actor, ['*'], 'api');
        config(['cn_warehouse.batch_warehouse_assignments' => [$actor->id => [$batch->warehouse_id]]]);
        $query = '{ vietnamWarehouseBatches(first: 20, page: 1) { data { id batch_code vn_batch_receipt { id status } } paginatorInfo { total } } }';
        $response = $this->postJson('/graphql', ['query' => $query])->assertOk()->assertJsonMissingPath('errors');
        $this->assertContains((string) $batch->id, array_column($response->json('data.vietnamWarehouseBatches.data'), 'id'));
        $this->postJson('/graphql', ['query' => '{ cnBatches(first: 1) { data { id } } }'])->assertOk()
            ->assertJsonPath('errors.0.message', 'Bạn không có quyền thực hiện thao tác này.');
        config(['cn_warehouse.batch_warehouse_assignments' => [$actor->id => []]]);
        $this->postJson('/graphql', ['query' => $query])->assertOk()->assertJsonPath('data.vietnamWarehouseBatches.paginatorInfo.total', 0);
        $role->update(['permissions' => ['cn_batches.read']]);
        \Laravel\Sanctum\Sanctum::actingAs($actor->fresh(), ['*'], 'api');
        $this->postJson('/graphql', ['query' => $query])->assertOk()->assertJsonPath('errors.0.message', 'Bạn không có quyền thực hiện thao tác này.');
    }

    public function test_three_matched_packages_are_stored_and_batch_is_completed(): void
    {
        [$batch, $receipt, $packages] = $this->createReceiptScenario(['inspected', 'inspected', 'inspected']);

        app(VietnamWarehouseReceiptService::class)->confirmReceipt($receipt->id);

        $this->assertSame(3, VnPackage::query()->whereIn('id', $packages->pluck('id'))->whereNotNull('received_at')->count());
        $this->assertSame(VnBatchReceipt::STATUS_CONFIRMED, $receipt->fresh()->status);
        $this->assertSame(CnBatch::STATUS_ARRIVED_VN, $batch->fresh()->status);
    }

    public function test_future_receipt_time_is_rejected_without_creating_or_changing_receipt(): void
    {
        [$batch, $receipt] = $this->createReceiptScenario(['inspected']);
        $before = $receipt->fresh()->getAttributes();
        foreach ([now()->addHours(7)->toDateTimeString(), 'not-a-valid-date'] as $time) {
            try {
                app(VietnamWarehouseReceiptService::class)->startReceipt(['batch_code' => $batch->batch_code,
                    'vn_warehouse_id' => $receipt->vn_warehouse_id, 'received_at' => $time]);
                $this->fail('Invalid or future received_at must not be accepted.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
            }
            $this->assertSame($before, $receipt->fresh()->getAttributes());
        }
        $past = now()->subMinute()->utc()->toDateTimeString();
        $updated = app(VietnamWarehouseReceiptService::class)->startReceipt(['batch_code' => $batch->batch_code,
            'vn_warehouse_id' => $receipt->vn_warehouse_id, 'received_at' => $past]);
        $this->assertSame($receipt->id, $updated->id);
        $this->assertSame($past, $updated->received_at->utc()->toDateTimeString());
    }

    public function test_valid_packages_are_stored_while_error_package_stays_pending(): void
    {
        [$batch, $receipt, $packages] = $this->createReceiptScenario(['inspected', 'inspected', 'mismatched']);

        app(VietnamWarehouseReceiptService::class)->confirmReceipt($receipt->id);

        $this->assertNotNull($packages[0]->fresh()->received_at);
        $this->assertNotNull($packages[1]->fresh()->received_at);
        $this->assertNull($packages[2]->fresh()->received_at);
        $this->assertSame(VnBatchReceipt::STATUS_MISMATCHED, $receipt->fresh()->status);
        $this->assertSame(CnBatch::STATUS_EXPORTING, $batch->fresh()->status);

        $errorPackage = $packages[2]->fresh();
        $this->assertSame('pending', $errorPackage->error_resolution_status);
        $this->assertNotNull($errorPackage->error_detected_at);
        $this->assertSame('Sai lệch dữ liệu kiện', $errorPackage->exception_reason);
        $this->assertSame(1.0, (float) $errorPackage->weight_difference);

        $resolver = app(VietnamWarehouseResolver::class);
        $this->assertSame(2, $resolver->packages(null, ['filter' => ['scope' => 'stored']])
            ->where('cn_batch_id', $batch->id)->count());
        $this->assertSame(1, $resolver->packages(null, ['filter' => ['scope' => 'error']])
            ->where('cn_batch_id', $batch->id)->count());
    }

    public function test_two_error_packages_are_queued_individually_and_only_valid_package_is_stored(): void
    {
        [$batch, $receipt, $packages] = $this->createReceiptScenario(['damaged', 'inspected', 'mismatched']);
        $service = app(VietnamWarehouseReceiptService::class);

        $packages[0]->update(['error_resolution_status' => null, 'error_detected_at' => null]);
        $packages[2]->update(['error_resolution_status' => null, 'error_detected_at' => null]);
        $service->moveReceiptToErrorQueue($receipt->id);
        $service->confirmReceipt($receipt->id);

        $resolver = app(VietnamWarehouseResolver::class);
        $this->assertSame(1, $resolver->packages(null, ['filter' => ['scope' => 'stored']])
            ->where('cn_batch_id', $batch->id)->count());
        $this->assertSame(2, $resolver->packages(null, ['filter' => ['scope' => 'error']])
            ->where('cn_batch_id', $batch->id)->count());
        $this->assertSame(2, VnPackage::query()->whereIn('id', [$packages[0]->id, $packages[2]->id])
            ->where('error_resolution_status', 'pending')->whereNotNull('error_detected_at')->count());
        $this->assertNull($packages[0]->fresh()->received_at);
        $this->assertNotNull($packages[1]->fresh()->received_at);
        $this->assertNull($packages[2]->fresh()->received_at);
        $this->assertSame(VnBatchReceipt::STATUS_MISMATCHED, $receipt->fresh()->status);
        $this->assertSame(CnBatch::STATUS_EXPORTING, $batch->fresh()->status);
    }

    public function test_resolving_last_error_stores_package_and_completes_batch(): void
    {
        [$batch, $receipt, $packages] = $this->createReceiptScenario(['inspected', 'inspected', 'mismatched']);
        $service = app(VietnamWarehouseReceiptService::class);
        $service->confirmReceipt($receipt->id);

        $service->resolvePackageDiscrepancy($packages[2]->id, 'Đã cân và kiểm tra lại, hàng đầy đủ.');

        $resolved = $packages[2]->fresh();
        $this->assertNotNull($resolved->received_at);
        $this->assertSame('resolved', $resolved->error_resolution_status);
        $this->assertSame(VnBatchReceipt::STATUS_CONFIRMED, $receipt->fresh()->status);
        $this->assertSame(CnBatch::STATUS_ARRIVED_VN, $batch->fresh()->status);
    }

    public function test_error_progress_can_be_updated_without_storing_the_package(): void
    {
        [, $receipt, $packages] = $this->createReceiptScenario(['mismatched']);

        $updated = app(VietnamWarehouseReceiptService::class)->updatePackageError([
            'package_id' => $packages[0]->id,
            'resolution_status' => 'verifying',
            'resolution_action' => 'Yêu cầu kho Trung Quốc đối chiếu lại.',
            'resolution_result' => 'Đang chờ phản hồi.',
            'expected_completion_at' => '2026-08-28 17:00:00',
            'note' => 'Đã gửi thông tin sai lệch.',
        ]);

        $this->assertSame('verifying', $updated->error_resolution_status);
        $this->assertSame('Yêu cầu kho Trung Quốc đối chiếu lại.', $updated->resolution_action);
        $this->assertSame('Đang chờ phản hồi.', $updated->resolution_result);
        $this->assertNotNull($updated->expected_completion_at);
        $this->assertNull($updated->received_at);
        $this->assertSame(VnBatchReceipt::STATUS_CHECKING, $receipt->fresh()->status);
    }

    public function test_unknown_receipt_source_is_reported_and_can_be_reconciled(): void
    {
        [, $receipt, $packages] = $this->createReceiptScenario(['inspected']);
        [, , $other] = $this->createReceiptScenario(['inspected']);
        $expected = $packages->first();
        $tracking = $expected->tracking_number_snapshot;
        $expected->delete();
        $resolver = app(VietnamWarehouseResolver::class);
        $scan = fn ($code) => $resolver->scanVietnamPackage(null, ['input' => [
            'receipt_id' => $receipt->id, 'tracking_number' => $code, 'actual_weight' => 1,
        ]]);
        $this->assertUserError(fn () => $scan($other->first()->tracking_number_snapshot),
            'Kiện hàng không thuộc lô đang tiếp nhận.');
        $scan('QA-UNKNOWN');
        $extra = $receipt->packages()->sole();
        $resolve = fn ($source = null) => $resolver->resolveVietnamPackageDiscrepancy(null, [
            'package_id' => $extra->id, 'resolution_note' => 'Đã xác nhận lại vận đơn',
            'source_tracking_number' => $source,
        ]);
        $this->assertUserError($resolve, 'Chưa xác định được kiện nguồn Trung Quốc.');
        $this->assertNull($extra->fresh()->cn_package_id);
        $this->assertNull($extra->fresh()->received_at);
        $resolve($tracking);
        $this->assertSame($expected->cn_package_id, $extra->fresh()->cn_package_id);
        $this->assertNotNull($extra->fresh()->received_at);
        $this->assertSame(1, $receipt->packages()->count());
        $this->assertEquals(1, $receipt->packages()->sum('actual_weight'));
    }

    public function test_unconfirmed_scan_can_be_removed_and_scanned_again(): void
    {
        [, $receipt, $packages] = $this->createReceiptScenario(['inspected']);
        $resolver = app(VietnamWarehouseResolver::class);
        $tracking = $packages->first()->tracking_number_snapshot;
        $scan = fn () => $resolver->scanVietnamPackage(null, ['input' => [
            'receipt_id' => $receipt->id, 'tracking_number' => $tracking, 'actual_weight' => 1,
        ]]);
        $this->assertUserError($scan, 'Mã vận đơn này đã được quét trong phiếu nhập kho.');
        $resolver->removeVietnamPackage(null, ['id' => $packages->first()->id]);
        $scan();
        $this->assertSame(1, $receipt->packages()->count());
        $this->assertNull($receipt->packages()->sole()->received_at);
    }

    public function test_reopening_cancelled_receipt_keeps_one_identity_for_the_scanned_package(): void
    {
        [$batch, $receipt, $packages] = $this->createReceiptScenario(['inspected']);
        $receipt->update(['status' => VnBatchReceipt::STATUS_CANCELLED]);
        $resolver = app(VietnamWarehouseResolver::class);
        $resolver->startVietnamWarehouseReceipt(null, ['input' => [
            'batch_code' => $batch->batch_code, 'vn_warehouse_id' => $receipt->vn_warehouse_id,
        ]]);
        $this->assertSame(VnBatchReceipt::STATUS_MATCHED, $receipt->fresh()->status);
        $this->assertSame($receipt->id, $batch->vnBatchReceipt()->sole()->id);
        $this->assertSame($packages->first()->id, $receipt->packages()->sole()->id);
        $this->assertUserError(fn () => $resolver->scanVietnamPackage(null, ['input' => [
            'receipt_id' => $receipt->id, 'tracking_number' => $packages->first()->tracking_number_snapshot,
        ]]), 'Mã vận đơn này đã được quét trong phiếu nhập kho.');
        $resolver->confirmVietnamWarehouseReceipt(null, ['receipt_id' => $receipt->id]);
        $this->assertSame(1, $receipt->packages()->count());
        $this->assertNotNull($packages->first()->fresh()->received_at);
    }

    private function assertUserError(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected GraphQL business error');
        } catch (\GraphQL\Error\UserError $error) {
            $this->assertSame($message, $error->getMessage());
        }
    }

    private function createReceiptScenario(array $statuses): array
    {
        $suffix = strtoupper(substr(uniqid(), -8));
        $warehouse = CnWarehouse::query()->create([
            'code' => 'T'.$suffix,
            'name' => 'Test China '.$suffix,
            'status' => 'active',
        ]);
        $batch = CnBatch::query()->create([
            'batch_code' => 'TEST-'.$suffix,
            'warehouse_id' => $warehouse->id,
            'destination_warehouse_name' => 'Kho Hà Nội (VN)',
            'total_packages' => count($statuses),
            'status' => CnBatch::STATUS_EXPORTING,
            'shipping_type' => 'normal',
        ]);
        $vnWarehouse = VnWarehouse::query()->create(['code' => 'VN'.$suffix, 'name' => 'Kho VN thử']);
        $receipt = VnBatchReceipt::query()->create([
            'cn_batch_id' => $batch->id,
            'vn_warehouse_id' => $vnWarehouse->id,
            'batch_code' => $batch->batch_code,
            'status' => VnBatchReceipt::STATUS_CHECKING,
            'total_expected_packages' => count($statuses),
        ]);
        $vnPackages = collect();

        foreach ($statuses as $index => $status) {
            $cnPackage = CnPackage::query()->create([
                'warehouse_id' => $warehouse->id,
                'tracking_number' => 'TEST-'.$suffix.'-'.$index,
                'carrier' => 'Test',
                'weight' => 1,
                'status' => 'matched',
            ]);
            $batch->packages()->attach($cnPackage->id);
            $vnPackages->push(VnPackage::query()->create([
                'vn_batch_receipt_id' => $receipt->id,
                'cn_batch_id' => $batch->id,
                'cn_package_id' => $cnPackage->id,
                'tracking_number_snapshot' => $cnPackage->tracking_number,
                'cn_weight_snapshot' => 1,
                'actual_weight' => $status === 'mismatched' ? 2 : 1,
                'weight_difference' => $status === 'mismatched' ? 1 : 0,
                'physical_condition' => $status === 'damaged' ? 'broken' : 'normal',
                'inspection_status' => $status,
                'requires_item_inspection' => false,
                'item_inspection_status' => 'not_required',
                'exception_reason' => $status === 'damaged' ? 'Kiện bị hư hỏng' : ($status === 'mismatched' ? 'Sai lệch dữ liệu kiện' : null),
                'error_resolution_status' => in_array($status, ['mismatched', 'damaged'], true) ? 'pending' : null,
                'error_detected_at' => in_array($status, ['mismatched', 'damaged'], true) ? now() : null,
                'scanned_at' => now(),
            ]));
        }

        return [$batch, $receipt, $vnPackages];
    }
}
