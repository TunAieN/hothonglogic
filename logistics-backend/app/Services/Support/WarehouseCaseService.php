<?php

namespace App\Services\Support;

use App\Models\CnPackage;
use App\Models\SupportCase;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WarehouseCaseService
{
    public function __construct(private SupportCaseService $cases) {}

    public function syncReceipt(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $receipt = VnBatchReceipt::lockForUpdate()->findOrFail($id);
            if (! in_array($receipt->status, ['checking', 'mismatched', 'matched', 'confirmed'], true)) {
                return [];
            }
            $receivedIds = $receipt->packages()->whereNotNull('cn_package_id')->pluck('cn_package_id');
            // A scan in progress is not a confirmed incident. Only the source receipt's
            // discrepancy result may create missing-package cases.
            $missing = in_array($receipt->status, ['mismatched', 'confirmed'], true) && $receipt->total_missing_packages > 0
                ? $receipt->batch->packages()->whereNotIn('cn_packages.id', $receivedIds)->with('order')->get()
                : collect();
            $result = [];
            foreach ($missing as $package) {
                $source = 'vn_missing:'.$id.':'.$package->id;
                $case = SupportCase::where('source_key', $source)->first();
                if (! $case) {
                    $case = $this->cases->create([
                        'type' => 'vn_warehouse', 'category' => 'missing_package',
                        'title' => 'Thiếu kiện trong lô tại kho Việt Nam',
                        'description' => 'Kiện '.$package->tracking_number.' chưa được nhận trong phiếu kho Việt Nam #'.$id.' (lô #'.$receipt->cn_batch_id.'). Cần đối chiếu danh sách dự kiến và scan thực tế.',
                        'source_key' => $source, 'idempotency_key' => (string) Str::uuid(), 'order_id' => $package->order_id,
                        'cn_package_id' => $package->id, 'vn_batch_receipt_id' => $id,
                    ], null, $package->order?->customer_id, null);
                }
                $result[] = $case;
            }
            foreach (SupportCase::where('vn_batch_receipt_id', $id)->get() as $case) {
                $snapshot = ['receipt_status' => $receipt->status, 'cn_batch_id' => $receipt->cn_batch_id, 'still_missing' => ! $receivedIds->contains($case->cn_package_id)];
                $last = $case->actions()->where('action', 'warehouse_updated')->latest('id')->first();
                if (($last?->data ?? []) !== $snapshot) {
                    $this->cases->record($case, 'warehouse_updated', $snapshot, null, null, true);
                }
            }

            return $result;
        });
    }

    public function sync(string $type, int $id): ?SupportCase
    {
        return DB::transaction(function () use ($type, $id) {
            $package = ($type === 'cn_warehouse' ? CnPackage::query() : VnPackage::query())->lockForUpdate()->findOrFail($id);
            $source = $type.':'.$id;
            $case = SupportCase::where('source_key', $source)->lockForUpdate()->first();
            $case ??= SupportCase::where('type', $type)->where($type === 'cn_warehouse' ? 'cn_package_id' : 'vn_package_id', $id)->where('category', $type === 'cn_warehouse' ? 'tracking_mismatch' : ($package->inspection_status ?: 'inspection'))->oldest('id')->lockForUpdate()->first();
            $problem = $type === 'cn_warehouse' ? $package->status === 'unmatched' : ($package->error_resolution_status !== 'resolved' && ($package->error_detected_at || in_array($package->inspection_status, ['missing', 'extra', 'mismatched', 'damaged'], true) || $package->requires_item_inspection || $package->exception_reason));
            if (! $case && ! $problem) {
                return null;
            }
            $order = $type === 'cn_warehouse' ? $package->order : $package->cnPackage?->order;
            if (! $case) {
                $case = $this->cases->create([
                    'type' => $type, 'category' => $type === 'cn_warehouse' ? 'tracking_mismatch' : ($package->inspection_status ?: 'inspection'),
                    'title' => $type === 'cn_warehouse' ? 'Xác minh mã vận đơn không khớp' : 'Xác minh sự cố kiểm hàng kho Việt Nam',
                    'description' => 'Sự cố ghi nhận từ kiện #'.$id.'. Bộ phận kho đang xác minh thông tin và bằng chứng. Kết quả sẽ được cập nhật trong hồ sơ này.',
                    'source_key' => $source, 'idempotency_key' => (string) Str::uuid(),
                    'order_id' => $order?->id, ($type === 'cn_warehouse' ? 'cn_package_id' : 'vn_package_id') => $id,
                ], null, $order?->customer_id, null);
            }
            // Linking a previously unmatched parcel happens exclusively in the warehouse service.
            if ($order && ! $case->order_id) {
                $case->update(['order_id' => $order->id, 'customer_id' => $order->customer_id, 'version' => $case->version + 1]);
            }
            $snapshot = $type === 'cn_warehouse'
                ? $package->only(['status', 'tracking_number', 'order_id'])
                : $package->only(['inspection_status', 'item_inspection_status', 'error_resolution_status', 'resolution_result', 'cn_batch_id']);
            if ($type === 'vn_warehouse') {
                $snapshot['item_discrepancies'] = $package->inspectedItems()->orderBy('order_item_id')->get()->map(fn ($item) => $item->only(['order_item_id', 'expected_quantity', 'received_quantity', 'damaged_quantity', 'discrepancy_type', 'received_sku', 'received_variant', 'condition_status']))->all();
            }
            $last = $case->actions()->where('action', 'warehouse_updated')->latest('id')->first();
            if (($last?->data ?? []) !== $snapshot) {
                $this->cases->record($case, 'warehouse_updated', $snapshot, null, null, true);
            }

            return $case;
        });
    }
}
