<?php

namespace App\Services\Finance;

use App\Models\{CustomerPaymentIntent, FinancialAdjustment, GhnStagingDispatch, PaymentVoucher, RefundAllocation, User};
use App\Services\Delivery\DeliveryRequestService;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Support\SupportCaseService;
use Illuminate\Support\Facades\DB;

final class FinancialPostingService
{
    /** Caller owns customer, orders, case and document locks and approval checks. */
    public function post(FinancialAdjustment $document, User $actor): array
    {
        abort_unless(DB::transactionLevel() && $document->status === 'approved', 409, 'Cần chứng từ đã duyệt và transaction tài chính.');
        $orderIds=$document->items->pluck('order_id')->unique()->values()->all();
        abort_if(RefundAllocation::where('status', 'reserved')->whereHas('adjustmentItem', fn ($q) => $q->whereIn('order_id', $orderIds))->exists(),
            409, 'Đơn đang giữ hạn mức để hoàn; cần giải quyết yêu cầu đó trước khi ghi điều chỉnh mới.');
        if ($document->reversal_of_id) {
            $originalItemIds=\App\Models\FinancialAdjustmentItem::where('adjustment_id', $document->reversal_of_id)->pluck('id');
            abort_if(RefundAllocation::whereIn('financial_adjustment_item_id', $originalItemIds)->whereIn('status', ['executed', 'reconciled'])
                ->whereHas('refund', fn ($q) => $q->whereNull('reversal_ledger_id'))->exists(), 409,
                'Khoản giảm đã được tất toán hoàn tiền. Cần đảo hoàn hợp lệ/thu hồi nguồn trước khi đảo chứng từ; không tự truy thu.');
        }
        $vouchers=PaymentVoucher::where('customer_id', $document->customer_id)->whereNull('cancelled_at')
            ->where(fn ($q) => $q->whereIn('order_id', $orderIds)->orWhereHas('packages', fn ($p) => $p->whereIn('order_id', $orderIds)))
            ->orderBy('id')->lockForUpdate()->get();
        $engine=app(PaymentAllocationService::class);$before=[];
        foreach ($vouchers as $voucher) {
            abort_unless($voucher->financial_version, 409, 'Phiếu lịch sử chưa phân bổ tin cậy, cần đối soát trước khi ghi điều chỉnh.');
            GhnStagingDispatch::assertDirectPaymentAvailable($voucher->id);
            $before[$voucher->id]=$engine->position($voucher);
        }
        $document->update(['status' => 'posted', 'posted_by' => $actor->id, 'posted_at' => now(), 'version' => $document->version+1]);
        $after=[];
        foreach ($vouchers as $voucher) {
            $engine->attachAdjustments($voucher);
            $engine->rebalance($voucher, 'adjustment-'.$document->id);
            $position=$engine->refresh($voucher);
            $status=$position['remaining_vnd'] === 0 ? PaymentVoucher::STATUS_PAID
                : ($position['net_paid_vnd'] > 0 ? PaymentVoucher::STATUS_PARTIAL_PAID : PaymentVoucher::STATUS_WAITING_PAYMENT);
            $voucher->update(['status' => $status]);
            if ($before[$voucher->id]['remaining_vnd'] !== $position['remaining_vnd']) {
                $intents=CustomerPaymentIntent::where('payment_voucher_id', $voucher->id)->where('status', 'pending')->orderBy('id')->lockForUpdate()->get();
                foreach ($intents as $intent) {
                    $intent->update(['status' => 'cancelled', 'metadata' => [...($intent->metadata ?? []),
                        'cancelled_by_financial_adjustment_id' => $document->id, 'previous_amount_vnd' => $intent->amount_vnd,
                        'new_remaining_vnd' => $position['remaining_vnd']]]);
                }
                $authorization=$voucher->collectionAuthorization()->lockForUpdate()->first();
                if ($authorization && ! $authorization->handed_over_at && ! $authorization->shipping_task_id
                    && in_array($authorization->status, ['proposed', 'pending', 'approved'], true)) {
                    $authorization->forceFill(['status' => 'revoked', 'revoked_at' => now(),
                        'decision_reason' => 'Nghĩa vụ thay đổi bởi '.$document->adjustment_code.'. Cần xác nhận lại phương thức/số tiền.'])->save();
                }
            }
            if ($status === PaymentVoucher::STATUS_PAID) {
                if (! $voucher->isDeposit()) app(DeliveryRequestService::class)->markVoucherPaid($voucher);
                if ($voucher->voucher_type !== 'shipping_deposit' && ! $voucher->invoice()->exists()) app(PaymentVoucherService::class)->issueInvoice($voucher->id, enforcePermission: false);
            }
            $after[$voucher->id]=$position;
        }
        $settlement=app(FinancialCancellationService::class)->ensureSettlement($document->supportCase,$actor);
        if($settlement)$after[$settlement->id]=$engine->position($settlement);
        app(SupportCaseService::class)->record($document->supportCase, 'financial_adjustment_posted', [
            'adjustment_id' => $document->id, 'adjustment_code' => $document->adjustment_code, 'adjustment_type' => $document->adjustment_type,
            'amount_vnd' => $document->total_amount_vnd, 'before_positions' => $before, 'after_positions' => $after], $actor->id, null, true);

        return ['before' => $before, 'after' => $after];
    }
}
