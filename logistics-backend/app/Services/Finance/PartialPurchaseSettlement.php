<?php

namespace App\Services\Finance;

use App\Models\OrderServiceRequest;
use App\Models\PaymentVoucher;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Opt-in for purchases with VAS: immutable quantities and cumulative VND allocation. */
final class PartialPurchaseSettlement
{
    public function quote(Collection $packages, ?Collection $taxScope = null): ?array
    {
        $orders = $taxScope ?? $packages->map(fn ($p) => $p->cnPackage?->order)->filter()->unique('id');
        if ($taxScope === null && (! Schema::hasTable('order_service_requests')
            || $orders->contains(fn ($o) => $o->service_order_kind === 'consignment')
            || ! OrderServiceRequest::whereIn('order_id', $orders->modelKeys())->exists())) return null;
        $orders = $orders->where('service_order_kind', '!=', 'consignment');
        if ($orders->isEmpty()) return null;
        $purchaseItems = $orders->loadMissing('items')->flatMap(fn ($order) => $order->items)->keyBy('id');
        $consignmentItems = $taxScope?->where('service_order_kind', 'consignment')->loadMissing('items')
            ->flatMap(fn ($order) => $order->items)->keyBy('id') ?? collect();
        $packages->loadMissing('cnPackage.packageItems');
        $selected = [];
        foreach ($packages as $package) {
            abort_if($package->cnPackage->packageItems->isEmpty(), 422, 'Quyết toán từng phần cần số lượng thực tế từng sản phẩm trong kiện.');
            foreach ($package->cnPackage->packageItems as $item) {
                if ($consignmentItems->has($item->order_item_id)) continue;
                abort_unless($purchaseItems->has($item->order_item_id), 409, 'Kiện chứa hàng ngoài phạm vi đơn quyết toán.');
                $selected[$item->order_item_id] = ($selected[$item->order_item_id] ?? 0) + $item->quantity;
            }
        }
        $previous = PaymentVoucher::with('items')->where('customer_id', $orders->first()->customer_id)->whereNotIn('voucher_type', ['deposit', 'shipping_deposit'])
            ->whereNull('cancelled_at')->where(function ($scope) use ($orders, $taxScope) {
                $scope->whereHas('packages', fn ($q) => $q->whereIn('order_id', $orders->modelKeys()));
                if ($taxScope !== null) $scope->orWhereHas('items', fn ($q) => $q->where('item_type', 'import_duty')->whereIn('metadata->order_id', $orders->modelKeys()));
            })->get();
        $already = [];
        $legacyUsed = [];
        foreach ($previous as $voucher) {
            $goods = $voucher->items->firstWhere('item_type', 'order_amount');
            $prior = $voucher->financial_version ? $voucher->financial_snapshot['components'] : ($goods?->metadata['partial_goods_components'] ?? null);
            abort_if($prior === null, 409, 'Phiếu lịch sử chưa có phân bổ; đối soát trước khi quyết toán tiếp.');
            foreach ($goods?->metadata['legacy_deposits_by_order'] ?? [] as $orderId => $amount) {
                $legacyUsed[$orderId] = ($legacyUsed[$orderId] ?? 0) + $amount;
            }
            foreach ($prior as $component) {
                if (($component['component_type'] ?? 'order_amount') !== 'order_amount') continue;
                $id = $component['order_item_id'];
                $already[$id] ??= ['quantity' => 0, 'amount_vnd' => 0];
                $already[$id]['quantity'] += $component['quantity'];
                $already[$id]['amount_vnd'] += $component['amount_vnd'];
            }
        }
        $components = [];
        $cny = BigDecimal::zero();
        foreach ($orders as $order) {
            if ($taxScope === null || $order->financial_policy_version) {
                abort_unless($order->exchange_rate_locked_at && $order->financial_policy_version, 409, 'Quyết toán từng phần cần giá và chính sách tài chính đã khóa.');
            } else {
                abort_unless($order->items->sum('subtotal_vnd') === $order->product_total_vnd, 409, 'Chi tiết tiền hàng chưa khớp với đơn mua hộ.');
            }
            foreach ($order->items()->get() as $item) {
                $quantity = $selected[$item->id] ?? 0;
                if ($quantity === 0) continue;
                $prior = $already[$item->id] ?? ['quantity' => 0, 'amount_vnd' => 0];
                abort_if($quantity + $prior['quantity'] > $item->quantity, 409, 'Số lượng quyết toán vượt sản phẩm gốc.');
                $target = BigDecimal::of($item->subtotal_vnd)->multipliedBy($quantity + $prior['quantity'])->dividedBy($item->quantity, 0, RoundingMode::HALF_UP)->toInt();
                $amount = $target - $prior['amount_vnd'];
                abort_if($amount < 0, 409, 'Lịch sử phân bổ tiền hàng cần đối soát.');
                $key = FinancialSnapshotFactory::goodsKey($order->id, $item->id);
                $components[$key] = ['order_id' => $order->id, 'order_item_id' => $item->id, 'quantity' => $quantity, 'amount_vnd' => $amount,
                    'original_quantity' => $item->quantity, 'original_subtotal_vnd' => $item->subtotal_vnd, 'previous_quantity' => $prior['quantity'], 'previous_amount_vnd' => $prior['amount_vnd']];
                $cny = $cny->plus(BigDecimal::of($item->price_cny)->multipliedBy($quantity));
            }
        }
        abort_if(array_sum(array_column($components, 'quantity')) !== array_sum($selected), 422, 'Kiện chứa sản phẩm ngoài tập đơn quyết toán.');
        $deposit = 0;
        $availableByKey = [];
        $legacyDeposits = [];
        $legacySources = [];
        foreach (PaymentVoucher::whereIn('order_id', $orders->modelKeys())->where('voucher_type', 'deposit')->whereNull('cancelled_at')->where('paid_amount', '>', 0)->get() as $voucher) {
            if (! $voucher->financial_version) {
                abort_unless($taxScope !== null && ! $orders->find($voucher->order_id)?->financial_policy_version,
                    409, 'Cọc lịch sử chưa có phân bổ tin cậy.');
                $legacySources[$voucher->order_id] = ($legacySources[$voucher->order_id] ?? 0) + (int) $voucher->paid_amount;
                continue;
            }
            foreach (app(PaymentAllocationService::class)->availableRows($voucher) as $entry) {
                $key = $entry['allocation']->component_key;
                $availableByKey[$key] = ($availableByKey[$key] ?? 0) + $entry['available_vnd'];
            }
        }
        foreach ($components as $key => $component) $deposit += min($component['amount_vnd'], $availableByKey[$key] ?? 0);
        if ($taxScope !== null) foreach ($orders as $order) {
            if ($order->financial_policy_version || (! $order->deposit_paid_amount_vnd && ! isset($legacySources[$order->id]))) continue;
            abort_unless((int) $order->deposit_paid_amount_vnd === ($legacySources[$order->id] ?? 0), 409, 'Cọc trên đơn chưa khớp phiếu gốc.');
            $goods = collect($components)->where('order_id', $order->id)->sum('amount_vnd');
            $legacyDeposits[$order->id] = min($goods, max(0, (int) $order->deposit_paid_amount_vnd - ($legacyUsed[$order->id] ?? 0)));
        }
        return ['components' => $components, 'product_total_vnd' => array_sum(array_column($components, 'amount_vnd')),
            'product_total_cny' => (string) $cny, 'deposit_applied_vnd' => $deposit + array_sum($legacyDeposits), 'legacy_deposits_by_order' => $legacyDeposits];
    }
}
