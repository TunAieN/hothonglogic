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
    public function quote(Collection $packages): ?array
    {
        if (! Schema::hasTable('order_service_requests')) return null;
        $orders = $packages->map(fn ($p) => $p->cnPackage?->order)->filter()->unique('id');
        if ($orders->isEmpty() || $orders->contains(fn ($o) => $o->service_order_kind === 'consignment')
            || ! OrderServiceRequest::whereIn('order_id', $orders->modelKeys())->exists()) return null;
        $packages->loadMissing('cnPackage.packageItems');
        $selected = [];
        foreach ($packages as $package) {
            abort_if($package->cnPackage->packageItems->isEmpty(), 422, 'Quyết toán từng phần cần số lượng thực tế từng sản phẩm trong kiện.');
            foreach ($package->cnPackage->packageItems as $item) $selected[$item->order_item_id] = ($selected[$item->order_item_id] ?? 0) + $item->quantity;
        }
        $previous = PaymentVoucher::with('items')->where('customer_id', $orders->first()->customer_id)->whereNotIn('voucher_type', ['deposit', 'shipping_deposit'])
            ->whereNull('cancelled_at')->whereHas('packages', fn ($q) => $q->whereIn('order_id', $orders->modelKeys()))->get();
        $already = [];
        foreach ($previous as $voucher) {
            abort_unless($voucher->financial_version, 409, 'Phiếu lịch sử chưa có phân bổ; đối soát trước khi quyết toán tiếp.');
            foreach ($voucher->financial_snapshot['components'] as $component) {
                if ($component['component_type'] !== 'order_amount') continue;
                $id = $component['order_item_id'];
                $already[$id] ??= ['quantity' => 0, 'amount_vnd' => 0];
                $already[$id]['quantity'] += $component['quantity'];
                $already[$id]['amount_vnd'] += $component['amount_vnd'];
            }
        }
        $components = [];
        $cny = BigDecimal::zero();
        foreach ($orders as $order) {
            abort_unless($order->exchange_rate_locked_at && $order->financial_policy_version, 409, 'Quyết toán từng phần cần giá và chính sách tài chính đã khóa.');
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
        foreach (PaymentVoucher::whereIn('order_id', $orders->modelKeys())->where('voucher_type', 'deposit')->whereNull('cancelled_at')->where('paid_amount', '>', 0)->get() as $voucher) {
            abort_unless($voucher->financial_version, 409, 'Cọc lịch sử chưa có phân bổ tin cậy.');
            foreach (app(PaymentAllocationService::class)->availableRows($voucher) as $entry) {
                $key = $entry['allocation']->component_key;
                $availableByKey[$key] = ($availableByKey[$key] ?? 0) + $entry['available_vnd'];
            }
        }
        foreach ($components as $key => $component) $deposit += min($component['amount_vnd'], $availableByKey[$key] ?? 0);
        return ['components' => $components, 'product_total_vnd' => array_sum(array_column($components, 'amount_vnd')), 'product_total_cny' => (string) $cny, 'deposit_applied_vnd' => $deposit];
    }
}
