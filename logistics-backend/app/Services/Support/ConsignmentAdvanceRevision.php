<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\FinancialAdjustment;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\PaymentVoucher;
use App\Models\RefundAllocation;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Services\Finance\FinancialCommandService;
use App\Services\Finance\PaymentAllocationService;
use App\Services\Orders\ConsignmentSettlement;

final class ConsignmentAdvanceRevision
{
    public function preservableSource(OrderConsignmentDetail $detail): array
    {
        abort_unless($detail->shipping_deposit_voucher_id, 409, 'Đơn chưa có phiếu cọc để bảo lưu.');
        $voucher = app(ConsignmentSettlement::class)->sourceVouchers([(int) $detail->order_id])->sole();
        $position = app(PaymentAllocationService::class)->position($voucher);
        $refundPending = RefundAllocation::whereHas('paymentAllocation', fn ($source) => $source->where('payment_voucher_id', $voucher->id))
            ->whereIn('status', ['reserved', 'executed', 'reconciled'])->exists();
        abort_unless($voucher->status === PaymentVoucher::STATUS_PAID && $position['settled_vnd'] > 0
            && $position['remaining_vnd'] === 0 && $position['adjustments_vnd'] === 0 && $position['excess_vnd'] === 0
            && $position['refunded_vnd'] === 0 && $position['transferred_vnd'] === 0 && ! $refundPending,
            409, 'Chỉ bảo lưu cọc đã đối soát đủ, chưa hoàn, chưa điều chỉnh và chưa chuyển sang quyết toán.');

        return ['voucher_id' => $voucher->id, 'voucher_code' => $voucher->voucher_code, 'paid_vnd' => $position['settled_vnd']];
    }

    public function assertRefundable(PaymentVoucher $voucher, FinancialAdjustment $adjustment, int $orderId): void
    {
        $order = Order::findOrFail($orderId);
        $detail = OrderConsignmentDetail::where('order_id', $orderId)->firstOrFail();
        $case = SupportCase::findOrFail($adjustment->support_case_id);
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        abort_unless($order->service_order_kind === 'consignment' && $case->type === 'support' && $case->category === 'order_change'
            && (int) $case->order_id === $orderId && (int) $case->customer_id === (int) $order->customer_id
            && (int) $detail->shipping_deposit_voucher_id === $voucher->id && (int) $voucher->order_id === $orderId
            && (int) $voucher->customer_id === (int) $order->customer_id && $voucher->voucher_type === 'shipping_deposit'
            && ! $voucher->cancelled_at && $voucher->financial_version, 409, 'Cọc chưa gắn đúng đơn ký gửi và hồ sơ thay đổi.');
        abort_unless($resolution?->plan === 'source_update' && $resolution->approved_by && $resolution->approved_at
            && $resolution->evidence_attachment_id && (int) $adjustment->resolution_id === $resolution->id
            && (int) ($adjustment->metadata['approved_resolution']['version'] ?? 0) === $resolution->version
            && (int) $adjustment->original_voucher_id === $voucher->id && (int) $adjustment->customer_id === (int) $order->customer_id
            && $adjustment->status === 'posted' && $adjustment->posted_at && $adjustment->evidence_attachment_id
            && $adjustment->adjustment_type === 'credit' && $adjustment->policy_reason === 'logistics_fee_reduction',
            409, 'Cần hồ sơ có căn cứ, phê duyệt thay đổi và chứng từ giảm đã ghi sổ đúng phiếu cọc.');
        abort_if(in_array($case->status, ['closed', 'resolved', 'rejected'], true)
            || $order->cnPackages()->whereHas('batchPackages')->exists()
            || app(\App\Services\Fees\ValueAddedService::class)->hasRecordedWork($orderId)
            || collect($detail->warehouse_snapshot['storage_policies'] ?? [])->contains(fn ($policy) => filled($policy['fee_policy'] ?? null)),
            409, 'Đơn có lô, dịch vụ đã làm hoặc chính sách phí lưu kho; cần đối soát chi phí trước khi hoàn.');
        $position = app(PaymentAllocationService::class)->position($voucher);
        abort_unless($position['net_obligation_vnd'] === 0 && $position['transferred_vnd'] === 0,
            409, 'Chưa xử lý xong nghĩa vụ cũ hoặc cọc đã chuyển sang quyết toán.');
    }

    public function reconciledSource(SupportCase $case, OrderConsignmentDetail $detail): ?array
    {
        if (! $detail->shipping_deposit_voucher_id) return null;
        $voucher = PaymentVoucher::findOrFail($detail->shipping_deposit_voucher_id);
        if (! $voucher->financial_version || $voucher->cancelled_at || (int) $voucher->paid_amount <= 0) return null;
        $position = app(PaymentAllocationService::class)->position($voucher);
        if ($position['net_obligation_vnd'] !== 0 || $position['remaining_vnd'] !== 0 || $position['settled_vnd'] !== 0
            || $position['excess_vnd'] !== 0 || $position['transferred_vnd'] !== 0 || $position['refunded_vnd'] <= 0) return null;

        $refunds = RefundAllocation::with('refund')->whereHas('paymentAllocation', fn ($source) => $source->where('payment_voucher_id', $voucher->id))
            ->whereIn('status', ['reserved', 'executed', 'reconciled'])->orderBy('id')->get();
        if ((int) $refunds->sum('amount_vnd') !== $position['refunded_vnd'] || $refunds->contains(fn ($row) => $row->status !== 'reconciled'
            || ! $row->reconciled_at || $row->refund?->status !== 'reconciled' || $row->refund->reversal_ledger_id
            || $row->refund->reversal_requested_by
            || (int) $row->refund->support_case_id !== $case->id)) return null;

        $adjustments = FinancialAdjustment::whereIn('id', $refunds->pluck('refund.financial_adjustment_id')->unique())->orderBy('id')->get();
        abort_unless($adjustments->count() === $refunds->pluck('refund.financial_adjustment_id')->unique()->count(), 409, 'Thiếu căn cứ chứng từ giảm đã ghi sổ.');
        foreach ($adjustments as $adjustment) $this->assertRefundable($voucher, $adjustment, (int) $detail->order_id);

        return ['voucher_id' => $voucher->id, 'voucher_code' => $voucher->voucher_code, 'refunded_vnd' => $position['refunded_vnd'],
            'basis_hash' => FinancialCommandService::hash([
                'snapshot_hash' => $voucher->financial_snapshot['snapshot_hash'],
                'refund_allocation_ids' => $refunds->modelKeys(),
            ])];
    }

    public function assertRefundNotUsedForRevision(RefundRequest $refund): void
    {
        if (! $refund->financial_adjustment_id) return;
        $voucherId = FinancialAdjustment::whereKey($refund->financial_adjustment_id)->value('original_voucher_id');
        abort_if($voucherId && $refund->supportCase->actions()->where('action', 'consignment_scope_change_executed')
            ->where('data->previous_paid_advance->voucher_id', $voucherId)->lockForUpdate()->first(),
            409, 'Khoản hoàn đã dùng để điều chỉnh phạm vi ký gửi. Cần đối soát cả phiếu cọc cũ và mới trước khi thu hồi.');
    }
}
