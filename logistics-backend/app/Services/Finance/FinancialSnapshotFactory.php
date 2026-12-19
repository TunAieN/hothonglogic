<?php

namespace App\Services\Finance;

use App\Models\{Order, OrderServiceCharge, PaymentVoucher, PaymentVoucherItem};
use App\Services\Payments\CustomerLedgerService;

final class FinancialSnapshotFactory
{
    public function build(PaymentVoucher $voucher): ?array
    {
        $voucher->loadMissing(['items', 'packages.vnPackage.cnPackage', 'order']);
        if ($voucher->voucher_type === 'shipping_deposit' || $voucher->order?->service_order_kind === 'consignment'
            || $voucher->packages->contains(fn ($p) => $p->vnPackage?->cnPackage?->order?->service_order_kind === 'consignment')) {
            return app(ConsignmentFinancialSnapshot::class)->build($voucher);
        }
        $orderIds=$voucher->voucher_type === 'deposit' ? [$voucher->order_id]
            : $voucher->packages->map(fn ($p) => $p->order_id ?: $p->vnPackage?->cnPackage?->order_id)->filter()->unique()->values()->all();
        $taxOrderIds = $voucher->items->whereIn('item_type', \App\Services\Payments\VoucherImportTax::TYPES)
            ->map(fn ($line) => (int) $line->metadata['order_id'])->all();
        $orderIds = array_values(array_unique([...$orderIds, ...$taxOrderIds]));
        // An order-only settlement has no warehouse packages. Multi-order
        // shipment identity always comes from the package/order links above.
        if ($orderIds === [] && $voucher->order_id) {
            $orderIds=[$voucher->order_id];
        }
        $orders=Order::with('items')->whereIn('id', $orderIds)->orderBy('id')->get();
        $required=$orders->contains(fn ($order) => (bool) $order->financial_policy_version);
        // Only enrolled purchase agreements enter this phase. Enabling the flag
        // must not rewrite the settlement/refund semantics of consignment or old orders.
        if (! $required) {
            return null;
        }
        abort_unless(FinancialSchema::installed(), 503, 'Thiếu cấu trúc phân bổ cho đơn đã tham gia chính sách.');
        $valid=$orders->isNotEmpty() && $orders->count() === count($orderIds)
            && $orders->every(fn ($order) => (int) $order->customer_id === (int) $voucher->customer_id
                && $order->exchange_rate_locked_at && $order->items->isNotEmpty()
                && $order->items->every(fn ($item) => $item->quantity > 0 && $item->subtotal_vnd > 0)
                && $order->items->sum('subtotal_vnd') === $order->product_total_vnd);
        if (! $valid) {
            abort_if($required, 409, 'Không đủ căn cứ order/item đã khóa để phân bổ. Cần đối soát, không tạo phân bổ giả.');
            return null;
        }
        $money=app(CustomerLedgerService::class);
        $components=[];$orderSnapshots=[];
        $goodsLine=$voucher->items->firstWhere('item_type', 'order_amount');
        $partial = $goodsLine?->metadata['partial_goods_components'] ?? null;
        foreach ($orders as $order) {
            $orderSnapshots[(string) $order->id]=['id' => $order->id, 'code' => $order->order_code,
                'original_goods_vnd' => $order->product_total_vnd, 'exchange_rate' => (string) $order->exchange_rate,
                'policy_version' => $order->financial_policy_version];
            foreach ($order->items->sortBy('id') as $item) {
                $key=self::goodsKey($order->id, $item->id);
                if ($partial !== null && ! isset($partial[$key])) continue;
                $components[$key]=['key' => $key, 'order_id' => (int) $order->id, 'order_item_id' => (int) $item->id,
                    'component_type' => 'order_amount', 'payment_voucher_item_id' => $goodsLine?->id,
                    'service_charge_id' => null, 'amount_vnd' => $partial !== null ? $partial[$key]['amount_vnd'] : $money->vnd($item->subtotal_vnd),
                    'quantity' => $partial !== null ? $partial[$key]['quantity'] : $item->quantity, 'description' => $item->product_name];
            }
        }
        if ($voucher->voucher_type !== 'deposit') {
            $valid=$goodsLine && $money->vnd($goodsLine->amount) === ($partial !== null ? array_sum(array_column($partial, 'amount_vnd')) : $orders->sum('product_total_vnd'));
            if (! $valid) {
                abort_if($required, 409, 'Dòng tiền hàng không khớp các order/item gốc.');
                return null;
            }
        }
        $charges=OrderServiceCharge::whereIn('order_id', $orderIds)->where('charge_key', 'like', 'PURCHASE:%')->get()->keyBy('id');
        $packageOrders=$voucher->packages->mapWithKeys(fn ($p) => [$p->id => (int) ($p->order_id ?: $p->vnPackage?->cnPackage?->order_id)])->all();
        $weights=$orders->mapWithKeys(fn ($order) => [(string) $order->id => $order->product_total_vnd])->all();
        if ($voucher->voucher_type === 'deposit') {
            foreach ($charges as $charge) {
                if ($charge->status === 'cancelled') {
                    continue;
                }
                $key=self::feeKey($charge->order_id, $charge->id);
                $components[$key]=['key' => $key, 'order_id' => (int) $charge->order_id, 'order_item_id' => null, 'component_type' => 'purchase_fee',
                    'payment_voucher_item_id' => null, 'service_charge_id' => (int) $charge->id, 'amount_vnd' => $charge->final_amount_vnd,
                    'description' => 'Phí mua hộ đã khóa', 'charge_snapshot' => $charge->calculation_snapshot];
            }
        } else {
            foreach ($voucher->items as $line) {
                if ($line->item_type === 'order_amount' || in_array($line->item_type, PaymentVoucherItem::ADJUSTMENT_TYPES, true)) {
                    continue;
                }
                $amount=$money->vnd($line->amount);
                abort_if($amount < 0, 409, 'Loại khấu trừ chưa có quy tắc phân bổ tin cậy.');
                $sourceChargeId = $line->service_charge_id;
                if ($line->item_type === 'vas_fee') {
                    $taskCharge = \App\Models\OrderServiceChargeLine::with('charge')->findOrFail($line->reference_id);
                    abort_unless((int) $taskCharge->active_voucher_item_id === (int) $line->id && $taskCharge->amount_vnd === $amount, 409, 'Dòng phiếu không khớp phí nhiệm vụ.');
                    $sourceChargeId = $taskCharge->service_charge_id;
                    $shares = [(string) $taskCharge->charge->order_id => $amount];
                } elseif ($line->item_type === 'purchase_fee') {
                    $charge=$charges->get($line->service_charge_id);
                    abort_unless($charge && $charge->final_amount_vnd === $amount, 409, 'Không khớp nguồn phí mua hộ.');
                    $shares=[(string) $charge->order_id => $amount];
                } else {
                    $sourceOrder=$line->metadata['order_id'] ?? ($line->reference_type === 'PaymentVoucherPackage' ? ($packageOrders[$line->reference_id] ?? null) : null);
                    if (! $sourceOrder && $line->reference_type === 'TaobaoPurchaseOrder') {
                        $sourceOrder=\App\Models\TaobaoPurchaseOrder::whereKey($line->reference_id)->value('order_id');
                    }
                    $shares=$sourceOrder ? [(string) $sourceOrder => $amount] : app(FinancialMath::class)->proportion($amount, $weights);
                }
                foreach ($shares as $oid => $share) {
                    abort_unless(isset($orderSnapshots[(string) $oid]), 422, 'Nguồn cấu phần không thuộc tập đơn của phiếu.');
                    $key=$line->item_type === 'purchase_fee' ? self::feeKey($oid, $line->service_charge_id) : 'order:'.$oid.':'.$line->item_type.':line:'.$line->id;
                    $components[$key]=['key' => $key, 'order_id' => (int) $oid, 'order_item_id' => $line->metadata['order_item_id'] ?? null, 'component_type' => $line->item_type,
                        'payment_voucher_item_id' => $line->id, 'service_charge_id' => $sourceChargeId,
                        'amount_vnd' => $share, 'description' => $line->description,
                        'shared_cost_basis' => count($shares) > 1 ? ['method' => 'largest_remainder_locked_goods', 'weights' => $weights] : null];
                }
            }
        }
        ksort($components, SORT_STRING);
        $gross=array_sum(array_column($components, 'amount_vnd'));
        $expected=$voucher->voucher_type === 'deposit' ? $gross
            : $money->vnd($voucher->getRawOriginal('total_amount'))+$money->vnd($voucher->deposit_applied)+$money->vnd($voucher->customer_credit_applied);
        abort_unless($gross === $expected, 409, 'Cấu phần gốc không đối chiếu được với tổng phiếu.');
        $snapshot=['version' => 1, 'voucher_id' => $voucher->id, 'customer_id' => $voucher->customer_id,
            'voucher_type' => $voucher->voucher_type, 'original_payable_vnd' => $money->vnd($voucher->getRawOriginal('total_amount')),
            'original_deposit_applied_vnd' => $money->vnd($voucher->deposit_applied), 'original_credit_applied_vnd' => $money->vnd($voucher->customer_credit_applied),
            'orders' => $orderSnapshots, 'components' => $components, 'original_gross_vnd' => $gross];
        if ($partial !== null) $snapshot['partial_scope'] = $partial;
        if($voucher->voucher_type==='financial_settlement'){
            $caseId=$goodsLine?->metadata['settlement_support_case_id'] ?? null;
            abort_unless($caseId && count($orderIds)===1 && \App\Models\SupportCase::whereKey($caseId)->where('order_id',$orderIds[0])
                ->where('customer_id',$voucher->customer_id)->where('type','cancel')->whereHas('resolution',fn($q)=>$q->where('plan','cancel')->whereNotNull('approved_by'))->exists(),422,'Thiếu căn cứ quyết toán hủy đã duyệt.');
            $snapshot['settlement_support_case_id']=(int)$caseId;
        }

        return [...$snapshot, 'snapshot_hash' => FinancialCommandService::hash($snapshot)];
    }

    public static function goodsKey(int|string $orderId, int|string $itemId): string
    {
        return 'order:'.$orderId.':order_amount:item:'.$itemId;
    }

    public static function feeKey(int|string $orderId, int|string $chargeId): string
    {
        return 'order:'.$orderId.':purchase_fee:charge:'.$chargeId;
    }
}
