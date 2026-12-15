<?php

namespace App\Services\Warehouses\China;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Services\Fees\QuantityFeeCalculator;
use App\Services\Fees\ValueAddedService;
use App\Services\Orders\ConsignmentAccess;
use App\Services\Orders\ConsignmentAssembly;
use App\Services\Orders\ConsignmentReadiness;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ConsignmentReceiving
{
    public function verify(int $packageId, int $actorId, array $input): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make($input, ['evidence' => 'required|string|min:10|max:2000', 'items' => 'required|array|min:1',
            'items.*.order_item_id' => 'required|integer|distinct', 'items.*.quantity' => 'required|integer|min:1|max:100000'])->validate();
        $orderId = CnPackage::findOrFail($packageId)->order_id;

        return DB::transaction(function () use ($orderId, $packageId, $actorId, $data) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $orderId);
            $detail = OrderConsignmentDetail::where('order_id', $orderId)->firstOrFail();
            $package = CnPackage::lockForUpdate()->findOrFail($packageId);
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
            abort_unless((int) $package->order_id === (int) $orderId && $order->service_order_kind === 'consignment'
                && (int) $package->warehouse_id === (int) $detail->cn_warehouse_id && $package->received_at, 422, 'Kiện không khớp đơn/kho hoặc chưa được tiếp nhận.');
            abort_if($package->batchPackages()->exists(), 409, 'Kiện đã gom lô, không sửa xác minh trực tiếp.');
            $items = [];
            foreach ($data['items'] as $row) {
                abort_unless($order->items()->whereKey($row['order_item_id'])->where('quantity', '>', 0)->exists(), 422, 'Sản phẩm ngoài khai báo đang áp dụng.');
                $items[(int) $row['order_item_id']] = (int) $row['quantity'];
            }
            $actual = $package->packageItems()->get()->groupBy('order_item_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
            ksort($items);
            ksort($actual);
            $recordedInitialCounts = false;
            if ($actual === []) {
                abort_if(DB::table('consignment_receipt_verifications')->where('cn_package_id', $packageId)->exists()
                    || DB::table('order_service_tasks')->where('cn_package_id', $packageId)->whereNotIn('status', ['waiting', 'incident', 'cancelled'])->exists(),
                    409, 'Kiện đã có lịch sử xác minh/thực hiện; cần xử lý ngoại lệ trước khi ghi số lượng.');
                // These are explicitly entered physical counts with staff evidence, never tracking declarations.
                foreach ($items as $itemId => $quantity) {
                    $package->packageItems()->create(['order_item_id' => $itemId, 'quantity' => $quantity]);
                }
                $actual = $items;
                $recordedInitialCounts = true;
            }
            abort_unless($items === $actual, 422, 'Xác minh phải khớp số lượng thực tế trong kiện, không dùng số khai báo để thay thế.');
            DB::table('consignment_receipt_verifications')->updateOrInsert(['cn_package_id' => $packageId], ['order_id' => $orderId,
                'verified_items' => json_encode($items, JSON_THROW_ON_ERROR), 'status' => 'verified', 'evidence' => $data['evidence'],
                'verified_by' => $actorId, 'verified_at' => now(), 'updated_at' => now()]);
            app(ValueAddedService::class)->mapPackage($package);
            if ($package->order_tracking_id) $this->snapshotIntake($package, $actorId);
            $state = app(ConsignmentReadiness::class)->inspect($order);
            $detail->update(['assembled_at' => $state['received_all'] ? now() : null]);
            app(\App\Services\Orders\ConsignmentNotifications::class)->send($order, 'verified:'.$packageId.':'.hash('sha256', json_encode($items)),
                $state['received_all'] ? 'Đã nhận đủ hàng '.$order->order_code : 'Đã nhận một phần hàng '.$order->order_code,
                $state['received_all'] ? 'Kho đã xác minh đủ từng sản phẩm trong khai báo.' : 'Kho đã xác minh kiện #'.$packageId.'. Bạn có thể xem số lượng còn thiếu trong chi tiết đơn.',
                ['cn_package_id' => $packageId, 'received_all' => $state['received_all']]);
            AuditLog::create(['user_id' => $actorId, 'action' => 'consignment_receipt_verified', 'entity_type' => 'CnPackage', 'entity_id' => $packageId,
                'after_data' => ['items' => $items, 'initial_physical_counts_recorded' => $recordedInitialCounts,
                    'evidence' => $data['evidence'], 'received_all' => $state['received_all']], 'created_at' => now()]);

            return $state;
        }, 3);
    }

    public function measure(int $packageId, int $actorId, array $input): CnPackageMeasurement
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make($input, ['idempotency_key' => 'required|uuid', 'stage' => 'required|in:initial,before_service,after_shock,after_wood,final',
            'weight_kg' => 'required|decimal:0,6|gt:0|max:999999', 'length_cm' => 'required|decimal:0,6|gt:0|max:99999',
            'width_cm' => 'required|decimal:0,6|gt:0|max:99999', 'height_cm' => 'required|decimal:0,6|gt:0|max:99999',
            'service_task_id' => 'nullable|integer', 'reason' => 'required|string|min:5|max:2000'])->validate();
        $orderId = CnPackage::findOrFail($packageId)->order_id;

        return DB::transaction(function () use ($orderId, $packageId, $actorId, $data) {
            Order::lockForUpdate()->findOrFail($orderId);
            \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $orderId);
            $package = CnPackage::lockForUpdate()->findOrFail($packageId);
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
            abort_unless((int) $package->order_id === (int) $orderId && $package->received_at, 422, 'Kiện chưa được tiếp nhận đúng đơn.');
            abort_if($package->batchPackages()->exists(), 409, 'Kiện đã gom lô, không sửa cân đo trực tiếp.');
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if ($prior = CnPackageMeasurement::where('idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless((int) $prior->cn_package_id === $packageId && $prior->request_hash === $hash, 409, 'Mã cân đo đã dùng với nội dung khác.');

                return $prior;
            }
            if ($data['stage'] !== 'initial') {
                if ($package->order_tracking_id && $package->order?->service_order_kind === 'consignment') {
                    $this->snapshotIntake($package, $actorId);
                    if ($data['stage'] === 'final') {
                        $state = $this->packageState($package->order, $packageId);
                        abort_unless($state['verification'] && ! in_array($state['status'], ['incident', 'service'], true),
                            422, 'Cần xác minh hàng, xử lý sự cố và hoàn thành công việc trước khi cân cuối.');
                        abort_if(\App\Services\Orders\ConsignmentPilot::financeHeld($package->order)
                            && \App\Models\OrderServiceTask::where('cn_package_id', $packageId)->where('status', 'in_progress')->exists(),
                            409, \App\Services\Orders\ConsignmentPilot::MESSAGE);
                    }
                }
                abort_unless(CnPackageMeasurement::where('cn_package_id', $packageId)->where('stage', 'initial')->exists(), 422, 'Cần lưu thông số ban đầu trước.');
            } else {
                abort_if(CnPackageMeasurement::where('cn_package_id', $packageId)->where('stage', 'initial')->exists(), 409, 'Không ghi đè cân đo ban đầu.');
            }
            if ($data['service_task_id'] ?? null) {
                abort_unless(DB::table('order_service_tasks')->where('id', $data['service_task_id'])->where('cn_package_id', $packageId)->exists(), 422, 'Nhiệm vụ không thuộc kiện.');
            }
            // Same transport policy as CrossBorderWeight. Tariff-specific divisors are used only for VAS pricing.
            if ($data['stage'] === 'final') app(\App\Services\Fees\ValueAddedService::class)->assertFinalMeasurementAllowed($packageId, $data);
            $values = app(QuantityFeeCalculator::class)->measurements(array_map(fn ($v) => (string) $v, collect($data)->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm'])->all()), '6000');
            $measurement = CnPackageMeasurement::create(collect($data)->only(['idempotency_key', 'stage', 'weight_kg', 'length_cm', 'width_cm', 'height_cm', 'service_task_id', 'reason'])->all()
                + ['cn_package_id' => $packageId, 'volume_m3' => $values['m3'], 'volumetric_kg' => $values['volumetric_kg'], 'chargeable_kg' => $values['chargeable_kg'],
                    'volumetric_divisor' => '6000', 'policy_version' => 'cross-border-cm6000-v1', 'measured_by' => $actorId, 'measured_at' => now(), 'request_hash' => $hash]);
            if ($data['stage'] === 'final') {
                app(\App\Services\Fees\ValueAddedService::class)->finalizeAfterMeasurement($measurement, $actorId);
                $package->update(['weight' => $data['weight_kg'], 'actual_length' => $data['length_cm'], 'actual_width' => $data['width_cm'], 'actual_height' => $data['height_cm'],
                    'volume' => $values['m3'], 'volumetric_weight' => $values['volumetric_kg'], 'chargeable_weight' => $values['chargeable_kg']]);
                $order = Order::findOrFail($orderId);
                app(\App\Services\Orders\ConsignmentNotifications::class)->send($order, 'final-measurement:'.$measurement->id,
                    'Đã cân đo cuối kiện #'.$packageId, 'Thông số cuối đã được ghi nhận; cọc vận chuyển được tính sau khi toàn đơn đủ điều kiện.', ['cn_package_id' => $packageId]);
            }
            AuditLog::create(['user_id' => $actorId, 'action' => 'package_measurement_recorded', 'entity_type' => 'CnPackageMeasurement', 'entity_id' => $measurement->id,
                'after_data' => $measurement->toArray(), 'created_at' => now()]);

            return $measurement;
        }, 3);
    }

    public function finish(int $packageId, int $actorId): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $orderId = CnPackage::findOrFail($packageId)->order_id;
        return DB::transaction(function () use ($packageId, $orderId, $actorId) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $package = CnPackage::lockForUpdate()->findOrFail($packageId);
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
            abort_unless($order->service_order_kind === 'consignment' && (int) $package->order_id === (int) $orderId
                && ! in_array($order->status, ['cancelled', 'completed'], true), 422, 'Kiện không thuộc đơn ký gửi đang xử lý.');
            $state = $this->packageState($order, $packageId);
            if ($state['status'] === 'done' && $state['completed_at']) return $state;
            \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $orderId);
            abort_if($package->batchPackages()->exists(), 409, 'Kiện đã gom lô.');
            abort_unless(in_array($state['status'], ['finish', 'done'], true), 422, 'Kiện chưa đủ điều kiện hoàn tất xử lý.');
            if (! $state['final']) {
                abort_if($state['needs_measurement'], 422, 'Cần ghi nhận thông số cuối thực tế.');
                $this->snapshotIntake($package, $actorId);
                $this->measure($packageId, $actorId, collect($state['intake'])
                    ->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm'])->map(self::measurementInput(...))->all()
                    + ['stage' => 'final', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                        'reason' => 'Xác nhận sử dụng thông số nhập kho, kiện giữ nguyên quy cách.']);
                $state = $this->packageState($order, $packageId);
            }
            abort_unless($state['final'] && in_array($state['status'], ['finish', 'done'], true), 422, 'Thông số cuối chưa hợp lệ.');
            AuditLog::create(['user_id' => $actorId, 'action' => ConsignmentAssembly::COMPLETED, 'entity_type' => 'CnPackage',
                'entity_id' => $packageId, 'after_data' => ['order_id' => $orderId, 'fingerprint' => $state['fingerprint'],
                    'measurement_id' => $state['final']->id], 'created_at' => now()]);
            return $this->packageState($order, $packageId);
        }, 3);
    }

    public function snapshotIntake(CnPackage $package, int $actorId): void
    {
        $values = ConsignmentAssembly::intake($package);
        if (! ConsignmentAssembly::validDimensions($values)
            || CnPackageMeasurement::where('cn_package_id', $package->id)->where('stage', 'initial')->exists()) return;
        $this->measure((int) $package->id, $actorId, array_map(self::measurementInput(...), $values)
            + ['stage' => 'initial', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                'reason' => 'Lưu thông số đã ghi nhận trên phiếu nhập kho.']);
    }

    private static function measurementInput(mixed $value): string
    {
        $decimal = (string) $value;
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }

    public function packageState(Order $order, int $packageId): array
    {
        $state = collect(app(ConsignmentReadiness::class)->inspect($order)['assembly']['packages'])->firstWhere('id', $packageId);
        abort_unless($state, 422, 'Kiện chưa được tiếp nhận đúng đơn.');
        return $state;
    }
}
