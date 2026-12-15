<?php

namespace App\Services\Payments;

use App\Models\PaymentVoucher;
use Illuminate\Support\Collection;

class SettledPaymentSummaryService
{
    public function summarize(Collection $vouchers, float $codAmount = 0): array
    {
        $vouchers = $vouchers->filter()->unique('id')->values();
        $items = $vouchers->flatMap->items->unique('id')->values();
        $component=fn(string $type)=>(float)$vouchers->sum(fn(PaymentVoucher $v)=>$v->financial_version
            ? ($v->financial_position['component_obligation_vnd'][$type] ?? $v->items->where('item_type',$type)->sum('amount'))
            : $v->items->where('item_type',$type)->sum('amount'));
        $projected=fn(string $key,string $legacy)=>(float)$vouchers->sum(fn(PaymentVoucher $v)=>$v->financial_version ? ($v->financial_position[$key] ?? $v->{$legacy}) : $v->{$legacy});

        return [
            'product_total' => $component('order_amount'),
            'purchase_fee_total'=>$component('purchase_fee'),
            'weight_shipping_total' => $component('weight_fee'),
            'domestic_shipping_total' => $component('domestic_shipping'),
            'surcharge_total' => $component('surcharge'),
            'settled_total' => $projected('net_obligation_vnd','subtotal'),
            'deposit_applied' => $projected('deposit_applied_vnd','deposit_applied'),
            'customer_credit_applied' => $projected('wallet_credit_applied_vnd','customer_credit_applied'),
            'payment_after_deposit' => $projected('net_payable_vnd','total_amount'),
            'paid_amount' => $projected('net_paid_vnd','paid_amount'),
            'cod_amount' => $codAmount,
            'remaining_amount' => (float) $vouchers->sum('remaining_amount'),
            'status' => $vouchers->isNotEmpty() && $vouchers->every(fn (PaymentVoucher $voucher) => $voucher->status === PaymentVoucher::STATUS_PAID && (float) $voucher->remaining_amount <= 0)
                    ? 'paid'
                    : 'unpaid',
        ];
    }
}
