<?php

namespace App\Services\Finance;

use App\Models\{CaseResolution, FinancialAdjustment, FinancialAdjustmentItem, Order, PaymentVoucher, SupportCase, User};
use App\Services\Support\{CaseInvestigationService, CaseProcedureService, SupportApprovalPolicy, SupportCaseService, SupportPublicPlan};
use Illuminate\Support\Str;

final class FinancialAdjustmentService
{
    public function __construct(private SupportCaseService $cases, private FinancialCommandService $commands) {}

    public function preview(SupportCase $case, array $input, User $actor): array
    {
        abort_unless(FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        $this->validateInput($input);
        $this->cases->authorize($actor, $case, 'refund.propose');
        $order=$this->order($case, (int) $input['order_id']);
        $policy=$this->policy($order, $input);
        $vouchers=$this->vouchers($order);$positions=[];
        foreach ($vouchers as $voucher) {
            abort_unless($voucher->financial_version, 409, 'Nguồn phiếu lịch sử cần phân bổ/đối soát đáng tin cậy trước.');
            $engine=app(PaymentAllocationService::class);
            $positions[$voucher->id]=['before' => $engine->position($voucher), 'after' => $engine->previewCredit($voucher, $policy['items'])];
        }

        return [...$policy, 'positions' => $positions, 'notice' => 'Điều chỉnh giảm nghĩa vụ trước. Chỉ tiền thừa thực tế mới đủ điều kiện xét hoàn; chưa phải đã hoàn.'];
    }

    public function propose(SupportCase $case, array $input, User $actor): FinancialAdjustment
    {
        abort_unless(FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        $this->validateInput($input, true);
        $this->cases->authorize($actor, $case, 'refund.propose');
        $order=$this->order($case, (int) $input['order_id']);
        $result=$this->commands->run($actor, (int) $case->customer_id, [$order->id], 'adjustment.propose', $input['idempotency_key'],
            ['case_id' => $case->id, 'input' => $input], function () use ($case, $order, $input, $actor) {
                $case=$this->cases->lockFinancialContext($case);$this->assertOpenCase($case);
                abort_if(FinancialAdjustmentItem::where('order_id', $order->id)->whereHas('adjustment', fn ($q) => $q->whereIn('status', ['draft', 'pending_approval', 'approved']))->exists(),
                    409, 'Đơn đã có chứng từ đang xử lý. Hoàn tất hoặc hủy chứng từ đó trước khi lập lần điều chỉnh tiếp theo.');
                $evidence=$case->attachments()->findOrFail($input['evidence_attachment_id']);
                abort_unless($evidence->internal, 422, 'Cần căn cứ tài chính nội bộ thuộc đúng hồ sơ.');
                $preview=$this->preview($case, $input, $actor);
                $source=$input['policy_reason'] === 'logistics_fee_reduction'
                    ? PaymentVoucher::findOrFail($preview['items'][0]['calculation_snapshot']['source_voucher_id'])
                    : $this->vouchers($order)->sortByDesc(fn ($v) => ! $v->isDeposit())->first();
                $resolution=CaseResolution::where('support_case_id', $case->id)->first();
                $document=FinancialAdjustment::create(['adjustment_code' => 'DC-'.Str::ulid(), 'customer_id' => $case->customer_id,
                    'support_case_id' => $case->id, 'resolution_id' => $resolution?->id, 'original_voucher_id' => $source?->id,
                    'original_invoice_id' => $source?->invoice?->id, 'evidence_attachment_id' => $evidence->id,
                    'adjustment_type' => 'credit', 'policy_reason' => $input['policy_reason'], 'total_amount_vnd' => $preview['total_amount_vnd'],
                    'reason' => $input['reason'], 'status' => 'draft', 'created_by' => $actor->id, 'idempotency_key' => $input['idempotency_key'],
                    'request_hash' => FinancialCommandService::hash($input), 'metadata' => ['policy_input' => $input, 'preview' => $preview, 'policy_version' => 1]]);
                foreach ($preview['items'] as $line) $document->items()->create($line+['reason' => $input['reason']]);
                $this->cases->record($case, 'financial_adjustment_drafted', ['adjustment_id' => $document->id, 'amount_vnd' => $document->total_amount_vnd], $actor->id, null, true);
                return ['adjustment_id' => $document->id, 'status' => $document->status, 'version' => $document->version];
            });

        return FinancialAdjustment::with('items')->findOrFail($result['adjustment_id']);
    }

    public function act(SupportCase $case, FinancialAdjustment $document, array $input, User $actor): FinancialAdjustment
    {
        abort_unless(FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        validator($input, ['action'=>'required|in:submit,approve,post,reject,cancel', 'version'=>'required|integer|min:1',
            'note'=>'required|string|min:10|max:2000', 'idempotency_key'=>'required|string'])->validate();
        abort_unless((int) $document->support_case_id === (int) $case->id && (int) $document->customer_id === (int) $case->customer_id, 404);
        $action=$input['action'];
        if ($action === 'approve') app(\App\Services\Support\WalletCancellationWorkflow::class)->assertIndependent($case, $actor);
        $permission=match ($action) { 'submit' => 'propose', 'approve' => 'approve', 'post' => 'execute', 'reject', 'cancel' => 'reject', default => abort(422, 'Thao tác không hợp lệ.') };
        $this->cases->authorize($actor, $case, 'refund.'.$permission);
        if ($action === 'post') abort_unless(app(CaseProcedureService::class)->canAct($actor, 'accounting', 'refund.execute'), 403, 'Kế toán đủ quyền thực hiện ghi sổ.');
        $ids=$document->items()->pluck('order_id')->unique()->values()->all();
        $command=$action === 'submit' ? 'adjustment.submit' : 'adjustment.'.($document->reversal_of_id ? 'reversal_' : '').$action;
        if (in_array($action, ['reject', 'cancel'], true)) $command='adjustment.'.$action;
        $result=$this->commands->run($actor, (int) $case->customer_id, $ids, $command, $input['idempotency_key'],
            ['case_id' => $case->id, 'adjustment_id' => $document->id, 'input' => $input], function () use ($case, $document, $input, $actor, $action) {
                $case=$this->cases->lockFinancialContext($case);$this->assertOpenCase($case);
                $document=FinancialAdjustment::with('items')->lockForUpdate()->findOrFail($document->id);
                abort_unless($document->version === (int) $input['version'], 409, 'Chứng từ đã thay đổi. Tải lại trước khi xử lý.');
                $metadata=$document->metadata;
                $demoAudit = [];
                $demo = app(\App\Services\Support\WalletCancellationActorPolicy::class);

                if ($action === 'submit') {
                    abort_unless(in_array($document->status, $document->reversal_of_id ? ['draft','rejected','cancelled'] : ['draft','rejected'], true), 409, 'Chỉ gửi duyệt bản nháp/bị từ chối; đề nghị đảo đã hủy được trình lại với phiên bản mới.');
                    $this->assertPolicyUnchanged($document);
                    $document->update(['status' => 'pending_approval', 'version' => $document->version+1]);
                } elseif ($action === 'approve') {
                    abort_unless($document->status === 'pending_approval', 409, 'Chứng từ chưa chờ duyệt.');
                    if ((int) $document->created_by === (int) $actor->id) {
                        abort_if(app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($case) && ($document->reversal_of_id || ! $demo->allows($case, $actor)), 403, 'Chứng từ giảm cho hồ sơ hoàn và hủy cần người phê duyệt độc lập.');
                        if (app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($case)) {
                            $demoAudit = $demo->metadata($case, $actor, 'approve_adjustment', $input['note']);
                        }
                        $metadata['self_approval']=app(SupportApprovalPolicy::class)->metadata($actor, 'financial_adjustment', $input['note']);
                    }
                    $this->assertPolicyUnchanged($document);
                    $resolution=$this->basis($case, $document->policy_reason, $actor);
                    $metadata['approved_resolution']=$resolution->only(['id', 'version', 'plan', 'root_cause', 'responsible_party', 'approved_by', 'approved_at']);
                    $metadata['approval_note']=$input['note'];
                    $document->update(['status' => 'approved', 'resolution_id' => $resolution->id, 'approved_by' => $actor->id, 'approved_at' => now(), 'version' => $document->version+1, 'metadata' => $metadata]);
                } elseif ($action === 'post') {
                    abort_unless($document->status === 'approved' && ((int) $document->approved_by !== (int) $actor->id || (! $document->reversal_of_id && $demo->allows($case, $actor))), 403, 'Cần chứng từ đã duyệt và người ghi sổ độc lập người duyệt.');
                    $resolution=$this->basis($case, $document->policy_reason, $actor);
                    abort_unless(($metadata['approved_resolution']['id'] ?? null) === $resolution->id && ($metadata['approved_resolution']['version'] ?? null) === $resolution->version, 409, 'Phương án nghiệp vụ đã đổi, cần duyệt lại chứng từ.');
                    $this->assertPolicyUnchanged($document);
                    app(SupportPublicPlan::class)->assertAccepted($case);
                    app(\App\Services\Support\SupportApproval::class)->assertFinancialExecution($case);
                    if ((int) $document->approved_by === (int) $actor->id) {
                        $demoAudit = $demo->metadata($case, $actor, 'post_adjustment', $input['note']);
                    }
                    app(FinancialPostingService::class)->post($document, $actor);
                } else {
                    abort_unless(in_array($document->status, ['draft', 'pending_approval', 'approved'], true), 409, 'Không hủy/từ chối chứng từ đã ghi sổ.');
                    $metadata['decision_note']=$input['note'];
                    $document->update(['status' => $action === 'reject' ? 'rejected' : 'cancelled', 'version' => $document->version+1, 'metadata' => $metadata]);
                }
                $this->cases->record($case, 'financial_adjustment_'.$action, ['adjustment_id' => $document->id, 'status' => $document->status, 'version' => $document->version,
                    'amount_vnd' => $document->total_amount_vnd, 'note' => $input['note'], ...$demoAudit], $actor->id, null, true);
                if($action==='post')app(\App\Services\Support\SupportApproval::class)->sync($case->fresh(),$actor);
                return ['adjustment_id' => $document->id, 'status' => $document->status, 'version' => $document->version];
            });

        return FinancialAdjustment::with('items')->findOrFail($result['adjustment_id']);
    }

    public function proposeReversal(SupportCase $case, FinancialAdjustment $original, array $input, User $actor): FinancialAdjustment
    {
        abort_unless(FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        $this->cases->authorize($actor, $case, 'refund.propose');
        abort_unless((int) $original->support_case_id === (int) $case->id && (int) $original->customer_id === (int) $case->customer_id, 404);
        validator($input, ['reason'=>'required|string|min:10|max:2000', 'evidence_attachment_id'=>'required|integer|min:1', 'idempotency_key'=>'required|string'])->validate();
        $ids=$original->items()->pluck('order_id')->unique()->all();
        $result=$this->commands->run($actor, (int) $case->customer_id, $ids, 'adjustment.reversal_propose', $input['idempotency_key'],
            ['case_id'=>$case->id, 'original_id'=>$original->id, 'input'=>$input], function () use ($case, $original, $input, $actor, $ids) {
                $case=$this->cases->lockFinancialContext($case);$this->assertOpenCase($case);
                $original=FinancialAdjustment::with('items')->lockForUpdate()->findOrFail($original->id);
                abort_unless($original->status === 'posted' && $original->adjustment_type === 'credit', 409, 'Chỉ đảo chứng từ giảm đã ghi sổ; không tự tạo khoản truy thu mới.');
                abort_if(FinancialAdjustment::where('reversal_of_id', $original->id)->exists(), 409, 'Chứng từ đã có yêu cầu đảo.');
                abort_if(FinancialAdjustmentItem::whereIn('order_id', $ids)->whereHas('adjustment', fn ($q)=>$q->whereIn('status',['draft','pending_approval','approved']))->exists(), 409, 'Đơn còn chứng từ đang xử lý.');
                $evidence=$case->attachments()->findOrFail($input['evidence_attachment_id']);
                abort_unless($evidence->internal, 422, 'Cần căn cứ nội bộ cho việc đảo chứng từ.');
                $document=FinancialAdjustment::create(['adjustment_code'=>'DC-'.Str::ulid(), 'customer_id'=>$case->customer_id,
                    'support_case_id'=>$case->id, 'resolution_id'=>$original->resolution_id, 'original_voucher_id'=>$original->original_voucher_id,
                    'original_invoice_id'=>$original->original_invoice_id, 'evidence_attachment_id'=>$evidence->id,
                    'adjustment_type'=>'debit', 'policy_reason'=>$original->policy_reason, 'total_amount_vnd'=>$original->total_amount_vnd,
                    'reason'=>$input['reason'], 'status'=>'draft', 'created_by'=>$actor->id, 'reversal_of_id'=>$original->id,
                    'idempotency_key'=>$input['idempotency_key'], 'request_hash'=>FinancialCommandService::hash($input),
                    'metadata'=>['policy_version'=>1, 'reversal_original_snapshot'=>$original->only(['id','adjustment_code','total_amount_vnd','posted_at'])]]);
                foreach ($original->items as $item) {
                    $line=$item->only(['order_id','order_item_id','payment_voucher_item_id','invoice_item_id','service_charge_id','component_type','reduction_kind','affected_quantity','eligible_goods_vnd','amount_vnd','calculation_snapshot']);
                    $document->items()->create($line+['reason'=>$input['reason']]);
                }
                $this->cases->record($case, 'financial_reversal_drafted', ['adjustment_id'=>$document->id,'reversal_of_id'=>$original->id], $actor->id, null, true);
                return ['adjustment_id'=>$document->id, 'version'=>$document->version, 'status'=>$document->status];
            });
        return FinancialAdjustment::with('items')->findOrFail($result['adjustment_id']);
    }

    private function validateInput(array $input, bool $proposal = false): void
    {
        $rules=['order_id'=>'required|integer|min:1', 'policy_reason'=>'required|in:'.implode(',', [...PurchaseAdjustmentPolicy::REASONS, 'logistics_fee_reduction']),
            'goods'=>'present|array|max:200', 'goods.*.order_item_id'=>'required|integer|min:1|distinct',
            'goods.*.amount_vnd'=>'required|integer|min:1|max:'.\App\Services\Payments\CustomerLedgerService::MAX_VND,
            'goods.*.affected_quantity'=>'required|integer|min:0', 'special_fee_reduction_vnd'=>'sometimes|integer|min:0|max:'.\App\Services\Payments\CustomerLedgerService::MAX_VND,
            'logistics'=>'sometimes|array|max:200', 'logistics.*.voucher_id'=>'required|integer|min:1', 'logistics.*.component_key'=>'required|string|max:255',
            'logistics.*.amount_vnd'=>'required|integer|min:1|max:'.\App\Services\Payments\CustomerLedgerService::MAX_VND];
        if ($proposal) $rules+=['reason'=>'required|string|min:10|max:2000', 'evidence_attachment_id'=>'required|integer|min:1', 'idempotency_key'=>'required|string'];
        validator($input, $rules)->validate();
    }

    private function order(SupportCase $case, int $orderId): Order
    {
        abort_unless($case->customer_id && (! $case->order_id || (int) $case->order_id === $orderId), 422, 'Đơn không thuộc phạm vi hồ sơ.');
        $order=Order::where('customer_id', $case->customer_id)->findOrFail($orderId);
        $trusted=$order->financial_policy_version || $this->vouchers($order)->contains(fn ($v) => (bool) $v->financial_version);
        abort_unless($trusted, 409, 'Đơn lịch sử chưa có căn cứ phân bổ tài chính tin cậy. Cần đối soát, không áp dụng phí hồi tố.');
        return $order;
    }

    private function vouchers(Order $order)
    {
        return PaymentVoucher::where('customer_id', $order->customer_id)->whereNull('cancelled_at')
            ->where(fn ($q) => $q->where('order_id', $order->id)->orWhereHas('packages', fn ($p) => $p->where('order_id', $order->id)))->orderBy('id')->get();
    }

    private function assertPolicyUnchanged(FinancialAdjustment $document): void
    {
        if ($document->reversal_of_id) {
            $original=FinancialAdjustment::findOrFail($document->reversal_of_id);
            abort_unless($original->status === 'posted' && $original->adjustment_type === 'credit' && $original->total_amount_vnd === $document->total_amount_vnd, 409, 'Không khớp chứng từ gốc cần đảo.');
            return;
        }
        $input=$document->metadata['policy_input'];
        $order=Order::findOrFail($input['order_id']);
        $now=$this->policy($order, $input);
        $old=$document->metadata['preview'];
        abort_unless($now['history_hash'] === $old['history_hash'] && FinancialCommandService::hash($now['items']) === FinancialCommandService::hash($old['items']), 409,
            'Cơ sở hoặc công mua đã thay đổi. Không dùng quyết định cũ; cần lập/duyệt lại phương án.');
    }

    private function assertOpenCase(SupportCase $case): void
    {
        abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 409, 'Hồ sơ đã kết thúc; cần mở lại theo quy trình.');
        abort_if($case->type === 'support' && in_array($case->category, ['consultation', 'account_service'], true), 422, 'Hồ sơ tư vấn không phải căn cứ điều chỉnh tiền.');
    }

    private function policy(Order $order, array $input): array
    {
        if ($input['policy_reason'] === 'logistics_fee_reduction') {
            abort_unless(($input['goods'] ?? []) === [] && (int) ($input['special_fee_reduction_vnd'] ?? 0) === 0, 422, 'Điều chỉnh logistics không gồm tiền hàng hoặc phí mua hộ.');
            return app(LogisticsAdjustmentPolicy::class)->preview($order, $input['logistics'] ?? []);
        }
        abort_if(($input['logistics'] ?? []) !== [], 422, 'Phí logistics cần phương án riêng có nguồn phiếu.');
        return app(PurchaseAdjustmentPolicy::class)->preview($order, $input['policy_reason'], $input['goods'] ?? [], (int) ($input['special_fee_reduction_vnd'] ?? 0));
    }

    private function basis(SupportCase $case, string $reason, User $actor): CaseResolution
    {
        $resolution=CaseResolution::where('support_case_id', $case->id)->lockForUpdate()->firstOrFail();
        abort_unless($resolution->approved_by && $resolution->approved_at && $resolution->plan !== 'investigate', 422, 'Cần phương án nghiệp vụ đã được duyệt.');
        abort_unless(in_array($resolution->plan,['refund','cancel','return','source_update'],true),422,
            'Phương án thay thế/giao tiếp/đổi hàng không tự tạo quyền giảm tiền hoặc hoàn phí. Cần phương án tài chính riêng được duyệt.');
        $context=app(CaseInvestigationService::class)->inspect($case, $actor);
        abort_unless(app(CaseProcedureService::class)->verificationComplete($case, $context['guidance']['stage']), 422, 'Cần xác minh và chứng cứ từ đúng bộ phận.');
        $valid=match ($reason) {
            'before_purchase_cancel' => $resolution->plan === 'cancel',
            'customer_cancel' => $resolution->responsible_party === 'customer' && in_array($resolution->root_cause, ['customer_request', 'shop_cancel_accepted'], true),
            'customer_exchange' => $case->type!=='cancel' && $resolution->responsible_party === 'customer' && in_array($resolution->root_cause, ['customer_request', 'shop_cancel_accepted'], true),
            'shop_cancel' => $resolution->root_cause === 'shop_cancel_accepted' && $resolution->responsible_party === 'shop',
            'shop_out_of_stock', 'shop_missing' => $resolution->root_cause === 'shop_shortage' && $resolution->responsible_party === 'shop',
            'shop_wrong' => $resolution->root_cause === 'wrong_receipt' && $resolution->responsible_party === 'shop',
            'staff_wrong' => $resolution->root_cause === 'wrong_receipt' && $resolution->responsible_party === 'viettrung',
            'special_fee_waiver' => in_array($resolution->plan, ['refund', 'source_update', 'cancel'], true),
            'logistics_fee_reduction' => in_array($resolution->plan, ['refund', 'source_update', 'cancel', 'return'], true),
            default => false,
        };
        abort_unless($valid, 422, 'Nguyên nhân/trách nhiệm giảm phí không khớp phương án nghiệp vụ được duyệt.');
        return $resolution;
    }
}
