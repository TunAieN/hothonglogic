<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\VnPackage;
use App\Services\Finance\PaymentAllocationService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConsignmentDelivery
{
    /** Reconcile persisted delivery and financial facts; never infer a handover from payment alone. */
    public function synchronize(array $vnPackageIds): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        if (! Schema::hasTable('order_consignment_details') || $vnPackageIds === []) return [];
        $cnIds = VnPackage::whereIn('id', $vnPackageIds)->pluck('cn_package_id');
        $orderIds = CnPackage::whereIn('id', $cnIds)->whereNotNull('order_id')
            ->orderBy('order_id')->distinct()->pluck('order_id');
        return DB::transaction(function () use ($orderIds) {
            $completed = [];
            foreach ($orderIds as $orderId) {
                $order = Order::lockForUpdate()->findOrFail($orderId);
                if (in_array($order->status, ['cancelled', 'refunded', 'returned', 'completed', 'delivered'], true)) continue;
                $consignment = $order->service_order_kind === 'consignment';
                if ($consignment) {
                    $state = app(ConsignmentReadiness::class)->inspect($order);
                    if (! $state['ready_for_deposit']) continue;
                    $packageIds = $state['package_ids'];
                } else {
                    $packageIds = $this->receivedPurchasePackageIds($order);
                    if ($packageIds === []) continue;
                }
                $packages = VnPackage::with('receipt')->whereIn('cn_package_id', $packageIds)->orderBy('id')->lockForUpdate()->get();
                if ($packages->count() !== count($packageIds) || $packages->pluck('cn_package_id')->unique()->count() !== $packages->count()
                    || $packages->contains(fn ($p) => $p->delivery_status !== 'delivered' || $p->payment_status !== 'paid'
                        || ! $p->received_at || $p->receipt?->status !== 'confirmed' || ! $p->payment_voucher_id)) continue;
                $voucherIds = $packages->pluck('payment_voucher_id')->unique();
                $vouchers = PaymentVoucher::with('packages')->whereIn('id', $voucherIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                if ($vouchers->count() !== $voucherIds->count() || $vouchers->contains(fn ($v) => $v->voucher_type !== 'shipping'
                    || $v->cancelled_at || (int) $v->customer_id !== (int) $order->customer_id
                    || ($v->financial_version
                        ? (int) app(PaymentAllocationService::class)->position($v)['remaining_vnd'] !== 0
                        : ($consignment || $v->status !== PaymentVoucher::STATUS_PAID || $v->remaining_amount !== 0.0)))) continue;
                if (! $consignment && $packages->contains(fn ($package) => ! $vouchers[$package->payment_voucher_id]->packages->contains(
                    fn ($line) => (int) $line->order_id === (int) $orderId && (int) $line->vn_package_id === (int) $package->id
                ))) continue;
                $order->update(['status' => 'completed']);
                AuditLog::create(['user_id' => Auth::id(), 'action' => $consignment ? 'consignment_delivery_completed' : 'purchase_delivery_completed',
                    'entity_type' => 'Order', 'entity_id' => $order->id,
                    'after_data' => ['vn_package_ids' => $packages->modelKeys(), 'voucher_ids' => $vouchers->modelKeys(), 'remaining_vnd' => 0], 'created_at' => now()]);
                $completed[] = $order->id;
            }
            return $completed;
        }, 3);
    }

    private function receivedPurchasePackageIds(Order $order): array
    {
        if (! in_array($order->service_order_kind, ['purchase', null], true)
            || ! in_array($order->status, ['receiving', 'shipped', 'arrived_vn', 'delivering'], true)) return [];

        $order->load(['items', 'taobaoPurchaseOrders.items', 'cnPackages.packageItems']);
        $expected = $order->items->pluck('quantity', 'id')->map(fn ($quantity) => (int) $quantity)->sortKeys()->all();
        $purchased = $order->taobaoPurchaseOrders->where('status', 'confirmed')->flatMap->items
            ->groupBy('order_item_id')->map(fn ($lines) => (int) $lines->sum('quantity'))->sortKeys()->all();
        if ($expected === [] || $purchased !== $expected || $order->cnPackages->isEmpty()
            || $order->cnPackages->contains(fn ($package) => ! $package->received_at || $package->packageItems->isEmpty())) return [];

        $received = $order->cnPackages->flatMap->packageItems
            ->groupBy('order_item_id')->map(fn ($lines) => (int) $lines->sum('quantity'))->sortKeys()->all();

        return $received === $expected ? $order->cnPackages->modelKeys() : [];
    }
}
