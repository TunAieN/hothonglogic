<?php

namespace App\Services\Support;

use App\Models\CaseAttachment;
use App\Models\CaseResolution;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Payments\CustomerLedgerService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;

class CaseRefundService
{
    public function __construct(private SupportCaseService $cases, private PermissionService $permissions) {}

    public function budget(PaymentTransaction $transaction, ?int $orderId = null): array
    {
        $refunds = $this->sourceRequests($transaction)->get();
        $received = app(CustomerLedgerService::class)->vnd($transaction->amount);
        $eligible = $refunds->whereNotNull('reviewed_eligible_vnd')->min('reviewed_eligible_vnd') ?? $received;

        $debit = CustomerBalanceLedger::where('transaction_id', $transaction->id)->where('type', 'debit')->first();
        $supported = in_array($transaction->payment_method, ['bank_transfer', 'cash', 'sepay'], true)
            ? ! CustomerBalanceLedger::where('transaction_id', $transaction->id)->exists()
            : ($transaction->payment_method === 'customer_balance' && $debit && (int) $debit->customer_id === (int) $transaction->voucher->customer_id && (int) $debit->payment_voucher_id === (int) $transaction->payment_voucher_id && (int) $debit->amount === $received);

        $available=$supported ? max(0, min($received - $refunds->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd), $eligible - $refunds->sum('amount_vnd'))) : 0;
        if($transaction->voucher->financial_version && \App\Services\Finance\FinancialSchema::installed()){
            $available=min($available,app(\App\Services\Finance\FinancialRefundService::class)->sourceCapacity($transaction,$orderId));
        }
        return $transaction->only(['id', 'transaction_code', 'amount', 'payment_method']) + [
            'source_type' => $transaction->payment_method === 'customer_balance' ? 'wallet' : 'receipt',
            'source_ledger_id' => $debit?->id,
            'refunded_vnd' => (int) $refunds->whereIn('status', ['executed', 'reconciled'])->sum('amount_vnd'),
            'reserved_vnd' => (int) $refunds->whereIn('status', ['proposed', 'reviewed', 'approved'])->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd),
            'available_vnd' => $available,
        ];
    }

    private function funding(SupportCase $case, ?int $transactionId, string $sourceType = 'receipt', ?int $sourceLedgerId = null, ?int $adjustmentId = null): PaymentTransaction|CustomerBalanceLedger
    {
        if ($sourceType === 'wallet' && ! $transactionId) {
            $debit = CustomerBalanceLedger::lockForUpdate()->findOrFail($sourceLedgerId);
            $voucher = PaymentVoucher::findOrFail($debit->payment_voucher_id);
            $allocated=$this->assertAllocationFunding($case,$voucher,$debit,$adjustmentId);
            abort_unless($debit->type === 'debit' && ! $debit->transaction_id && (int) $debit->customer_id === (int) $case->customer_id
                && (int) $voucher->customer_id === (int) $case->customer_id && ($allocated || ! $case->order_id || $voucher->order_id === $case->order_id)
                && app(CustomerLedgerService::class)->vnd($voucher->customer_credit_applied) === app(CustomerLedgerService::class)->vnd($debit->amount)
                && CustomerBalanceLedger::where('payment_voucher_id', $voucher->id)->where('type', 'debit')->whereNull('transaction_id')->count() === 1, 422, 'Không khớp khoản số dư đã áp dụng cho phiếu.');
            abort_if(CustomerBalanceLedger::where('payment_voucher_id', $voucher->id)->whereIn('type', ['credit', 'refund', 'wallet_refund', 'compensation'])
                ->whereNotIn('id', RefundRequest::whereNotNull('credited_ledger_id')->select('credited_ledger_id'))->exists(), 422, 'Phiếu có ghi có khác cần đối soát trước khi hoàn số dư.');

            return $debit;
        }
        $transaction = PaymentTransaction::lockForUpdate()->findOrFail($transactionId);
        app(WalletCancellationWorkflow::class)->assertSourceAvailable($case, (int) $transaction->id);
        $voucher = PaymentVoucher::findOrFail($transaction->payment_voucher_id);
        $allocated=$this->assertAllocationFunding($case,$voucher,$transaction,$adjustmentId);
        abort_unless($transaction->status === 'confirmed' && $voucher->customer_id === $case->customer_id && ($allocated || ! $case->order_id || $voucher->order_id === $case->order_id), 422, 'Giao dịch thu không thuộc khách/đơn hoặc chưa xác nhận.');
        if ($sourceType === 'wallet') {
            $debit = CustomerBalanceLedger::lockForUpdate()->findOrFail($sourceLedgerId);
            abort_unless($transaction->payment_method === 'customer_balance' && $debit->type === 'debit'
                && (int) $debit->transaction_id === $transaction->id && (int) $debit->payment_voucher_id === $voucher->id
                && (int) $debit->customer_id === (int) $case->customer_id
                && app(CustomerLedgerService::class)->vnd($debit->amount) === app(CustomerLedgerService::class)->vnd($transaction->amount), 422, 'Không khớp giao dịch ghi nợ số dư gốc.');
        } else {
            abort_unless($sourceType === 'receipt' && in_array($transaction->payment_method, ['bank_transfer', 'cash', 'sepay'], true), 422, 'Nguồn thu không hợp lệ.');
            abort_if(CustomerBalanceLedger::where('transaction_id', $transaction->id)->exists(), 422, 'Khoản thu đã được ghi có vào ví; cần đối soát ledger riêng trước khi hoàn.');
        }

        return $transaction;
    }

    private function assertAllocationFunding(SupportCase $case, PaymentVoucher $voucher, PaymentTransaction|CustomerBalanceLedger $source, ?int $adjustmentId): bool
    {
        if($adjustmentId){
            app(\App\Services\Finance\FinancialRefundService::class)->funding($case,$adjustmentId,$source);
            return true;
        }
        abort_if($voucher->financial_version || $voucher->items()->where('item_type','purchase_fee')->exists(),409,
            'Nguồn có phí/phân bổ tài chính cần chứng từ giảm đã duyệt, ghi sổ và tiền thừa thực tế. Nguồn lịch sử chưa phân bổ vẫn giữ guard.');
        return false;
    }

    private function sourceRequests(PaymentTransaction|CustomerBalanceLedger $transaction)
    {
        return RefundRequest::where($transaction instanceof CustomerBalanceLedger ? 'source_ledger_id' : 'payment_transaction_id', $transaction->id)->where('status', '!=', 'rejected')->whereNull('reversal_ledger_id');
    }

    private function capacity(PaymentTransaction|CustomerBalanceLedger $transaction): void
    {
        $refunds = $this->sourceRequests($transaction)->get();
        $reserved = $refunds->sum(fn ($r) => $r->amount_vnd + $r->deduction_vnd);
        $received = app(CustomerLedgerService::class)->vnd($transaction->amount);
        $eligible = $refunds->whereNotNull('reviewed_eligible_vnd')->min('reviewed_eligible_vnd') ?? $received;
        abort_if($reserved > $received || $refunds->sum('amount_vnd') > $eligible, 422, 'Tổng đề xuất và khấu trừ vượt khoản thu hoặc hạn mức đủ điều kiện đã xác minh.');
    }

    public function propose(SupportCase $case, array $data, User $user): RefundRequest
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->cases->authorize($user,$case,'refund.propose');
        if(empty($data['financial_adjustment_id']))return $this->proposeState($case,$data,$user);
        abort_unless(\App\Services\Finance\FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        $document=\App\Models\FinancialAdjustment::where('support_case_id',$case->id)->where('customer_id',$case->customer_id)->findOrFail($data['financial_adjustment_id']);
        $orders=$document->items()->pluck('order_id')->unique()->all();
        $result=app(\App\Services\Finance\FinancialCommandService::class)->run($user,(int)$case->customer_id,$orders,'refund.propose',$data['idempotency_key']??'',
            ['case_id'=>$case->id,'input'=>$data],function()use($case,$data,$user){
                $refund=$this->proposeState($case,$data,$user);
                return ['refund_request_id'=>$refund->id,'status'=>$refund->status];
            });
        return RefundRequest::findOrFail($result['refund_request_id']);
    }

    private function proposeState(SupportCase $case, array $data, User $user): RefundRequest
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        abort_if($case->type === 'support' && in_array($case->category, ['consultation', 'account_service'], true), 422, 'Câu hỏi tư vấn/tài khoản không phải căn cứ hoàn tiền. Cần yêu cầu tài chính và nguồn phù hợp.');
        $this->cases->authorize($user, $case, 'refund.propose');

        return DB::transaction(function () use ($case, $data, $user) {
            $case = $this->cases->lockFinancialContext($case);
            $this->assertOperationalBasis($case, $user);
            app(WalletCancellationWorkflow::class)->assertApprovedPlan($case);
            $data += ['settlement_method' => 'manual', 'source_type' => 'receipt', 'deduction_vnd' => 0, 'payment_transaction_id' => null, 'source_ledger_id' => null, 'resolution_id' => null];
            if(\App\Services\Finance\FinancialSchema::installed())$data+=['financial_adjustment_id'=>null];
            else abort_if(!empty($data['financial_adjustment_id']),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
            abort_unless(in_array($data['settlement_method'], ['manual', 'wallet'], true) && in_array($data['source_type'], ['receipt', 'wallet', 'compensation'], true), 422);
            abort_unless(is_int($data['amount_vnd']) && $data['amount_vnd'] > 0 && $data['amount_vnd'] <= CustomerLedgerService::MAX_VND && is_int($data['deduction_vnd']) && $data['deduction_vnd'] >= 0, 422, 'Số tiền không hợp lệ.');
            $proposalEvidence = $data['evidence_attachment_id'] ?? null;
            if ($proposalEvidence) {
                $case->attachments()->findOrFail($proposalEvidence);
            }
            unset($data['evidence_attachment_id']);
            if ($existing = RefundRequest::where('idempotency_key', $data['idempotency_key'])->first()) {
                foreach (array_merge(['payment_transaction_id', 'source_ledger_id', 'resolution_id', 'amount_vnd', 'deduction_vnd', 'reason', 'settlement_method', 'source_type'], array_key_exists('financial_adjustment_id',$data)?['financial_adjustment_id']:[]) as $field) {
                    abort_unless($existing->{$field} === $data[$field], 409, 'Mã đề xuất đã dùng cho nội dung khác.');
                }
                abort_unless($existing->support_case_id === $case->id && $existing->proposed_by === $user->id, 409);

                return $existing;
            }
            if ($case->order_id) {
                abort_if(Order::findOrFail($case->order_id)->status === 'cancelled', 422, 'Đơn đã hủy và khoản thu đã được quyết toán.');
            }
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã có kết quả.');
            abort_if($data['source_type']==='compensation' && !empty($data['financial_adjustment_id']),422,'Không tạo ngân sách bồi thường từ chứng từ giảm.');
            $transaction = $data['source_type'] === 'compensation' ? null : $this->funding($case, $data['payment_transaction_id'] ?? 0, $data['source_type'], $data['source_ledger_id'], $data['financial_adjustment_id'] ?? null);
            if (app(WalletCancellationWorkflow::class)->applies($case)) {
                abort_unless($transaction instanceof PaymentTransaction && $data['settlement_method'] === 'wallet' && $data['deduction_vnd'] === 0, 422, 'Hoàn-hủy toàn bộ cọc chỉ ghi có đúng nguồn thu vào ví, không có khấu trừ nhập tay.');
                $remaining = $this->budget($transaction, $case->order_id)['available_vnd'];
                abort_unless($remaining > 0 && $data['amount_vnd'] === $remaining, 422, 'Cần hoàn toàn bộ hạn mức cọc còn hợp lệ từ nguồn đã kiểm tra.');
            }
            abort_if($data['source_type'] !== 'wallet' && $data['source_ledger_id'] !== null, 422);
            abort_if($data['source_type'] !== 'compensation' && $data['resolution_id'] !== null, 422);
            if (! $transaction) {
                abort_unless($data['settlement_method'] === 'wallet' && $data['payment_transaction_id'] === null && $data['deduction_vnd'] === 0, 422, 'Bồi thường dùng ngân sách được duyệt và ghi có số dư.');
                $this->compensation($case, $data['resolution_id'] ?? 0);
            }
            $refund = RefundRequest::create([...$data, 'support_case_id' => $case->id, 'proposed_by' => $user->id]);
            if($refund->financial_adjustment_id)app(\App\Services\Finance\FinancialRefundService::class)->reserve($refund,$case,$transaction);
            if ($proposalEvidence) {
                $this->cases->record($case, 'refund_proposal_evidence', ['refund_id' => $refund->id, 'attachment_id' => $proposalEvidence], $user->id, null, true);
            }
            $transaction ? $this->capacity($transaction) : $this->compensation($case, $refund->resolution_id);
            $this->cases->record($case, 'refund_proposed', ['refund_id' => $refund->id, 'amount_vnd' => $refund->amount_vnd], $user->id);

            return $refund;
        }, 3);
    }

    public function advance(SupportCase $case, int $id, array $data, User $user): RefundRequest
    {
        $action=$data['action'] ?? '';
        if ($action === 'approve') app(WalletCancellationWorkflow::class)->assertIndependent($case, $user);
        abort_unless(in_array($action,['review','approve','execute','reconcile','reject','request_reversal','approve_reversal','reverse'],true),422,'Thao tác hoàn tiền không hợp lệ.');
        $permission=['request_reversal'=>'propose','approve_reversal'=>'approve','reverse'=>'execute'][$action] ?? $action;
        $this->cases->authorize($user,$case,'refund.'.$permission);
        $refund=RefundRequest::where('support_case_id',$case->id)->findOrFail($id);
        if ($action === 'approve' && app(WalletCancellationWorkflow::class)->applies($case)) abort_if((int) $refund->proposed_by === (int) $user->id && ! app(WalletCancellationActorPolicy::class)->allows($case, $user), 403, 'Người lập khoản hoàn không được tự phê duyệt trong luồng hoàn và hủy đơn.');
        if(!$refund->financial_adjustment_id)return $this->advanceState($case,$id,$data,$user);
        $orders=\App\Models\FinancialAdjustmentItem::where('adjustment_id',$refund->financial_adjustment_id)->pluck('order_id')->unique()->all();
        $result=app(\App\Services\Finance\FinancialCommandService::class)->run($user,(int)$case->customer_id,$orders,'refund.'.$action,$data['idempotency_key'] ?? '',
            ['case_id'=>$case->id,'refund_id'=>$id,'input'=>$data],function()use($case,$id,$data,$user){
                $refund=$this->advanceState($case,$id,$data,$user);
                return ['refund_request_id'=>$refund->id,'status'=>$refund->status];
            });
        return RefundRequest::findOrFail($result['refund_request_id']);
    }

    private function advanceState(SupportCase $case, int $id, array $data, User $user): RefundRequest
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $action = $data['action'];
        $permission = ['request_reversal' => 'propose', 'approve_reversal' => 'approve', 'reverse' => 'execute'][$action] ?? $action;
        $this->cases->authorize($user, $case, 'refund.'.$permission);
        if (in_array($action, ['review', 'execute', 'reconcile', 'reverse'], true)) {
            abort_unless(app(CaseProcedureService::class)->canAct($user, 'accounting', 'refund.'.$permission), 403, 'Kế toán kiểm tra và thực hiện điều chỉnh tài chính; CSKH chỉ đề xuất và theo dõi.');
        }

        return DB::transaction(function () use ($case, $id, $data, $user, $action) {
            $case = $this->cases->lockFinancialContext($case);
            if (! empty($data['basis_attachment_id'])) {
                $case->attachments()->findOrFail($data['basis_attachment_id']);
            }
            $refund = RefundRequest::where('support_case_id', $case->id)->lockForUpdate()->findOrFail($id);
            $transaction = $refund->source_type === 'compensation' ? null : $this->funding($case, $refund->payment_transaction_id, $refund->source_type, $refund->source_ledger_id, $refund->financial_adjustment_id);
            $limit = $transaction ? app(CustomerLedgerService::class)->vnd($transaction->amount) : $this->compensation($case, $refund->resolution_id)->compensation_limit_vnd;
            if ($transaction) {
                $this->capacity($transaction);
            }
            if (in_array($action, ['request_reversal', 'approve_reversal', 'reverse'], true)) {
                return $this->reverse($case, $refund, $data, $user);
            }
            $selfApproval=[];
            $demo = app(WalletCancellationActorPolicy::class);
            $flow = ['review' => ['proposed', 'reviewed', 'reviewed_by'], 'approve' => ['reviewed', 'approved', 'approved_by'], 'execute' => ['approved', 'executed', 'executed_by'], 'reconcile' => ['executed', 'reconciled', 'reconciled_by']];
            if ($action === 'reject') {
                abort_unless(in_array($refund->status, ['proposed', 'reviewed', 'approved'], true), 422, 'Không thể từ chối khoản hoàn đã thực hiện.');
                $refund->status = 'rejected';
                $refund->review_note = $data['note'];
            } else {
                [$from, $to, $actor] = $flow[$action];
                if ($refund->status === $to || ($action === 'execute' && $refund->status === 'reconciled')) {
                    if ($action === 'execute') {
                        if ($refund->settlement_method === 'manual') {
                            abort_unless($refund->payment_reference === ($data['payment_reference'] ?? null) && $refund->receipt_attachment_id === ($data['receipt_attachment_id'] ?? null), 409, 'Chứng từ thực hiện không khớp.');
                        } else {
                            abort_if(! empty($data['payment_reference']) || ! empty($data['receipt_attachment_id']), 409, 'Ghi có số dư dùng chứng từ nội bộ tự động.');
                            $this->verifyCredit($case, $refund);
                        }
                    }

                    return $refund;
                }
                abort_unless($refund->status === $from, 422, 'Bước xử lý hoàn tiền không hợp lệ.');
                if ($action === 'approve') {
                    if (app(WalletCancellationWorkflow::class)->applies($case)
                        && in_array((int) $user->id, [(int) $case->created_by, (int) $refund->proposed_by], true)) {
                        $selfApproval = $demo->metadata($case, $user, 'approve_refund', $data['note']);
                    }
                    if($refund->proposed_by===$user->id){
                        abort_unless(app(SupportApprovalPolicy::class)->allowsSelfApproval($user),403,'Không được tự duyệt đề xuất của mình.');
                        $selfApproval+=app(SupportApprovalPolicy::class)->metadata($user,'refund',$data['note']);
                    }
                }
                if ($action === 'execute') {
                    app(SupportPublicPlan::class)->assertAccepted($case);
                    abort_unless(app(CaseProcedureService::class)->canAct($user, 'accounting', 'refund.execute'), 403, 'Kế toán thực hiện khoản hoàn; CSKH chỉ đề xuất và theo dõi.');
                    $this->assertOperationalBasis($case, $user, true);
                    app(WalletCancellationWorkflow::class)->assertApprovedPlan($case);
                    if ($refund->approved_by === $user->id) {
                        abort_unless($refund->settlement_method === 'wallet' && $demo->allows($case, $user), 403, 'Người duyệt và người thực hiện phải độc lập.');
                        $selfApproval = $demo->metadata($case, $user, 'execute_refund', $data['note']);
                    }
                    abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
                    if ($refund->settlement_method === 'wallet') {
                        abort_if(! empty($data['payment_reference']) || ! empty($data['receipt_attachment_id']), 409, 'Ghi có số dư dùng chứng từ nội bộ tự động.');
                        $before = app(CustomerLedgerService::class)->balance($case->customer_id, true);
                        $reference = 'VT-RF-'.$refund->id;
                        $postingKind = match ($refund->source_type) {
                            'wallet' => 'wallet_refund', 'compensation' => 'compensation', default => 'refund'
                        };
                        $postingLabel = match ($postingKind) {
                            'wallet_refund' => 'Hoàn nguyên chi ví', 'compensation' => 'Bồi thường được duyệt', default => 'Hoàn khoản thu'
                        };
                        $ledger = app(CustomerLedgerService::class)->credit($case->customer_id, $refund->amount_vnd, $postingKind, $postingLabel.' hồ sơ '.$case->code.' · '.$reference, $transaction?->payment_voucher_id, null, $user->id);
                        $refund->fill(['credited_ledger_id' => $ledger->id, 'payment_reference' => $reference, 'executed_at' => now(), 'settlement_snapshot' => [
                            'customer_id' => $case->customer_id, 'amount_vnd' => $refund->amount_vnd, 'balance_before_vnd' => $before, 'balance_after_vnd' => (int) $ledger->balance_after,
                            'ledger_id' => $ledger->id, 'reference' => $reference, 'source_type' => $refund->source_type, 'source_transaction_id' => $refund->payment_transaction_id,
                            'source_ledger_id' => $refund->source_ledger_id, 'resolution_id' => $refund->resolution_id,
                            'posting_kind' => $postingKind,
                        ]]);
                    } else {
                        $receipt = CaseAttachment::where('support_case_id', $case->id)->findOrFail($data['receipt_attachment_id'] ?? 0);
                        abort_unless($receipt->internal, 422, 'Chứng từ tài chính phải là bằng chứng nội bộ.');
                        abort_unless(! empty($data['payment_reference']), 422, 'Cần mã chứng từ hoàn tiền.');
                        abort_if(RefundRequest::where('payment_reference', $data['payment_reference'])->where('id', '!=', $refund->id)->exists(), 422, 'Chứng từ đã được sử dụng.');
                        $refund->fill(['payment_reference' => $data['payment_reference'], 'receipt_attachment_id' => $receipt->id, 'executed_at' => now()]);
                    }
                }
                if ($action === 'reconcile') {
                    abort_unless(app(CaseProcedureService::class)->canAct($user, 'accounting', 'refund.reconcile'), 403, 'Kế toán đối soát độc lập khoản hoàn.');
                    if ($refund->executed_by === $user->id) {
                        abort_unless($refund->settlement_method === 'wallet' && $demo->allows($case, $user), 403, 'Người đối soát phải độc lập với người thực hiện.');
                        $selfApproval = $demo->metadata($case, $user, 'reconcile_refund', $data['note']);
                    }
                    if ($refund->settlement_method === 'wallet') {
                        $this->verifyCredit($case, $refund);
                    }
                }
                if ($action === 'review') {
                    $eligible = (int) ($data['reviewed_eligible_vnd'] ?? 0);
                    $requests = $transaction ? $this->sourceRequests($transaction)->get() : RefundRequest::where('resolution_id', $refund->resolution_id)->where('status', '!=', 'rejected')->get();
                    abort_unless($eligible >= $requests->sum('amount_vnd') && $eligible <= $limit - $requests->sum('deduction_vnd'), 422, 'Cần xác minh hạn mức hoàn cho toàn bộ đề xuất từ nguồn sau khấu trừ.');
                    $basis = CaseAttachment::where('support_case_id', $case->id)->findOrFail($data['basis_attachment_id'] ?? 0);
                    $refund->reviewed_eligible_vnd = $eligible;
                    $refund->basis_attachment_id = $basis->id;
                    $refund->review_note = $data['note'];
                }
                $refund->status = $to;
                $refund->{$actor} = $user->id;
            }
            $refund->save();
            if($refund->financial_adjustment_id && in_array($action,['execute','reconcile','reject'],true))app(\App\Services\Finance\FinancialRefundService::class)->transition($refund,$action);
            $this->cases->record($case, 'refund_audit', ['refund_id' => $refund->id, 'action' => $action, 'note' => $data['note'], 'reviewed_eligible_vnd' => $refund->reviewed_eligible_vnd, 'basis_attachment_id' => $refund->basis_attachment_id, 'receipt_attachment_id' => $refund->receipt_attachment_id, 'action_evidence_attachment_id' => $data['basis_attachment_id'] ?? null,...$selfApproval], $user->id, null, true);
            $this->cases->record($case, 'refund_'.$action, ['refund_id' => $refund->id, 'status' => $refund->status, 'amount_vnd' => $refund->amount_vnd, 'settlement_method' => $refund->settlement_method, 'ledger_id' => $refund->credited_ledger_id, 'reference' => $refund->payment_reference,...$selfApproval], $user->id);

            return $refund;
        }, 3);
    }

    private function assertOperationalBasis(SupportCase $case, User $user, bool $execute = false): void
    {
        if (! $case->order_id && ! $case->cn_package_id && ! $case->vn_package_id) {
            return;
        }
        $context = app(CaseInvestigationService::class)->inspect($case->fresh(), $user);
        $procedure = app(CaseProcedureService::class);
        if ($case->type === 'refund' || ($case->type === 'support' && ! CaseModuleService::incident($case) && ! in_array($case->category, ['missing', 'damaged', 'item_claim', 'order_change', 'delivery_change', 'return_exchange', 'payment_issue', 'fee_dispute', 'not_received'], true)) || $procedure->verificationSteps($case, $context['guidance']['stage']) === []) {
            return;
        }
        abort_unless($procedure->verificationComplete($case, $context['guidance']['stage']) && CaseResolution::where('support_case_id', $case->id)->whereNotNull('approved_by')->where('plan', '!=', 'investigate')->exists(), 422, 'Cần xác minh, phương án và phê duyệt nghiệp vụ trước khi đề xuất/thực hiện hoàn tiền.');
        if ($execute) {
            $procedure->assertStep($case, $user, 'finance');
        }
    }

    private function compensation(SupportCase $case, int $id): CaseResolution
    {
        $resolution = CaseResolution::where('support_case_id', $case->id)->lockForUpdate()->findOrFail($id);
        abort_unless($resolution->approved_by && $resolution->approved_at && $resolution->compensation_limit_vnd > 0, 422, 'Chưa có quyết định và ngân sách bồi thường được duyệt.');
        $refunds = RefundRequest::where('resolution_id', $id)->where('status', '!=', 'rejected')->get();
        abort_if($refunds->sum('amount_vnd') > $resolution->compensation_limit_vnd || ($refunds->whereNotNull('reviewed_eligible_vnd')->min('reviewed_eligible_vnd') ?? $resolution->compensation_limit_vnd) < $refunds->sum('amount_vnd'), 422, 'Vượt ngân sách bồi thường đã duyệt.');

        return $resolution;
    }

    public function verifyCredit(SupportCase $case, RefundRequest $refund): void
    {
        $ledger = CustomerBalanceLedger::find($refund->credited_ledger_id);
        $snapshot = $refund->settlement_snapshot;
        $expectedKind = isset($snapshot['posting_kind']) ? match ($refund->source_type) {
            'wallet' => 'wallet_refund', 'compensation' => 'compensation', default => 'refund'
        } : 'refund';
        abort_unless($ledger && $ledger->type === $expectedKind && (! isset($snapshot['posting_kind']) || $snapshot['posting_kind'] === $expectedKind) && (int) $ledger->customer_id === (int) $case->customer_id
            && (int) $ledger->created_by === (int) $refund->executed_by && str_contains($ledger->description, $refund->payment_reference ?? '')
            && (int) $ledger->amount === $refund->amount_vnd && $refund->payment_reference === 'VT-RF-'.$refund->id
            && ($snapshot['ledger_id'] ?? null) === $ledger->id && ($snapshot['customer_id'] ?? null) === $case->customer_id
            && ($snapshot['amount_vnd'] ?? null) === $refund->amount_vnd
            && ($snapshot['source_transaction_id'] ?? null) === $refund->payment_transaction_id
            && ($snapshot['source_ledger_id'] ?? null) === $refund->source_ledger_id
            && ($snapshot['resolution_id'] ?? null) === $refund->resolution_id
            && ($snapshot['balance_after_vnd'] ?? null) === (int) $ledger->balance_after
            && ($snapshot['balance_before_vnd'] ?? -1) + $refund->amount_vnd === (int) $ledger->balance_after, 422, 'Không khớp chứng từ ghi có số dư.');
    }

    private function reverse(SupportCase $case, RefundRequest $refund, array $data, User $user): RefundRequest
    {
        // The customer, order and case locks also serialize consignment scope changes.
        app(ConsignmentAdvanceRevision::class)->assertRefundNotUsedForRevision($refund);
        abort_unless($refund->status === 'reconciled' && $refund->settlement_method === 'wallet', 422, 'Chỉ điều chỉnh khoản ghi có đã đối soát.');
        $this->verifyCredit($case, $refund);
        if ($data['action'] === 'request_reversal') {
            abort_if($refund->reversal_requested_by, 409, 'Đã có yêu cầu điều chỉnh.');
            $refund->fill(['reversal_requested_by' => $user->id, 'reversal_reason' => $data['note']]);
            if (in_array($case->status, ['resolved', 'closed'], true)) {
                $case->update(['status' => 'verifying', 'resolved_at' => null, 'version' => $case->version + 1]);
                $this->cases->record($case, 'status_changed', ['status' => 'verifying', 'result' => 'Hồ sơ được mở lại để kiểm tra điều chỉnh tài chính.'], $user->id);
            }
        } elseif ($data['action'] === 'approve_reversal') {
            abort_unless($refund->reversal_requested_by && ! $refund->reversal_approved_by, 422);
            abort_if($refund->reversal_requested_by === $user->id, 403, 'Không tự duyệt điều chỉnh.');
            $refund->reversal_approved_by = $user->id;
        } else {
            abort_unless($refund->reversal_approved_by, 422, 'Điều chỉnh chưa được duyệt.');
            abort_if($refund->reversal_approved_by === $user->id, 403, 'Người thực hiện phải độc lập.');
            if ($refund->reversal_ledger_id) {
                return $refund;
            }
            abort_if(app(CustomerLedgerService::class)->balance($case->customer_id, true) < $refund->amount_vnd, 422, 'Khách đã dùng số dư; chuyển xử lý công nợ riêng.');
            $ledger = app(CustomerLedgerService::class)->debit($case->customer_id, $refund->amount_vnd, 'debit', 'Điều chỉnh được duyệt cho '.$refund->payment_reference, null, null, $user->id);
            $refund->reversal_ledger_id = $ledger->id;
            if($refund->financial_adjustment_id)app(\App\Services\Finance\FinancialRefundService::class)->transition($refund,'reverse');
        }
        $refund->save();
        $this->cases->record($case, 'refund_'.$data['action'], ['refund_id' => $refund->id, 'note' => $data['note'], 'reversal_ledger_id' => $refund->reversal_ledger_id], $user->id, null, true);

        return $refund;
    }
}
