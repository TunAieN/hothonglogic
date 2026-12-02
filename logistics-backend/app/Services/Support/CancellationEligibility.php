<?php

namespace App\Services\Support;

use App\Models\CaseAttachment;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Services\Payments\CustomerLedgerService;

class CancellationEligibility
{
    public function inspect(Order $order): array
    {
        $status = strtolower((string) $order->status);
        $paid = (int) $order->paymentVouchers()->sum('paid_amount');
        if (in_array($status, ['cancelled', 'canceled', 'delivered', 'completed'], true)) {
            return ['can_request' => true, 'can_cancel' => false, 'reason' => 'Đơn đã kết thúc. Nhân viên cần xem xét khiếu nại hoặc phương án hoàn trả.'];
        }
        if ($status === 'shipped' || $order->cnPackages()->whereHas('batches', fn ($q) => $q->whereIn('status', ['exporting', 'arrived_vn', 'completed']))->exists()) {
            return ['can_request' => true, 'can_cancel' => false, 'international_shipping' => true, 'reason' => 'Đơn đã vận chuyển quốc tế; nhân viên cần xác minh hướng xử lý, không thể hủy trực tiếp.'];
        }
        if ($order->cnPackages()->exists() || $status === 'receiving') {
            return ['can_request' => true, 'can_cancel' => false, 'reason' => 'Đã nhận hàng tại kho: cần xác minh phí trả hàng, phí vận chuyển và trách nhiệm trước khi quyết định.'];
        }
        $purchased = $order->taobaoPurchaseOrders()->exists() || ! in_array($status, ['pending', 'awaiting_deposit', 'deposited'], true);
        $financeCleared = true;
        foreach ($order->paymentVouchers()->with('transactions')->get() as $voucher) {
            // Direct cancellation only settles deposit obligations. Other financial
            // documents must go through their own source workflow.
            if ($voucher->voucher_type !== 'deposit' || $voucher->customer_id !== $order->customer_id
                || ! in_array($voucher->status, ['draft', 'waiting_payment', 'partial_paid', 'paid', 'cancelled'], true)
                || $voucher->packages()->exists() || $voucher->deliveryRequest()->exists()
                || $voucher->collectionAuthorization()->exists()
                || $voucher->paymentIntents()->where('status', 'pending')->exists()
                || $voucher->paymentIntents()->whereHas('webhookEvents', fn ($q) => $q->whereIn('status', ['received', 'processing', 'retryable_failed', 'reconciliation_needed']))->exists()
                || $voucher->transactions->contains(fn ($t) => ! in_array($t->status, ['confirmed', 'cancelled', 'failed', 'rejected'], true))) {
                $financeCleared = false;
            }
            $confirmed = $voucher->transactions->where('status', 'confirmed');
            if (app(CustomerLedgerService::class)->vnd($voucher->paid_amount) !== (int) $confirmed->sum('amount')) {
                $financeCleared = false;
            }
            foreach ($confirmed as $transaction) {
                $refunds = RefundRequest::where('payment_transaction_id', $transaction->id)->where('status', '!=', 'rejected')->get();
                $covered = 0;
                foreach ($refunds as $refund) {
                    $source = SupportCase::find($refund->support_case_id);
                    $basis = CaseAttachment::find($refund->basis_attachment_id);
                    $receipt = CaseAttachment::find($refund->receipt_attachment_id);
                    if ($refund->status !== 'reconciled' || ! $source || $source->customer_id !== $order->customer_id
                        || $source->order_id !== $order->id || ! $basis || $basis->support_case_id !== $source->id
                        || ! $receipt || $receipt->support_case_id !== $source->id || ! $receipt->internal
                        || ! $refund->reviewed_by || ! $refund->approved_by || ! $refund->executed_by || ! $refund->reconciled_by
                        || $refund->proposed_by === $refund->approved_by || $refund->approved_by === $refund->executed_by
                        || $refund->executed_by === $refund->reconciled_by || ! $refund->executed_at || ! $refund->payment_reference
                        || $refund->amount_vnd <= 0 || $refund->deduction_vnd < 0
                        || $refund->reviewed_eligible_vnd === null || $refund->reviewed_eligible_vnd < $refunds->sum('amount_vnd')
                        || $refund->reviewed_eligible_vnd > app(CustomerLedgerService::class)->vnd($transaction->amount) - $refunds->sum('deduction_vnd')) {
                        $financeCleared = false;
                    } else {
                        $covered += $refund->amount_vnd + $refund->deduction_vnd;
                    }
                }
                if (! in_array($transaction->payment_method, ['bank_transfer', 'cash', 'sepay'], true)
                    || CustomerBalanceLedger::where('transaction_id', $transaction->id)->exists()) {
                    $financeCleared = false;
                }
                if ($covered !== app(CustomerLedgerService::class)->vnd($transaction->amount)) {
                    $financeCleared = false;
                }
            }
        }
        $clean = ! $purchased && $financeCleared && ! $order->orderTrackings()->exists();

        return ['can_request' => true, 'can_cancel' => $clean, 'reason' => $purchased
            ? 'Đã bắt đầu mua hàng: nhân viên mua hộ cần xác minh với shop trước khi quyết định.'
            : (! $clean ? 'Còn khoản thu, yêu cầu thanh toán, chứng từ hoặc vận đơn chưa được xử lý an toàn. Cần xác minh và đối soát trước khi hủy.' : ($paid > 0 ? 'Đã đối soát đầy đủ khoản hoàn / khấu trừ cho các khoản thu. Có thể trình phê duyệt hủy, giữ nguyên chứng từ lịch sử.' : 'Chưa mua và không còn khoản thu chưa xử lý. Có thể trình phê duyệt hủy.'))];
    }
}
