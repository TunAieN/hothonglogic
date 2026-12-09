<?php

namespace App\Services\Support;

use App\Models\SupportCase;
use App\Models\User;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;

/** Proposal readiness is derived from observations, never a source or money mutation. */
class SupportProposal
{
    public function context(SupportCase $case, User $actor, ?array $facts = null): array
    {
        $facts ??= app(CaseInvestigationService::class)->inspect($case, $actor);
        $issues = $facts['conflicts'] ?? [];
        $known = ['pending', 'awaiting_deposit', 'deposited', 'purchasing', 'purchase_confirmed', 'waiting_cn_warehouse', 'receiving', 'shipped', 'completed', 'cancelled'];
        if ($case->type === 'cancel' && (! $case->order || ! in_array($case->order->status, $known, true) || ($facts['guidance']['stage'] ?? 'unknown') === 'unknown')) {
            $issues[] = 'Trạng thái mua tại shop hoặc dữ liệu Order chưa được xác minh từ nguồn. Cần xác minh thêm trước khi kết luận.';
        }
        $work = $case->workItems()->where('status', 'completed')->whereNull('details->customer_withdrawal')->get();
        $positive = false; $negative = false;
        foreach ($work as $w) {
            if ($work->contains(fn ($new) => ($new->details['parent_work_id'] ?? null) === $w->id && ! empty($new->details['clarification']))) continue;
            $text = mb_strtolower(($w->result ?? '').' '.($w->details['conclusion'] ?? ''));
            $positive = $positive || (bool) preg_match('/đã\s+mua\b/u', $text);
            $negative = $negative || (bool) preg_match('/(?:chưa|không)\s+mua\b/u', $text);
            if (! empty($w->details['missing_conditions'])) $issues[] = 'Công việc #'.$w->id.' còn điều kiện chưa rõ: '.$w->details['missing_conditions'];
        }
        $sourcePurchased = collect($facts['purchases'] ?? [])->contains(fn ($p) => in_array($p['status'], ['confirmed', 'completed'], true));
        if (($positive && $negative) || ($sourcePurchased && $negative)) $issues[] = 'Thông tin xác minh và trạng thái nguồn chưa thống nhất. Có báo cáo đã mua và chưa mua; cần công việc bổ sung đối chiếu trước khi trình phương án tác động hàng/tiền.';
        $draft = $case->actions()->where('action', 'resolution_draft_saved')->where('user_id', $actor->id)->latest('id')->first();
        return ['issues' => array_values(array_unique($issues)), 'can_submit' => $issues === [], 'draft' => $draft ? ['draft_version' => $draft->id, 'base_resolution_version' => $draft->data['base_resolution_version'] ?? 0, 'values' => $draft->data['values'], 'saved_at' => $draft->created_at] : null];
    }

    public function draft(SupportCase $case, User $actor, array $data): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor, $case, 'update');
        abort_unless(app(CaseProcedureService::class)->canAct($actor, CaseModuleService::incident($case) ? $case->department : 'customer_service'), 403);
        return DB::transaction(function () use ($case, $actor, $data) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected']), 422, 'Hồ sơ đã kết thúc; không lưu nháp mới.');
            ksort($data['values']);
            $hash = hash('sha256', json_encode($data['values']));
            $prior = $case->actions()->where('action', 'resolution_draft_saved')->where('data->idempotency_key', $data['idempotency_key'])->first();
            $latest = $case->actions()->where('action', 'resolution_draft_saved')->where('user_id', $actor->id)->latest('id')->value('id') ?? 0;
            if ($prior) {
                abort_unless($latest === $prior->id, 409, 'Bản nháp đã được thay thế; tải lại để đối chiếu.');
                abort_unless($prior->user_id === $actor->id && hash_equals($prior->data['request_hash'], $hash), 409, 'Mã lưu nháp đã dùng với nội dung khác.');
                return ['draft_version' => $prior->id, 'saved_at' => $prior->created_at];
            }
            $latest = $case->actions()->where('action', 'resolution_draft_saved')->where('user_id', $actor->id)->latest('id')->value('id') ?? 0;
            abort_unless($latest === (int) $data['draft_version'], 409, 'Bản nháp đã thay đổi ở phiên khác. Giữ nội dung và tải lại trước khi lưu.');
            if (! empty($data['values']['evidence_attachment_id'])) {
                $case->attachments()->findOrFail($data['values']['evidence_attachment_id']);
                if (in_array($data['values']['evidence_attachment_id'], app(CaseEvidenceService::class)->financialIds($case))) app(\App\Services\Auth\PermissionService::class)->authorize($actor, 'support_cases.refund.read');
            }
            $entry = app(SupportCaseService::class)->record($case, 'resolution_draft_saved', ['values' => $data['values'], 'request_hash' => $hash, 'idempotency_key' => $data['idempotency_key'], 'base_resolution_version' => \App\Models\CaseResolution::where('support_case_id', $case->id)->value('version') ?? 0], $actor->id, null, true);
            return ['draft_version' => $entry->id, 'saved_at' => $entry->created_at];
        }, 3);
    }

    public function assertReady(SupportCase $case, User $actor, string $plan): void
    {
        if (CaseModuleService::incident($case) || in_array($plan, ['investigate', 'explain', 'reject_claim'], true)) return;
        $context = $this->context($case, $actor);
        abort_unless($context['can_submit'], 422, 'Chưa thể trình duyệt: '.implode(' ', $context['issues']));
    }
}
