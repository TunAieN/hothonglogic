<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SupportPublicPlan
{
    private function financeSignature(SupportCase $case): string
    {
        return hash('sha256', $case->refunds()->whereIn('status', ['approved', 'executed', 'reconciled'])->whereNull('reversal_ledger_id')->orderBy('id')->get(['id', 'amount_vnd', 'deduction_vnd'])->toJson());
    }

    public function current(SupportCase $case): ?array
    {
        $event = $case->actions()->where('action', 'plan_published')->latest('id')->first();
        if (! $event) {
            return null;
        }
        $decision = $case->actions()->where('action', 'plan_customer_decision')->where('data->plan_id', $event->id)->latest('id')->first();
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        $outdated = ($event->data['resolution_id'] ?? null) !== $resolution?->id || ($event->data['resolution_version'] ?? null) !== $resolution?->version
            || (isset($event->data['finance_signature']) && $event->data['finance_signature'] !== $this->financeSignature($case))
            || $case->actions()->whereIn('action', ['reopened', 'work_clarification_requested'])->where('id', '>', $event->id)->exists();

        return ['id' => $event->id, 'summary' => $event->data['summary'], 'requires_acceptance' => $event->data['requires_acceptance'],
            'approved_refund_vnd' => $event->data['approved_refund_vnd'], 'deduction_vnd' => $event->data['deduction_vnd'],
            'published_at' => $event->created_at?->toISOString(), 'decision' => $decision?->data['decision'],
            'state' => $outdated ? 'outdated' : ($decision?->data['decision'] ?? ($event->data['requires_acceptance'] ? 'waiting' : 'published'))];
    }

    public function publish(SupportCase $case, array $data, User $actor): array
    {
        app(SupportCaseService::class)->authorize($actor, $case);
        abort_unless(! CaseModuleService::incident($case) && app(CaseProcedureService::class)->canAct($actor, 'customer_service'), 403, 'CSKH công bố phương án cho khách tại yêu cầu hỗ trợ.');

        return DB::transaction(function () use ($case, $data, $actor) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            $hash = hash('sha256', json_encode(collect($data)->except('version')->all()));
            if ($event = $case->actions()->where('action', 'plan_published')->where('data->idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($event->user_id === $actor->id && $event->data['request_hash'] === $hash, 409, 'Mã công bố đã dùng cho nội dung khác.');

                return $this->current($case);
            }
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi. Vui lòng tải lại.');
            abort_if(in_array($case->status, ['closed', 'rejected', 'resolved'], true), 422, 'Hồ sơ đã kết thúc.');
            abort_unless($case->assigned_to && $case->status !== 'open', 422, 'CSKH cần tiếp nhận và có người phụ trách trước khi công bố phương án.');
            $context = app(CaseInvestigationService::class)->inspect($case, $actor);
            abort_unless(app(CaseProcedureService::class)->verificationComplete($case, $context['guidance']['stage']), 422, 'Còn công việc xác minh hoặc yêu cầu bổ sung chưa hoàn tất.');
            $resolution = CaseResolution::where('support_case_id', $case->id)->first();
            if (in_array($case->category, ['cancel', 'order_change', 'delivery_change', 'payment_issue', 'fee_dispute', 'not_received', 'item_claim', 'return_exchange'], true)) {
                abort_unless($resolution, 422, 'Cần tổng hợp phương án sau xác minh trước khi công bố cho khách.');
            }
            abort_if($resolution && ! $resolution->approved_by && $resolution->plan !== 'explain', 422, 'Phương án nghiệp vụ phải được duyệt trước khi công bố.');
            $requires = (bool) ($data['requires_acceptance'] ?? false) || in_array($resolution?->plan, ['source_update', 'return', 'exchange'], true);
            $refunds = $case->refunds()->whereIn('status', ['approved', 'executed', 'reconciled'])->whereNull('reversal_ledger_id')->get();
            app(SupportCaseService::class)->record($case, 'plan_published', [
                'summary' => $data['summary'], 'requires_acceptance' => $requires, 'resolution_id' => $resolution?->id, 'resolution_version' => $resolution?->version,
                'approved_refund_vnd' => (int) $refunds->sum('amount_vnd'), 'deduction_vnd' => (int) $refunds->sum('deduction_vnd'),
                'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                'finance_signature' => $this->financeSignature($case),
            ], $actor->id);
            $case->increment('version');

            return $this->current($case);
        });
    }

    public function decide(SupportCase $case, array $data, int $accountId): array
    {
        return DB::transaction(function () use ($case, $data, $accountId) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            $plan = $this->current($case);
            abort_unless($plan && $plan['id'] === $data['plan_id'] && $plan['state'] !== 'outdated', 409, 'Phương án đã thay đổi; hãy tải lại trước khi xác nhận.');
            abort_if(in_array($case->status, ['closed', 'rejected', 'resolved'], true) || ! $plan['requires_acceptance'], 422, 'Không còn yêu cầu xác nhận phương án.');
            if ($existing = $case->actions()->where('action', 'plan_customer_decision')->where('data->idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($existing->customer_account_id === $accountId && $existing->data['plan_id'] === $data['plan_id'] && $existing->data['decision'] === $data['decision'], 409, 'Mã xác nhận đã được dùng.');

                return $this->current($case);
            }
            abort_if($plan['decision'] !== null, 409, 'Phương án đã có phản hồi. CSKH cần công bố phiên bản mới nếu thay đổi.');
            app(SupportCaseService::class)->record($case, 'plan_customer_decision', $data, null, $accountId);
            $case->increment('version');

            return $this->current($case);
        });
    }

    public function assertAccepted(SupportCase $case): void
    {
        $plan = $this->current($case);
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        $mustPublish = in_array(app(SupportCatalog::class)->key($case), ['order_change', 'delivery_change', 'return_exchange'], true) && in_array($resolution?->plan, ['source_update', 'return', 'exchange'], true);
        abort_if($mustPublish && ! $plan, 422, 'Cần công bố phương án để khách xác nhận trước khi thực hiện.');
        abort_if($plan && ($plan['state'] === 'outdated' || ($plan['requires_acceptance'] && $plan['state'] !== 'accept')), 422, 'Phương án đang chờ khách xác nhận, bị từ chối hoặc đã thay đổi.');
    }
}
