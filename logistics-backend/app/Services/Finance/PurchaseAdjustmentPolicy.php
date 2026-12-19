<?php

namespace App\Services\Finance;

use App\Models\{FinancialAdjustmentItem, Order, OrderServiceCharge};
use App\Services\Payments\CustomerLedgerService;

final class PurchaseAdjustmentPolicy
{
    public const REASONS = ['before_purchase_cancel', 'customer_cancel', 'shop_cancel', 'shop_out_of_stock', 'shop_missing', 'shop_wrong', 'staff_wrong', 'customer_exchange', 'special_fee_waiver'];

    public function preview(Order $order, string $reason, array $goods, int $specialFee = 0): array
    {
        abort_unless(FinancialSchema::installed(), 503, 'Thiếu cấu trúc tài chính.');
        abort_unless(in_array($reason, self::REASONS, true), 422, 'Nguyên nhân điều chỉnh không hợp lệ.');
        abort_unless($order->exchange_rate_locked_at, 422, 'Cần dữ liệu sản phẩm và tỷ giá đã khóa.');
        abort_if($specialFee < 0 || ($reason !== 'special_fee_waiver' && $specialFee !== 0), 422, 'Miễn giảm đặc biệt cần phương án riêng được duyệt.');
        abort_if($reason === 'special_fee_waiver' && ($goods !== [] || $specialFee <= 0), 422, 'Phương án miễn phí chỉ gồm khoản phí được duyệt.');
        $money=app(CustomerLedgerService::class);
        $history=FinancialAdjustmentItem::with('adjustment')->where('order_id', $order->id)->whereHas('adjustment', fn ($q) => $q->where('status', 'posted'))->orderBy('id')->get();
        $sign=fn ($item) => $item->adjustment->adjustment_type === 'credit' ? 1 : -1;
        $originals=$order->items()->orderBy('id')->get()->keyBy('id');
        $executed=app(PurchaseExecutionService::class)->inspect($order);
        $seen=[];$lines=[];$eligibleByItem=[];
        foreach ($goods as $entry) {
            $id=(int) ($entry['order_item_id'] ?? 0);
            abort_if(isset($seen[$id]), 422, 'Một sản phẩm không được gửi lặp trong chứng từ.');
            $seen[$id]=true;$item=$originals->get($id);
            abort_unless($item, 422, 'Sản phẩm không thuộc đơn được điều chỉnh.');
            $amount=$money->vnd($entry['amount_vnd'] ?? 0);
            $quantity=filter_var($entry['affected_quantity'] ?? 0, FILTER_VALIDATE_INT);
            abort_unless($amount > 0 && $quantity !== false && $quantity >= 0, 422, 'Giá trị hoặc số lượng bị ảnh hưởng không hợp lệ.');
            $priorGoods=$history->where('component_type', 'order_amount')->where('order_item_id', $id);
            $priorAmount=(int) $priorGoods->sum(fn ($row) => $sign($row)*$row->amount_vnd);
            $priorQuantity=(int) $priorGoods->sum(fn ($row) => $sign($row)*$row->affected_quantity);
            $originalAmount=$money->vnd($item->subtotal_vnd);
            abort_if($amount > $originalAmount-$priorAmount || $quantity > $item->quantity-$priorQuantity, 409, 'Vượt giá trị hoặc số lượng còn được điều chỉnh; không hoàn cùng phần hàng hai lần.');
            $performed=(int) ($executed[$id]['goods_value_vnd'] ?? 0);
            $priorUnperformed=0;
            foreach ($history->where('component_type', 'purchase_fee')->where('reduction_kind', 'policy') as $oldFee) {
                if (in_array($oldFee->adjustment->policy_reason, ['before_purchase_cancel', 'customer_cancel'], true)) {
                    $priorUnperformed+=$sign($oldFee)*(int) ($oldFee->calculation_snapshot['eligible_by_item'][(string) $id] ?? 0);
                }
            }
            $unperformed=max(0, $originalAmount-$performed-$priorUnperformed);
            abort_if($reason === 'before_purchase_cancel' && $amount > $unperformed, 409, 'Phần hàng này đã được thực hiện công mua.');
            $eligible=match ($reason) {
                'customer_cancel', 'before_purchase_cancel' => min($amount, $unperformed),
                'customer_exchange' => 0,
                default => $amount,
            };
            $eligibleByItem[(string) $id]=$eligible;
            $lines[]=['order_id' => $order->id, 'order_item_id' => $id, 'component_type' => 'order_amount', 'reduction_kind' => 'goods',
                'affected_quantity' => $quantity, 'eligible_goods_vnd' => $amount, 'amount_vnd' => $amount,
                'calculation_snapshot' => ['original_goods_vnd' => $originalAmount, 'previous_goods_reductions_vnd' => $priorAmount,
                    'original_quantity' => $item->quantity, 'previous_affected_quantity' => $priorQuantity, 'performed_goods_vnd' => $performed,
                    'eligible_fee_goods_vnd' => $eligible, 'exchange_rate' => (string) $order->exchange_rate,
                    'execution_ids' => $executed[$id]['execution_ids'] ?? [], 'remaining_goods_vnd' => $originalAmount-$priorAmount-$amount]];
        }
        $charge=OrderServiceCharge::where('order_id', $order->id)->where('charge_key', 'PURCHASE:'.$order->id)->first();
        $feeResult=null;
        if ($charge) {
            abort_unless(in_array($charge->status, ['confirmed', 'billed', 'waived'], true), 409, 'Khoản phí không ở trạng thái điều chỉnh được.');
            $priorFee=$history->where('component_type', 'purchase_fee');
            $previousPolicy=(int) $priorFee->where('reduction_kind', 'policy')->sum(fn ($r) => $sign($r)*$r->amount_vnd);
            $previousEligible=(int) $priorFee->where('reduction_kind', 'policy')->sum(fn ($r) => $sign($r)*$r->eligible_goods_vnd);
            $other=$money->vnd($charge->discount_amount_vnd)+(int) $priorFee->where('reduction_kind', 'special')->sum(fn ($r) => $sign($r)*$r->amount_vnd);
            $base=$money->vnd($charge->base_amount_vnd);
            $eligible=array_sum($eligibleByItem);
            abort_if($previousEligible+$eligible > $base, 409, 'Vượt cơ sở tiền hàng còn được giảm phí.');
            $feeResult=app(FinancialMath::class)->feeReduction($previousEligible+$eligible, (string) $charge->percentage, $money->vnd($charge->gross_amount_vnd), $previousPolicy, $other, $charge->calculation_snapshot);
            $delta=$reason === 'special_fee_waiver' ? $specialFee : $feeResult['reduction_vnd'];
            abort_if($delta > $money->vnd($charge->gross_amount_vnd)-$previousPolicy-$other, 409, 'Vượt khoản phí còn được miễn giảm.');
            // Preserve cumulative eligibility even if this slice rounds to zero.
            if ($delta > 0 || $eligible > 0) {
                $lines[]=['order_id' => $order->id, 'order_item_id' => null, 'service_charge_id' => $charge->id,
                    'component_type' => 'purchase_fee', 'reduction_kind' => $reason === 'special_fee_waiver' ? 'special' : 'policy',
                    'affected_quantity' => 0, 'eligible_goods_vnd' => $reason === 'special_fee_waiver' ? 0 : $eligible, 'amount_vnd' => $delta,
                    'calculation_snapshot' => [...$feeResult, 'eligible_by_item' => $eligibleByItem, 'original_fee_vnd' => $money->vnd($charge->gross_amount_vnd),
                        'rate_card_id' => $charge->rate_card_id, 'rate_detail_id' => $charge->rate_detail_id,
                        'rate_card_version' => $charge->calculation_snapshot['version'] ?? $charge->rateCard?->version,
                        'exchange_rate' => (string) $order->exchange_rate, 'original_base_vnd' => $base, 'new_eligible_goods_vnd' => $eligible,
                        'previous_eligible_goods_vnd' => $previousEligible, 'remaining_fee_vnd' => $money->vnd($charge->gross_amount_vnd)-$previousPolicy-$other-$delta]];
            }
        } else {
            abort_if($order->purchase_fee_eligible || $specialFee > 0, 409, 'Không có khoản phí gốc hợp lệ để điều chỉnh.');
        }
        $total=array_sum(array_column($lines, 'amount_vnd'));
        abort_if($total <= 0, 422, 'Phương án không có khoản điều chỉnh giảm hợp lệ.');

        return ['order_id' => $order->id, 'policy_reason' => $reason, 'items' => $lines, 'total_amount_vnd' => $total,
            'goods_reduction_vnd' => array_sum(array_column(array_filter($lines, fn ($r) => $r['component_type'] === 'order_amount'), 'amount_vnd')),
            'fee_reduction_vnd' => array_sum(array_column(array_filter($lines, fn ($r) => $r['component_type'] === 'purchase_fee'), 'amount_vnd')),
            'history_hash' => FinancialCommandService::hash($history->map(fn ($r) => [$r->id, $r->adjustment->adjustment_type, $r->amount_vnd])->all())];
    }
}
