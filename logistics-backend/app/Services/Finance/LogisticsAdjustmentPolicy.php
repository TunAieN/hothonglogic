<?php

namespace App\Services\Finance;

use App\Models\Order;
use App\Models\PaymentVoucher;

/** Source-scoped fee reductions routed through the existing Support approval and posting flow. */
final class LogisticsAdjustmentPolicy
{
    public function preview(Order $order, array $entries): array
    {
        abort_if($entries === [], 422, 'Chọn cấu phần cước hoặc dịch vụ có căn cứ.');
        $engine = app(PaymentAllocationService::class);
        $lines = [];
        $basis = [];
        foreach ($entries as $entry) {
            $voucher = PaymentVoucher::where('customer_id', $order->customer_id)->whereNull('cancelled_at')->findOrFail($entry['voucher_id']);
            abort_unless($voucher->financial_version, 409, 'Phiếu chưa có phân bổ tin cậy.');
            $key = $entry['component_key'];
            $component = $engine->components($voucher)[$key] ?? null;
            abort_unless($component && (int) $component['order_id'] === (int) $order->id
                && in_array($component['component_type'], ['international_freight', 'weight_fee', 'shipping_fee', 'vas_fee', 'surcharge', 'domestic_shipping_fee', 'storage_fee'], true), 422, 'Cấu phần không thuộc phí logistics của đơn.');
            $unique = $voucher->id.':'.$key;
            abort_if(isset($basis[$unique]), 422, 'Không lặp cấu phần trong phương án.');
            $amount = (int) $entry['amount_vnd'];
            abort_unless($amount > 0 && $amount <= $component['amount_vnd'], 409, 'Giảm vượt nghĩa vụ còn lại của cấu phần.');
            if ($voucher->isDeposit()) {
                abort_if($voucher->voucher_type !== 'shipping_deposit' || (int) $engine->position($voucher)['transferred_vnd'] !== 0, 409, 'Cọc đã chuyển quyết toán; giảm trên phiếu quyết toán gốc.');
            }
            $basis[$unique] = ['snapshot_hash' => $voucher->financial_snapshot['snapshot_hash'], 'remaining' => $component['amount_vnd']];
            $lines[] = ['order_id' => $order->id, 'order_item_id' => null, 'service_charge_id' => $component['service_charge_id'] ?? null,
                'payment_voucher_item_id' => $component['payment_voucher_item_id'] ?? null, 'component_type' => $component['component_type'],
                'reduction_kind' => 'special', 'affected_quantity' => 0, 'eligible_goods_vnd' => 0, 'amount_vnd' => $amount,
                'calculation_snapshot' => ['source_voucher_id' => $voucher->id, 'component_key' => $key,
                    'original_snapshot_hash' => $voucher->financial_snapshot['snapshot_hash'], 'available_before_vnd' => $component['amount_vnd']]];
        }
        ksort($basis);
        return ['order_id' => $order->id, 'policy_reason' => 'logistics_fee_reduction', 'items' => $lines,
            'total_amount_vnd' => array_sum(array_column($lines, 'amount_vnd')), 'goods_reduction_vnd' => 0,
            'fee_reduction_vnd' => array_sum(array_column($lines, 'amount_vnd')), 'history_hash' => FinancialCommandService::hash($basis)];
    }
}
