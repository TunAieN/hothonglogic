<?php

namespace App\Services\Finance;

use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\OrderServiceChargeLine;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Services\Payments\CustomerLedgerService;

/** Adapter into the existing allocation ledger; no separate payment system. */
final class ConsignmentFinancialSnapshot
{
    public static function freightKey(int $orderId, int $cnPackageId): string
    {
        return 'order:'.$orderId.':international_freight:package:'.$cnPackageId;
    }

    public function build(PaymentVoucher $voucher): array
    {
        $money = app(CustomerLedgerService::class);
        $components = [];
        $orderSnapshots = [];
        if ($voucher->voucher_type === 'shipping_deposit') {
            $order = Order::findOrFail($voucher->order_id);
            $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
            abort_unless($order->service_order_kind === 'consignment' && (int) $order->customer_id === (int) $voucher->customer_id
                && (int) $detail->shipping_deposit_voucher_id === (int) $voucher->id, 409, 'Cọc không khớp nghĩa vụ ký gửi.');
            $quote = $detail->shipping_policy_snapshot;
            abort_unless($quote && $quote['deposit_amount_vnd'] === $money->vnd($voucher->getRawOriginal('total_amount')), 409, 'Sai snapshot cọc vận chuyển.');
            $orderSnapshots[(string) $order->id] = ['id' => $order->id, 'code' => $order->order_code, 'original_goods_vnd' => 0, 'policy_version' => 2];
            foreach ($quote['packages'] as $package) {
                $key = self::freightKey($order->id, $package['cn_package_id']);
                $components[$key] = ['key' => $key, 'order_id' => $order->id, 'order_item_id' => null, 'service_charge_id' => null,
                    'payment_voucher_item_id' => null, 'component_type' => 'international_freight', 'amount_vnd' => $package['shipping_fee_vnd'],
                    'description' => 'Cước quốc tế kiện #'.$package['cn_package_id'], 'quote' => $package];
            }
        } else {
            $voucher->loadMissing(['items', 'packages.vnPackage.cnPackage']);
            $packageOrders = $voucher->packages->mapWithKeys(fn ($p) => [$p->id => ['order_id' => (int) $p->order_id, 'cn_package_id' => (int) $p->vnPackage->cn_package_id]])->all();
            $orderIds = array_unique(array_column($packageOrders, 'order_id'));
            if ($orderIds === [] && $voucher->order_id) $orderIds = [$voucher->order_id];
            $taxOrderIds = $voucher->items->whereIn('item_type', \App\Services\Payments\VoucherImportTax::TYPES)
                ->map(fn ($line) => (int) $line->metadata['order_id'])->all();
            $orders = Order::with('items')->whereIn('id', array_unique([...$orderIds, ...$taxOrderIds]))->get();
            $partial = $voucher->items->firstWhere('item_type', 'order_amount')?->metadata['partial_goods_components'] ?? null;
            $weights = [];
            foreach ($voucher->packages as $package) {
                $weight = \Brick\Math\BigDecimal::of($package->chargeable_weight)->toScale(3, \Brick\Math\RoundingMode::HALF_UP)->multipliedBy(1000)->toScale(0)->toInt();
                $weights[(string) $package->order_id] = ($weights[(string) $package->order_id] ?? 0) + $weight;
            }
            $goods = 0;
            foreach ($orders as $order) {
                abort_unless((int) $order->customer_id === (int) $voucher->customer_id, 409, 'Phiếu chứa đơn khác khách hàng.');
                $consignment = $order->service_order_kind === 'consignment';
                abort_if($consignment && (int) $order->product_total_vnd !== 0, 409, 'Ký gửi không có tiền hàng phải thu.');
                $orderSnapshots[(string) $order->id] = ['id' => $order->id, 'code' => $order->order_code, 'original_goods_vnd' => $order->product_total_vnd,
                    'policy_version' => $consignment ? 2 : $order->financial_policy_version];
                if (! $consignment) {
                    foreach ($order->items as $item) {
                        $key = FinancialSnapshotFactory::goodsKey($order->id, $item->id);
                        if ($partial !== null && ! isset($partial[$key])) continue;
                        $amount = $partial[$key]['amount_vnd'] ?? $money->vnd($item->subtotal_vnd);
                        $components[$key] = ['key' => $key, 'order_id' => $order->id, 'order_item_id' => $item->id, 'service_charge_id' => null,
                            'payment_voucher_item_id' => $voucher->items->firstWhere('item_type', 'order_amount')?->id,
                            'component_type' => 'order_amount', 'amount_vnd' => $amount, 'quantity' => $partial[$key]['quantity'] ?? $item->quantity, 'description' => $item->product_name];
                        $goods += $amount;
                    }
                }
            }
            abort_unless($goods === (int) $voucher->items->where('item_type', 'order_amount')->sum('amount'), 409, 'Tiền hàng không khớp đúng đơn mua hộ.');
            foreach ($voucher->items as $line) {
                if ($line->item_type === 'order_amount' || in_array($line->item_type, PaymentVoucherItem::ADJUSTMENT_TYPES, true)) continue;
                $packageSource = $line->reference_type === 'PaymentVoucherPackage' ? ($packageOrders[$line->reference_id] ?? null) : null;
                $source = $line->metadata['order_id'] ?? $packageSource['order_id'] ?? ($orders->count() === 1 ? $orders->first()->id : null);
                if (! $source && $line->reference_type === 'TaobaoPurchaseOrder') $source = \App\Models\TaobaoPurchaseOrder::whereKey($line->reference_id)->value('order_id');
                $cnId = $packageSource['cn_package_id'] ?? null;
                $shares = $source ? [(string) $source => $money->vnd($line->amount)] : app(FinancialMath::class)->proportion($money->vnd($line->amount), $weights);
                foreach ($shares as $source => $share) {
                abort_unless(isset($orderSnapshots[(string) $source]), 409, 'Thiếu nguồn đơn hàng của cấu phần quyết toán.');
                $key = $line->item_type === 'weight_fee' && $cnId ? self::freightKey((int) $source, $cnId) : 'order:'.$source.':'.$line->item_type.':line:'.$line->id;
                $chargeId = $line->service_charge_id;
                if ($line->item_type === 'purchase_fee') $key = FinancialSnapshotFactory::feeKey($source, $chargeId);
                if ($line->item_type === 'vas_fee') {
                    $chargeLine = OrderServiceChargeLine::with('charge')->findOrFail($line->reference_id);
                    abort_unless((int) $chargeLine->active_voucher_item_id === (int) $line->id && (int) $chargeLine->charge->order_id === (int) $source
                        && $chargeLine->amount_vnd === $money->vnd($line->amount), 409, 'Phí task không khớp dòng phiếu.');
                    $chargeId = $chargeLine->service_charge_id;
                }
                $components[$key] = ['key' => $key, 'order_id' => (int) $source, 'order_item_id' => $line->metadata['order_item_id'] ?? null, 'service_charge_id' => $chargeId,
                    'payment_voucher_item_id' => $line->id, 'component_type' => $line->item_type === 'weight_fee' ? 'international_freight' : $line->item_type,
                    'amount_vnd' => $share, 'description' => $line->description,
                    'shared_cost_basis' => count($shares) > 1 ? ['method' => 'largest_remainder_chargeable_weight_g', 'weights' => $weights] : null];
                }
            }
        }
        ksort($components);
        $gross = array_sum(array_column($components, 'amount_vnd'));
        $payable = $money->vnd($voucher->getRawOriginal('total_amount'));
        $deposit = $voucher->isDeposit() ? 0 : $money->vnd($voucher->deposit_applied);
        $credit = $voucher->isDeposit() ? 0 : $money->vnd($voucher->customer_credit_applied);
        abort_unless($voucher->isDeposit() ? $payable <= $gross : $payable + $deposit + $credit === $gross, 409, 'Không khớp tổng các cấu phần quyết toán.');
        $snapshot = ['version' => 1, 'voucher_id' => $voucher->id, 'customer_id' => $voucher->customer_id,
            'voucher_type' => $voucher->voucher_type, 'original_payable_vnd' => $payable, 'original_deposit_applied_vnd' => $deposit,
            'original_credit_applied_vnd' => $credit, 'orders' => $orderSnapshots, 'components' => $components, 'original_gross_vnd' => $gross];
        $shippingCredit = (int) ($voucher->items->firstWhere('item_type', PaymentVoucherItem::TYPE_DEPOSIT_APPLIED)?->metadata['shipping_deposit_credit_vnd'] ?? 0);
        if ($shippingCredit > 0) {
            $snapshot['shipping_deposit_credit_vnd'] = $shippingCredit;
        }
        if (isset($partial)) $snapshot['partial_scope'] = $partial;
        return $snapshot + ['snapshot_hash' => FinancialCommandService::hash($snapshot)];
    }
}
