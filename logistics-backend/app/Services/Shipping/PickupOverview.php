<?php

namespace App\Services\Shipping;

use App\Models\{Order, PaymentVoucher, VnPackage};
use Illuminate\Support\Facades\DB;

final class PickupOverview
{
    /** Project the order's own parcels only, even if one task groups several orders. */
    public function forOrder(int $customer, int $id, array $passes): ?array
    {
        if (!$passes) return null;
        $order = Order::where('customer_id', $customer)->findOrFail($id);
        $cn = $order->cnPackages()->get(['id', 'order_tracking_id']);
        $vn = VnPackage::whereIn('cn_package_id', $cn->modelKeys())->get();
        $ready = DB::table('export_items as i')->join('exports as e', 'e.id', '=', 'i.export_id')
            ->join('shipping_tasks as t', 't.id', '=', 'e.shipping_task_id')
            ->where('e.customer_id', $customer)->where('e.status', 'pending')
            ->where('t.status', PickupDispatch::READY)->where('t.delivery_method', PickupDispatch::METHOD)
            ->whereIn('t.id', array_column($passes, 'id'))->whereIn('i.vn_package_id', $vn->modelKeys())
            ->distinct()->pluck('i.vn_package_id');
        if ($ready->isEmpty()) return null;

        $trackings = $order->orderTrackings()->where('status','!=','cancelled')->pluck('id');
        $allReady = $trackings->diff($cn->pluck('order_tracking_id'))->isEmpty()
            && $cn->pluck('id')->diff($vn->pluck('cn_package_id'))->isEmpty()
            && $vn->pluck('id')->diff($ready)->isEmpty();

        // Resolve direct, grouped and package-linked vouchers once, using the financial position accessor.
        $linked = DB::table('payment_voucher_packages')->where('order_id', $id)->pluck('payment_voucher_id')
            ->merge($vn->pluck('payment_voucher_id'))->filter()->unique();
        $vouchers = PaymentVoucher::where('customer_id', $customer)
            ->where(fn($q) => $q->where('order_id', $id)->orWhereIn('id', $linked))
            ->whereNull('cancelled_at')->whereNotIn('status', [PaymentVoucher::STATUS_CANCELLED, PaymentVoucher::STATUS_DRAFT])
            ->get();
        $open = $vouchers->contains(fn($v) => $v->remaining_amount > 0);
        $covered = $vn->every(fn($p) => $p->payment_voucher_id && $vouchers->contains('id', $p->payment_voucher_id));
        $settled = $covered && $vouchers->every(fn($v) => $v->status === PaymentVoucher::STATUS_PAID && $v->remaining_amount == 0);
        $payment = $open ? ($vouchers->contains(fn($v) => $v->paid_amount > 0) ? 'partial' : 'unpaid')
            : ($settled ? ($allReady ? 'paid' : 'current') : 'review');

        return ['all_ready'=>$allReady, 'payment'=>$payment];
    }
}
