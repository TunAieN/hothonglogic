<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\OrderConsignmentDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConsignmentScope
{
    public static function assertUnfunded(?int $orderId): void
    {
        if (! $orderId || ! Schema::hasColumn('order_consignment_details', 'shipping_deposit_voucher_id')) return;
        $detail = OrderConsignmentDetail::where('order_id', $orderId)->first();
        if ($detail && ($detail->warehouse_snapshot['pilot'] ?? false)) {
            $status = \App\Models\Order::whereKey($orderId)->value('status');
            abort_if($status === 'cancelled', 409, ConsignmentPilot::LEGACY_MESSAGE);
        }
        abort_if($detail && \App\Services\Payments\ConsignmentShippingDeposit::hasZeroPolicy($detail), 409, 'Phạm vi đã khóa theo chính sách không yêu cầu cọc; xử lý thay đổi qua hỗ trợ.');
        if (! $detail?->shipping_deposit_voucher_id) return;
        $voucher = \App\Models\PaymentVoucher::findOrFail($detail->shipping_deposit_voucher_id);
        abort_unless($voucher->cancelled_at && (int) $voucher->paid_amount === 0, 409, 'Phạm vi đã khóa vào phiếu cọc vận chuyển; cần xử lý nghĩa vụ cũ qua hỗ trợ trước khi thay đổi.');
    }

    public static function assertPackageMutable(int $packageId): void
    {
        self::assertUnfunded((int) CnPackage::whereKey($packageId)->value('order_id'));
    }

    public function matchesConfirmed(OrderConsignmentDetail $detail): bool
    {
        $current = $this->fingerprint((int) $detail->order_id);
        $original = (string) $detail->confirmed_scope_hash;
        if (hash_equals($original, $current)) {
            return true;
        }
        return filled($original) && $detail->shipping_deposit_voucher_id
            && AuditLog::where('entity_type', 'Order')->where('entity_id', $detail->order_id)
                ->where('action', 'consignment_deposit_scope_preserved')
                ->where('after_data->voucher_id', $detail->shipping_deposit_voucher_id)
                ->where('after_data->original_scope_hash', $original)
                ->where('after_data->current_scope_hash', $current)->exists();
    }

    public function fingerprint(int $orderId, ?int $declarationVersion = null): string
    {
        $detail = OrderConsignmentDetail::where('order_id', $orderId)->firstOrFail();
        $packages = CnPackage::with('packageItems')->where('order_id', $orderId)->orderBy('id')->get();
        $measurements = DB::table('cn_package_measurements')->whereIn('cn_package_id', $packages->modelKeys())->orderBy('id')->get();
        $requests = DB::table('order_service_requests')->where('order_id', $orderId)->orderBy('id')->get(['id', 'rate_card_id', 'scope', 'item_ids', 'status']);
        $tasks = DB::table('order_service_tasks')->whereIn('request_id', $requests->pluck('id'))->orderBy('id')->get(['id', 'request_id', 'cn_package_id', 'status', 'actual_quantity', 'amount_vnd']);
        $verified = DB::table('consignment_receipt_verifications')->where('order_id', $orderId)->orderBy('cn_package_id')->get(['cn_package_id', 'status', 'verified_items']);
        return \App\Services\Finance\FinancialCommandService::hash([
            'order_id' => $orderId, 'declaration_version' => $declarationVersion ?? $detail->declaration_version,
            'route_id' => $detail->route_id, 'transport_service_id' => $detail->transport_service_id,
            'warehouses' => [$detail->cn_warehouse_id, $detail->vn_warehouse_id],
            'items' => DB::table('order_items')->where('order_id', $orderId)->orderBy('id')->get(['id', 'quantity', 'product_name'])->toArray(),
            'packages' => $packages->map(fn ($p) => ['id' => $p->id, 'warehouse_id' => $p->warehouse_id,
                'transport' => $p->only(['cross_border_service_id', 'service_snapshot']),
                'items' => $p->packageItems->sortBy('id')->map->only(['order_item_id', 'quantity'])->values()->all()])->all(),
            'measurements' => $measurements->toArray(), 'requests' => $requests->toArray(), 'tasks' => $tasks->toArray(), 'verifications' => $verified->toArray(),
        ]);
    }
}
