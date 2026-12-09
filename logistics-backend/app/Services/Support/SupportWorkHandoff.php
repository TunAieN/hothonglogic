<?php

namespace App\Services\Support;

use App\Models\CaseWorkItem;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Orders\PurchaseOwnershipService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SupportWorkHandoff
{
    public function prepare(SupportCase $case, array $data): array
    {
        $mode = $data['assignment_mode'] ?? (! empty($data['assigned_to']) ? 'person' : ($data['department'] === 'sales' ? 'owner' : 'queue'));
        unset($data['assignment_mode']);
        abort_if($mode === 'owner' && $data['department'] !== 'sales', 422, 'Người mua phụ trách chỉ nhận công việc mua hộ.');
        if ($mode === 'owner' && $data['department'] === 'sales') {
            $owner = $case->order ? app(PurchaseOwnershipService::class)->assignment($case->order)?->owner : null;
            $data['assigned_to'] = $owner && app(PurchaseOwnershipService::class)->eligible($owner) && app(SupportWorkAccess::class)->canReceive($owner, 'sales') ? $owner->id : null;
        } elseif ($mode === 'queue') {
            $data['assigned_to'] = null;
        }
        abort_if($mode === 'person' && empty($data['assigned_to']), 422, 'Chọn nhân viên được giao trực tiếp.');
        $sla = config('support_center.work_sla.'.$data['kind'], config('support_center.work_sla.default'));
        $data['due_at'] = $data['due_at'] ?? now()->addMinutes($sla['resolve_minutes']);
        $data['details'] = [...($data['details'] ?? []), 'assignment_mode' => $mode, 'assigned_at' => now()->toISOString(), 'accept_due_at' => now()->addMinutes($sla['accept_minutes'])->toISOString(), 'wait_minutes' => $sla['wait_minutes']];

        return $data;
    }

    public function completed(SupportCase $case, CaseWorkItem $work, User $actor): void
    {
        $parent = ! empty($work->details['parent_work_id']) ? $case->workItems()->lockForUpdate()->find($work->details['parent_work_id']) : null;
        if ($parent && ! in_array($parent->status, ['completed', 'rejected'], true)) {
            $parent->details = [...($parent->details ?? []), 'returned_child_ids' => array_values(array_unique([...($parent->details['returned_child_ids'] ?? []), $work->id]))];
            $parent->version++;
            $parent->save();
        }
        $event = app(SupportCaseService::class)->record($case, 'work_result_returned', ['work_id' => $work->id, 'parent_work_id' => $parent?->id, 'requested_by' => $work->created_by, 'department' => $work->department, 'manager_id' => $case->assigned_to], $actor->id, null, true);
        foreach (array_unique(array_filter([$work->created_by, $parent?->assigned_to])) as $recipient) {
            if ($recipient !== $actor->id && User::whereKey($recipient)->where('status', 'active')->exists()) {
                DB::table('case_staff_notifications')->insertOrIgnore(['support_case_id' => $case->id, 'case_action_id' => $event->id, 'user_id' => $recipient, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function notifyAssignee(SupportCase $case, CaseWorkItem $work, int $actionId): void
    {
        if ($work->assigned_to && User::whereKey($work->assigned_to)->where('status', 'active')->exists() && ! DB::table('case_staff_notifications')->where('case_action_id', $actionId)->where('user_id', $work->assigned_to)->exists()) {
            DB::table('case_staff_notifications')->insertOrIgnore(['support_case_id' => $case->id, 'case_action_id' => $actionId, 'user_id' => $work->assigned_to, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function signals(SupportCase $case): array
    {
        $returned = $case->actions()->where('action', 'work_result_returned')->get();
        $reviewed = $case->actions()->whereIn('action', ['work_result_reviewed', 'work_clarification_requested'])->pluck('data');

        return $returned->filter(fn ($a) => ! $reviewed->contains(fn ($d) => ($d['result_action_id'] ?? null) === $a->id))->map(fn ($a) => ['id' => $a->id, 'work_id' => $a->data['work_id'], 'department' => $a->data['department'], 'returned_at' => $a->created_at?->toISOString()])->values()->all();
    }

    public function review(SupportCase $source, array $data, User $actor): void
    {
        app(SupportCaseService::class)->authorize($actor, $source);
        abort_unless(app(CaseProcedureService::class)->canAct($actor, 'customer_service'), 403);
        DB::transaction(function () use ($source, $data, $actor) {
            $case = SupportCase::lockForUpdate()->findOrFail($source->id);
            if ($prior = $case->actions()->whereIn('action', ['work_result_reviewed', 'work_clarification_requested'])->where('data->idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($prior->user_id === $actor->id && ($prior->data['result_action_id'] ?? null) === $data['result_action_id'] && ($prior->data['note'] ?? null) === $data['note'] && ($prior->data['decision'] ?? null) === $data['decision'], 409);

                return;
            }
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi.');
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            $event = $case->actions()->where('action', 'work_result_returned')->findOrFail($data['result_action_id']);
            $work = $case->workItems()->findOrFail($event->data['work_id']);
            abort_if($case->actions()->whereIn('action', ['work_result_reviewed', 'work_clarification_requested'])->where('data->result_action_id', $event->id)->exists(), 409, 'Kết quả đã được xem xét.');
            if ($data['decision'] === 'clarify') {
                // New follow-up preserves the completed result and its immutable evidence.
                $assignee = $work->assigned_to ? User::find($work->assigned_to) : null;
                $assigneeId = $assignee && $assignee->status === 'active' && app(SupportWorkAccess::class)->canReceive($assignee, $work->department) ? $assignee->id : null;
                $follow = $this->prepare($case, ['kind' => $work->kind, 'department' => $work->department, 'assigned_to' => $assigneeId, 'assignment_mode' => $assigneeId ? 'person' : 'queue', 'title' => 'Bổ sung: '.mb_substr($work->title, 0, 230), 'required' => true, 'details' => ['parent_work_id' => $work->id, 'clarification' => $data['note']], 'idempotency_key' => $data['idempotency_key']]);
                $follow = CaseWorkItem::create([...$follow, 'support_case_id' => $case->id, 'created_by' => $actor->id]);
            }
            $action = app(SupportCaseService::class)->record($case, $data['decision'] === 'clarify' ? 'work_clarification_requested' : 'work_result_reviewed', $data, $actor->id, null, true);
            if (isset($follow)) {
                $this->notifyAssignee($case, $follow, $action->id);
            }
            $case->increment('version');
        });
    }

    public function overdue(): int
    {
        $count = 0;
        CaseWorkItem::whereNotIn('status', ['completed', 'rejected'])->whereHas('supportCase', fn ($q) => $q->whereNotIn('status', ['closed', 'resolved', 'rejected']))->orderBy('id')->chunkById(100, function ($works) use (&$count) {
            foreach ($works as $work) {
                DB::transaction(function () use ($work, &$count) {
                    $case = SupportCase::lockForUpdate()->findOrFail($work->support_case_id);
                    $work = CaseWorkItem::lockForUpdate()->findOrFail($work->id);
                    if (in_array($work->status, ['completed', 'rejected'], true)) {
                        return;
                    }
                    $due = empty($work->details['claimed_at']) ? ($work->details['accept_due_at'] ?? $work->due_at) : (in_array($work->status, ['waiting_shop', 'waiting_partner', 'waiting_information'], true) ? ($work->details['wait_due_at'] ?? $work->due_at) : $work->due_at);
                    if (! $due || now()->lte(Carbon::parse($due))) {
                        return;
                    }
                    $key = $work->id.':'.$work->version.':'.(empty($work->details['claimed_at']) ? 'accept' : 'resolve');
                    if ($case->actions()->where('action', 'work_sla_overdue')->where('data->sla_key', $key)->exists()) {
                        return;
                    }
                    $event = app(SupportCaseService::class)->record($case, 'work_sla_overdue', ['work_id' => $work->id, 'department' => $work->department, 'sla_key' => $key], null, null, true);
                    $recipients = User::with('role')->where('status', 'active')->get()->filter(fn ($u) => app(PermissionService::class)->allows($u, 'support_cases.assign') && (app(CaseProcedureService::class)->admin($u) || app(SupportWorkAccess::class)->department($u) === $work->department))->pluck('id');
                    foreach ($recipients as $id) {
                        if ($id !== $case->assigned_to) {
                            DB::table('case_staff_notifications')->insertOrIgnore(['support_case_id' => $case->id, 'case_action_id' => $event->id, 'user_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                        }
                    }
                    $count++;
                });
            }
        });

        SupportCase::whereNotIn('status', ['closed', 'resolved', 'rejected'])->whereHas('actions', fn ($q) => $q->where('action', 'created')->whereNotNull('data->first_response_due_at'))->orderBy('id')->chunkById(100, function ($cases) use (&$count) {
            foreach ($cases as $source) {
                DB::transaction(function () use ($source, &$count) {
                    $case = SupportCase::lockForUpdate()->findOrFail($source->id);
                    $due = $case->actions()->where('action', 'created')->first()?->data['first_response_due_at'] ?? null;
                    if (! $due || now()->lte(Carbon::parse($due)) || $case->actions()->where('action', 'first_response_sla_overdue')->exists() || $case->actions()->whereIn('action', ['message_added', 'plan_published'])->whereNotNull('user_id')->where('internal', false)->exists()) {
                        return;
                    }
                    $event = app(SupportCaseService::class)->record($case, 'first_response_sla_overdue', ['due_at' => $due], null, null, true);
                    $coordinators = User::with('role')->where('status', 'active')->get()->filter(fn ($u) => app(PermissionService::class)->allows($u, 'support_cases.assign') && (app(CaseProcedureService::class)->admin($u) || app(SupportWorkAccess::class)->department($u) === 'customer_service'));
                    foreach ($coordinators as $coordinator) {
                        if ($coordinator->id !== $case->assigned_to) {
                            DB::table('case_staff_notifications')->insertOrIgnore(['support_case_id' => $case->id, 'case_action_id' => $event->id, 'user_id' => $coordinator->id, 'created_at' => now(), 'updated_at' => now()]);
                        }
                    }
                    $count++;
                });
            }
        });

        return $count;
    }
}
