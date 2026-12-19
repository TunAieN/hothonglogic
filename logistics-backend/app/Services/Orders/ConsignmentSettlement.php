<?php

namespace App\Services\Orders;

use App\Exceptions\ConsignmentSettlementException;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\PaymentVoucher;
use App\Models\RefundAllocation;
use App\Services\Finance\PaymentAllocationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ConsignmentSettlement
{
    public function assertPackages(Collection $vnPackages): void
    {
        foreach ($vnPackages->groupBy(fn ($p) => $p->cnPackage?->order_id) as $orderId => $packages) {
            $order = Order::find($orderId);
            if ($order?->service_order_kind !== 'consignment') continue;
            $all = $order->cnPackages()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $selected = $packages->pluck('cn_package_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($all !== $selected) throw new ConsignmentSettlementException(422, 'Quyết toán ký gửi phải chứa toàn bộ kiện đã xác nhận về Việt Nam.');
            $detail = \App\Models\OrderConsignmentDetail::where('order_id', $orderId)->firstOrFail();
            abort_if(ConsignmentPilot::order($order), 409, ConsignmentPilot::MESSAGE);
            if (\App\Services\Payments\ConsignmentShippingDeposit::settlementOnly($detail)) continue;
            if (\App\Services\Payments\ConsignmentShippingDeposit::hasZeroPolicy($detail)) {
                abort_unless(app(ConsignmentScope::class)->matchesConfirmed($detail), 409, 'Phạm vi khác chính sách đã xác nhận.');
                continue;
            }
            $paid = $this->boundDeposit($order, $detail);
            if ((int) app(PaymentAllocationService::class)->position($paid)['remaining_vnd'] !== 0) {
                throw new ConsignmentSettlementException(422, 'Cọc vận chuyển chưa được thanh toán đủ.');
            }
        }
    }

    public function availableDeposits(array $orderIds): int
    {
        if (! Schema::hasColumn('order_consignment_details', 'shipping_deposit_voucher_id')) return 0;
        $vouchers = $this->sourceVouchers($orderIds)->where('voucher_type', 'shipping_deposit');
        return (int) $vouchers->sum(fn ($voucher) => array_sum(array_column(app(PaymentAllocationService::class)->availableRows($voucher), 'available_vnd')));
    }

    public function depositAllocationPreview(array $orderIds, array $freightByComponent): array
    {
        $applied = 0;
        $credit = 0;
        foreach ($this->sourceVouchers($orderIds)->where('voucher_type', 'shipping_deposit') as $voucher) {
            abort_if(RefundAllocation::where('status', 'reserved')
                ->whereHas('paymentAllocation', fn ($allocation) => $allocation->where('payment_voucher_id', $voucher->id))->exists(),
                409, 'Cọc đang giữ để hoàn, cần xử lý trước khi lập phiếu.');
            foreach (app(PaymentAllocationService::class)->availableRows($voucher) as $entry) {
                $key = $entry['allocation']->component_key;
                abort_unless(array_key_exists($key, $freightByComponent), 409, 'Nguồn cọc không khớp kiện và cước quyết toán.');
                $used = min($entry['available_vnd'], $freightByComponent[$key]);
                $freightByComponent[$key] -= $used;
                $applied += $used;
                $credit += $entry['available_vnd'] - $used;
            }
        }
        return ['applied_vnd' => $applied, 'credit_vnd' => $credit];
    }

    /** Only the bound shipping advance may fund a consignment; purchase deposits keep their existing scope. */
    public function sourceVouchers(array $orderIds): Collection
    {
        $orders = Order::whereIn('id', $orderIds)->get()->keyBy('id');
        $bound = [];
        foreach ($orders as $order) {
            if ($order->service_order_kind !== 'consignment') continue;
            if (ConsignmentPilot::order($order)) throw new ConsignmentSettlementException(409, ConsignmentPilot::MESSAGE);
            $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
            if (\App\Services\Payments\ConsignmentShippingDeposit::settlementOnly($detail) && ! $detail->shipping_deposit_voucher_id) continue;
            if (! \App\Services\Payments\ConsignmentShippingDeposit::hasZeroPolicy($detail)) {
                $bound[] = $this->boundDeposit($order, $detail)->id;
            }
        }
        return PaymentVoucher::whereIn('order_id', $orderIds)->whereIn('voucher_type', ['deposit', 'shipping_deposit'])
            ->whereNotNull('financial_version')->whereNull('cancelled_at')->orderBy('id')->get()
            ->filter(fn ($voucher) => $orders[$voucher->order_id]->service_order_kind === 'consignment'
                ? in_array($voucher->id, $bound, true)
                : $voucher->voucher_type === 'deposit')->values();
    }

    private function boundDeposit(Order $order, OrderConsignmentDetail $detail): PaymentVoucher
    {
        $voucher = PaymentVoucher::find($detail->shipping_deposit_voucher_id);
        $scope = (string) $detail->confirmed_scope_hash;
        $quote = $detail->shipping_policy_snapshot ?? [];
        $metadata = $voucher?->items()->where('item_type', 'shipping_deposit')->first()?->metadata ?? [];
        if (! $voucher || $voucher->cancelled_at || ! $voucher->financial_version
            || $voucher->voucher_type !== 'shipping_deposit'
            || (int) $voucher->order_id !== (int) $order->id || (int) $voucher->customer_id !== (int) $order->customer_id
            || ! $scope || ! app(ConsignmentScope::class)->matchesConfirmed($detail)
            || ($quote['scope_hash'] ?? null) !== $scope || ($metadata['scope_hash'] ?? null) !== $scope
            || (int) ($quote['order_id'] ?? 0) !== (int) $order->id || (int) ($metadata['order_id'] ?? 0) !== (int) $order->id
            || (int) ($quote['customer_id'] ?? 0) !== (int) $order->customer_id || (int) ($metadata['customer_id'] ?? 0) !== (int) $order->customer_id
            || ($quote['quote_hash'] ?? null) !== ($metadata['quote_hash'] ?? null)
            || (int) $voucher->total_amount !== (int) ($quote['deposit_amount_vnd'] ?? -1)) {
            throw new ConsignmentSettlementException(409, 'Nguồn cọc vận chuyển không khớp phiếu và phạm vi đã khóa; cần đối soát trước khi quyết toán.');
        }
        return $voucher;
    }
}
