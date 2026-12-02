<?php

namespace App\Services\Support;

use App\Models\CaseAttachment;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Payments\CustomerLedgerService;
use Illuminate\Support\Facades\DB;

class CaseRefundService
{
    public function __construct(private SupportCaseService $cases, private PermissionService $permissions) {}

    public function budget(PaymentTransaction $transaction): array
    {
        $refunds = RefundRequest::where('payment_transaction_id', $transaction->id)->where('status', '!=', 'rejected')->get();
        $received = app(CustomerLedgerService::class)->vnd($transaction->amount);
        $eligible = $refunds->whereNotNull('reviewed_eligible_vnd')->min('reviewed_eligible_vnd') ?? $received;

        return $transaction->only(['id', 'transaction_code', 'amount', 'payment_method']) + [
            'refunded_vnd' => (int) $refunds->whereIn('status', ['executed', 'reconciled'])->sum('amount_vnd'),
            'reserved_vnd' => (int) $refunds->whereIn('status', ['proposed', 'reviewed', 'approved'])->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd),
            'available_vnd' => max(0, min($received - $refunds->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd), $eligible - $refunds->sum('amount_vnd'))),
        ];
    }

    private function funding(SupportCase $case, int $transactionId): PaymentTransaction
    {
        $transaction = PaymentTransaction::lockForUpdate()->findOrFail($transactionId);
        $voucher = PaymentVoucher::findOrFail($transaction->payment_voucher_id);
        abort_unless($transaction->status === 'confirmed' && $voucher->customer_id === $case->customer_id && (! $case->order_id || $voucher->order_id === $case->order_id), 422, 'Giao dịch thu không thuộc khách/đơn hoặc chưa xác nhận.');
        // Wallet debits are ledger entries and must never be refunded as bank receipts here.
        abort_if(! in_array($transaction->payment_method, ['bank_transfer', 'cash', 'sepay'], true), 422, 'Module chỉ hoàn khoản thu ngân hàng / tiền mặt có căn cứ; khoản thu từ ví phải xử lý qua ledger.');
        abort_if(CustomerBalanceLedger::where('transaction_id', $transaction->id)->where('amount', '>', 0)->exists(), 422, 'Khoản thu đã được ghi có vào ví; cần đối soát ledger riêng trước khi hoàn.');

        return $transaction;
    }

    private function capacity(PaymentTransaction $transaction): void
    {
        $refunds = RefundRequest::where('payment_transaction_id', $transaction->id)->where('status', '!=', 'rejected')->get();
        $reserved = $refunds->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd);
        $received = app(CustomerLedgerService::class)->vnd($transaction->amount);
        $eligible = $refunds->whereNotNull('reviewed_eligible_vnd')->min('reviewed_eligible_vnd') ?? $received;
        abort_if($reserved > $received || $refunds->sum('amount_vnd') > $eligible, 422, 'Tổng đề xuất và khấu trừ vượt khoản thu hoặc hạn mức đủ điều kiện đã xác minh.');
    }

    public function propose(SupportCase $case, array $data, User $user): RefundRequest
    {
        $this->cases->authorize($user, $case, 'refund.propose');

        return DB::transaction(function () use ($case, $data, $user) {
            $case = $this->cases->lockFinancialContext($case);
            if ($case->order_id) {
                abort_if(Order::findOrFail($case->order_id)->status === 'cancelled', 422, 'Đơn đã hủy và khoản thu đã được quyết toán.');
            }
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã có kết quả.');
            $transaction = $this->funding($case, $data['payment_transaction_id']);
            if ($existing = RefundRequest::where('idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($existing->support_case_id === $case->id && $existing->proposed_by === $user->id && $existing->payment_transaction_id === $transaction->id && $existing->amount_vnd === $data['amount_vnd'] && $existing->deduction_vnd === ($data['deduction_vnd'] ?? 0) && $existing->reason === $data['reason'], 409, 'Mã đề xuất đã dùng cho nội dung khác.');

                return $existing;
            }
            $refund = RefundRequest::create([...$data, 'support_case_id' => $case->id, 'proposed_by' => $user->id]);
            $this->capacity($transaction);
            $this->cases->record($case, 'refund_proposed', ['refund_id' => $refund->id, 'amount_vnd' => $refund->amount_vnd], $user->id);

            return $refund;
        });
    }

    public function advance(SupportCase $case, int $id, array $data, User $user): RefundRequest
    {
        $action = $data['action'];
        $this->cases->authorize($user, $case, 'refund.'.$action);

        return DB::transaction(function () use ($case, $id, $data, $user, $action) {
            $case = $this->cases->lockFinancialContext($case);
            $refund = RefundRequest::where('support_case_id', $case->id)->lockForUpdate()->findOrFail($id);
            $transaction = $this->funding($case, $refund->payment_transaction_id);
            $this->capacity($transaction);
            $flow = ['review' => ['proposed', 'reviewed', 'reviewed_by'], 'approve' => ['reviewed', 'approved', 'approved_by'], 'execute' => ['approved', 'executed', 'executed_by'], 'reconcile' => ['executed', 'reconciled', 'reconciled_by']];
            if ($action === 'reject') {
                abort_unless(in_array($refund->status, ['proposed', 'reviewed', 'approved'], true), 422, 'Không thể từ chối khoản hoàn đã thực hiện.');
                $refund->status = 'rejected';
                $refund->review_note = $data['note'];
            } else {
                [$from, $to, $actor] = $flow[$action];
                if ($refund->status === $to) {
                    if ($action === 'execute') {
                        abort_unless($refund->payment_reference === ($data['payment_reference'] ?? null) && $refund->receipt_attachment_id === ($data['receipt_attachment_id'] ?? null), 409, 'Chứng từ thực hiện không khớp.');
                    }

                    return $refund;
                }
                abort_unless($refund->status === $from, 422, 'Bước xử lý hoàn tiền không hợp lệ.');
                if ($action === 'approve') {
                    abort_if($refund->proposed_by === $user->id, 403, 'Không được tự duyệt đề xuất của mình.');
                }
                if ($action === 'execute') {
                    abort_if($refund->approved_by === $user->id, 403, 'Người duyệt và người thực hiện phải độc lập.');
                    $receipt = CaseAttachment::where('support_case_id', $case->id)->findOrFail($data['receipt_attachment_id'] ?? 0);
                    abort_unless($receipt->internal, 422, 'Chứng từ tài chính phải là bằng chứng nội bộ.');
                    abort_unless(! empty($data['payment_reference']), 422, 'Cần mã chứng từ hoàn tiền.');
                    abort_if(RefundRequest::where('payment_reference', $data['payment_reference'])->where('id', '!=', $refund->id)->exists(), 422, 'Chứng từ đã được sử dụng.');
                    $refund->fill(['payment_reference' => $data['payment_reference'], 'receipt_attachment_id' => $receipt->id, 'executed_at' => now()]);
                }
                if ($action === 'reconcile') {
                    abort_if($refund->executed_by === $user->id, 403, 'Người đối soát phải độc lập với người thực hiện.');
                }
                if ($action === 'review') {
                    $eligible = (int) ($data['reviewed_eligible_vnd'] ?? 0);
                    $requests = RefundRequest::where('payment_transaction_id', $transaction->id)->where('status', '!=', 'rejected')->get();
                    abort_unless($eligible >= $requests->sum('amount_vnd') && $eligible <= app(CustomerLedgerService::class)->vnd($transaction->amount) - $requests->sum('deduction_vnd'), 422, 'Cần xác minh hạn mức hoàn cho toàn bộ đề xuất từ khoản thu sau khi trừ khoản đã sử dụng và khấu trừ.');
                    $basis = CaseAttachment::where('support_case_id', $case->id)->findOrFail($data['basis_attachment_id'] ?? 0);
                    $refund->reviewed_eligible_vnd = $eligible;
                    $refund->basis_attachment_id = $basis->id;
                    $refund->review_note = $data['note'];
                }
                $refund->status = $to;
                $refund->{$actor} = $user->id;
            }
            $refund->save();
            $this->cases->record($case, 'refund_audit', ['refund_id' => $refund->id, 'action' => $action, 'note' => $data['note'], 'reviewed_eligible_vnd' => $refund->reviewed_eligible_vnd, 'basis_attachment_id' => $refund->basis_attachment_id, 'receipt_attachment_id' => $refund->receipt_attachment_id], $user->id, null, true);
            $this->cases->record($case, 'refund_'.$action, ['refund_id' => $refund->id, 'status' => $refund->status, 'amount_vnd' => $refund->amount_vnd], $user->id);

            return $refund;
        });
    }
}
