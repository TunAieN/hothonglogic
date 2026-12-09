<?php

namespace App\Http\Controllers;

use App\Models\SupportCase;
use App\Services\Auth\PermissionService;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\CaseInvestigationService;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportCatalog;
use App\Services\Support\SupportWorkAccess;
use App\Services\Support\SupportWorkHandoff;
use App\Services\Orders\PurchaseOwnershipService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AssignedSupportWorkController extends Controller
{
    public function context(Request $r, SupportWorkAccess $access)
    {
        $permissions = app(PermissionService::class);
        $permissions->authorize($r->user(), 'support_cases.read');
        return response()->json([
            'actor_user_id' => $r->user()->id, 'is_super_admin' => $permissions->isSuperAdmin($r->user()),
            'can_manage_all' => $access->canManageAll($r->user()), 'can_assign' => $permissions->allows($r->user(), 'support_cases.assign'),
            'department' => $access->department($r->user()),
            'qa_enabled' => app(\App\Services\Support\SupportQaContext::class)->available($r->user()),
            'contexts' => \App\Services\Support\SupportQaContext::CONTEXTS,
        ])->header('Cache-Control', 'no-store');
    }

    public function index(Request $r, SupportWorkAccess $access)
    {
        app(PermissionService::class)->authorize($r->user(), 'support_cases.read');
        $data = $r->validate([
            'scope' => 'sometimes|in:mine,queue,all', 'department' => 'nullable|in:customer_service,sales,china_warehouse,vietnam_warehouse,operations,accounting',
            'status' => 'nullable|in:pending,verifying,waiting_shop,waiting_partner,waiting_information,accepted,rejected,completed',
            'assigned_to' => 'nullable|integer|min:1', 'created_by' => 'nullable|integer|min:1',
            'case' => 'nullable|string|max:100', 'order' => 'nullable|string|max:100', 'search' => 'nullable|string|max:255',
            'overdue' => 'nullable|boolean', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $query = $access->query($r->user(), $data['scope'] ?? 'mine')->with(['supportCase.order', 'assignee']);
        foreach (['department', 'status', 'assigned_to', 'created_by'] as $key) if (! empty($data[$key])) $query->where($key, $data[$key]);
        if (! empty($data['case'])) {
            if (ctype_digit($data['case'])) $query->where('support_case_id', (int) $data['case']);
            else $query->whereHas('supportCase', fn ($q) => $q->where('code', 'like', '%'.$data['case'].'%'));
        }
        if (! empty($data['order'])) $query->whereHas('supportCase.order', fn ($q) => $q->where('order_code', 'like', '%'.$data['order'].'%'));
        if (! empty($data['search'])) {
            $workId = preg_match('/^(?:CV-)?([0-9]+)$/i', $data['search'], $match) ? (int) $match[1] : null;
            $query->where(fn ($q) => $q->where('title', 'like', '%'.$data['search'].'%')->when($workId, fn ($q) => $q->orWhere('id', $workId)));
        }
        if (! empty($data['overdue'])) $query->where('due_at', '<', now())->whereNotIn('status', ['completed', 'rejected']);
        $page = $query->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderByDesc('id')->paginate($data['per_page'] ?? 20);
        $users = User::whereIn('id', $page->getCollection()->pluck('created_by')->filter())->get()->keyBy('id');
        $rows = $page->getCollection()->map(function ($work) use ($users) {
            $case = $work->supportCase;
            return $work->only(['id', 'title', 'kind', 'department', 'status', 'assigned_to', 'created_by', 'due_at', 'version']) + [
                'case' => $case->only(['id', 'code', 'title', 'status', 'type', 'source_key']), 'order_code' => $case->order?->order_code,
                'assignee_name' => $work->assignee?->name, 'requester_name' => $users->get($work->created_by)?->name,
                'claimed_at' => $work->details['claimed_at'] ?? null, 'accept_due_at' => $work->details['accept_due_at'] ?? null,
            ];
        });
        $visible = $access->query($r->user());
        $stats = [
            'mine' => $access->query($r->user(), 'mine')->count(),
            'queue' => $access->query($r->user(), 'queue')->count(),
            'processing' => (clone $visible)->whereIn('status', ['pending', 'verifying'])->whereNotNull('assigned_to')->count(),
            'waiting' => (clone $visible)->whereIn('status', ['waiting_shop', 'waiting_partner', 'waiting_information'])->count(),
            'overdue' => (clone $visible)->where('due_at', '<', now())->whereNotIn('status', ['completed', 'rejected'])->count(),
        ];
        return response()->json(['stats' => $stats, 'data' => $rows, 'meta' => ['total' => $page->total(), 'last_page' => $page->lastPage(), 'current_page' => $page->currentPage()]])->header('Cache-Control', 'no-store');
    }

    public function transfer(Request $r, int $work, SupportWorkAccess $access)
    {
        $record = $access->find($r->user(), $work, true);
        app(PermissionService::class)->authorize($r->user(), 'support_cases.assign');
        $data = $r->validate(['version' => 'required|integer|min:1', 'assigned_to' => 'present|nullable|integer|min:1', 'transfer_reason' => 'required|string|min:5|max:2000', 'actor_user_id' => 'prohibited']);
        app(CaseHandlingService::class)->work(SupportCase::findOrFail($record->support_case_id), $data, $r->user(), $record->id);
        return response()->json(['ok' => true]);
    }

    public function show(Request $r, int $work, SupportWorkAccess $access)
    {
        $work = $access->find($r->user(), $work);
        $case = SupportCase::findOrFail($work->support_case_id);
        $context = app(CaseInvestigationService::class)->inspect($case, $r->user());
        $canReadEvidence = $work->department !== 'accounting' || app(PermissionService::class)->allows($r->user(), 'support_cases.refund.read');
        $group = app(SupportCatalog::class)->key($case);
        $departmentUrl = match ($work->department) {
            'china_warehouse' => '/china-warehouse', 'vietnam_warehouse' => '/vietnam-warehouse',
            'operations' => '/shipping/queue', 'accounting' => '/payment-vouchers',
            default => $case->order_id ? '/orders/show/'.$case->order_id : '/customer-support',
        };

        return response()->json([
            'work' => [...$access->present($work, $r->user()), 'assignee_name' => $work->assignee?->name, 'order_code' => $case->order?->order_code, 'needs_claim' => empty($work->details['claimed_at']) && ! in_array($work->status, ['completed', 'rejected'], true)], 'case' => $case->only(['id', 'code', 'title', 'status', 'type', 'source_key']),
            'is_super_admin' => app(PermissionService::class)->isSuperAdmin($r->user()),
            'can_claim' => $access->canReceive($r->user(), $work->department) && (! $work->assigned_to || $work->assigned_to === $r->user()->id) && empty($work->details['claimed_at']) && ! in_array($work->status, ['completed', 'rejected'], true) && ! in_array($case->status, ['resolved', 'closed', 'rejected'], true),
            'can_update' => $work->assigned_to === $r->user()->id && ! empty($work->details['claimed_at']) && $access->canReceive($r->user(), $work->department) && ! in_array($work->status, ['completed', 'rejected'], true) && ! in_array($case->status, ['resolved', 'closed', 'rejected'], true),
            'can_transfer' => app(PermissionService::class)->allows($r->user(), 'support_cases.assign') && app(PermissionService::class)->allows($r->user(), 'support_cases.'.$case->type.'.read') && ! in_array($work->status, ['completed', 'rejected'], true) && ! in_array($case->status, ['resolved', 'closed', 'rejected'], true),
            'evidence_files' => $canReadEvidence ? app(\App\Services\Support\CaseEvidenceService::class)->present($case, app(\App\Services\Support\CaseEvidenceService::class)->workFiles($work)) : [],
            'execution' => app(\App\Services\Support\SupportApproval::class)->execution($work,$r->user()),
            'requester' => User::find($work->created_by)?->only(['id', 'name', 'department']),
            'parent' => ! empty($work->details['parent_work_id']) ? $case->workItems()->find($work->details['parent_work_id'])?->only(['id', 'title', 'department', 'status']) : null,
            'children' => $case->workItems()->where('details->parent_work_id', $work->id)->get()->map(fn ($child) => $access->present($child, $r->user())),
            'can_coordinate' => $access->canReceive($r->user(), $work->department) && $work->assigned_to === $r->user()->id && ! empty($work->details['claimed_at']) && ! in_array($work->status, ['completed', 'rejected'], true) && ! in_array($case->status, ['resolved', 'closed', 'rejected'], true),
            'cooperation_context' => [
                ...$case->only(['id', 'code', 'title', 'status']), 'module' => 'customer', 'order' => $case->order?->only(['id', 'order_code']), 'assignee' => $case->assignee?->only(['id', 'name']),
                'purchase_assignment' => $case->order ? app(PurchaseOwnershipService::class)->describe($case->order) : null,
                'assignees' => User::with('role')->where('status', 'active')->get()->filter(fn ($u) => $access->canReceive($u, $u->department))->map(fn ($u) => [...$u->only(['id', 'name']), 'department' => $access->department($u), 'is_super_admin' => app(PermissionService::class)->isSuperAdmin($u)])->values(),
                'attachments' => $canReadEvidence ? $case->attachments()->where(fn ($q) => $q->where('user_id', $r->user()->id)->orWhere('id', $work->evidence_attachment_id))->get(['id', 'name', 'mime', 'size', 'internal']) : [],
            ],
            'instruction' => collect($context['procedure']['steps'])->first(fn ($s) => $s['kind'] === $work->kind && $s['department'] === $work->department)['instruction'] ?? 'Thực hiện đúng công việc, lưu kết quả và chứng cứ.',
            'request_context' => app(SupportCatalog::class)->context($case),
            'items' => $context['items'], 'trackings' => $context['trackings'],
            'finance' => $work->department === 'accounting' && app(PermissionService::class)->allows($r->user(), 'support_cases.refund.read') ? $context['finance'] : null,
            'source_url' => $case->order_id && app(PermissionService::class)->allows($r->user(), 'orders.read') ? '/orders/show/'.$case->order_id : $departmentUrl,
            'source_action_url' => match ($group) {
                'delivery_change', 'not_received', 'delivery_delay' => '/shipping/queue', 'payment_issue', 'fee_dispute' => '/payment-vouchers', default => $departmentUrl
            },
        ])->header('Cache-Control', 'no-store');
    }

    public function cooperate(Request $r, int $work, SupportWorkAccess $access)
    {
        $parent = $access->find($r->user(), $work, true);
        $data = $r->validate([
            'idempotency_key' => 'required|uuid', 'kind' => 'required|in:customer_verification,shop_verification,warehouse_verification,partner_claim,damage,missing_items,missing_package,financial_verification',
            'department' => 'required|in:customer_service,china_warehouse,vietnam_warehouse,sales,accounting,operations', 'title' => 'required|string|min:5|max:255',
            'assignment_mode' => 'required|in:owner,queue,person', 'assigned_to' => 'nullable|integer|min:1', 'due_at' => 'nullable|date', 'priority' => 'sometimes|in:low,normal,high,urgent',
            'details' => 'nullable|array:reason', 'details.reason' => 'nullable|string|max:4000', 'evidence_attachment_id' => 'nullable|integer|min:1', 'created_by' => 'prohibited', 'parent_work_id' => 'prohibited',
        ]);
        $case = SupportCase::findOrFail($parent->support_case_id);
        if (! empty($data['evidence_attachment_id'])) {
            abort_unless($data['evidence_attachment_id'] === $parent->evidence_attachment_id || $case->attachments()->whereKey($data['evidence_attachment_id'])->where('user_id', $r->user()->id)->exists(), 403, 'Chỉ dùng chứng cứ công việc hiện tại hoặc tệp bạn đã tải.');
        }
        if (isset($data['priority'])) {
            $data['details'] = [...($data['details'] ?? []), 'priority' => $data['priority']];
            unset($data['priority']);
        }
        $child = app(CaseHandlingService::class)->work($case, $data, $r->user(), parentId: $parent->id);

        return response()->json(['ok' => true, 'work_id' => $child->id]);
    }

    public function claim(Request $r, int $work, SupportWorkAccess $access)
    {
        $record = $access->find($r->user(), $work, true);
        $data = $r->validate(['version' => 'required|integer|min:1', 'actor_user_id' => 'prohibited', 'assigned_to' => 'prohibited']);
        DB::transaction(function () use ($record, $data, $r) {
            $case = SupportCase::lockForUpdate()->findOrFail($record->support_case_id);
            $work = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            abort_unless($r->user()->status === 'active' && app(SupportWorkAccess::class)->canReceive($r->user(), $work->department), 403);
            abort_if(in_array($work->status, ['completed', 'rejected'], true), 422, 'Công việc đã kết thúc.');
            abort_unless($work->version === $data['version'], 409, 'Công việc đã được cập nhật hoặc nhận bởi người khác.');
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            abort_if(! empty($work->details['claimed_at']), 422, 'Công việc đã được nhận.');
            abort_unless(! $work->assigned_to || $work->assigned_to === $r->user()->id, 403);
            $work->update(['assigned_to' => $r->user()->id, 'status' => 'verifying', 'details' => [...($work->details ?? []), 'claimed_at' => now()->toISOString()], 'version' => $work->version + 1]);
            $case->increment('version');
            app(SupportCaseService::class)->record($case, 'work_claimed', ['work_id' => $work->id, 'department' => $work->department, 'before' => ['assigned_to' => $record->assigned_to, 'status' => $record->status, 'version' => $record->version], 'after' => $work->only(['assigned_to', 'status', 'version'])], $r->user()->id, null, true);
        });

        return response()->json(['ok' => true]);
    }

    public function update(Request $r, int $work, SupportWorkAccess $access)
    {
        $record = $access->find($r->user(), $work, true);
        $data = $r->validate(['report' => 'sometimes|array:performed_work,conclusion,recommendation,missing_conditions', 'report.*' => 'nullable|string|max:10000', 'version' => 'required|integer|min:1', 'status' => 'required|in:verifying,waiting_shop,waiting_partner,waiting_information,accepted,rejected,completed', 'result' => 'nullable|string|max:10000', 'external_reference' => 'nullable|string|max:255', 'evidence_attachment_id' => 'nullable|integer|min:1']);
        if (isset($data['report'])) {
            $data['details'] = $data['report'];
            unset($data['report']);
        }
        $case = SupportCase::findOrFail($record->support_case_id);
        if (! empty($data['evidence_attachment_id']) && $data['evidence_attachment_id'] !== $record->evidence_attachment_id) {
            $owned = $case->attachments()->whereKey($data['evidence_attachment_id'])->where('user_id', $r->user()->id)->exists();
            $uploaded = $case->actions()->where('action', 'work_evidence_selected')->where('user_id', $r->user()->id)->where('data->work_id', $record->id)->where('data->attachment_id', $data['evidence_attachment_id'])->exists();
            abort_unless($owned || $uploaded, 403, 'Chỉ dùng tệp của công việc hoặc tệp bạn đã tải; không truy cập tài liệu bộ phận khác.');
        }
        app(CaseHandlingService::class)->work($case, $data, $r->user(), $record->id, true);

        return response()->json(['ok' => true]);
    }

    public function evidence(Request $r, int $work, SupportWorkAccess $access)
    {
        $work = $access->find($r->user(), $work);
        if ($work->department === 'accounting') app(PermissionService::class)->authorize($r->user(), 'support_cases.refund.read');
        $requested = $r->validate(['attachment' => 'nullable|integer|min:1']);
        $file = app(\App\Services\Support\CaseEvidenceService::class)->workFiles($work)->firstWhere('id', (int) ($requested['attachment'] ?? $work->evidence_attachment_id));
        abort_unless($file, 404);
        abort_unless(Storage::disk('local')->exists($file->path), 404, 'Không tìm thấy tệp chứng cứ trong kho lưu trữ.');

        return response()->file(Storage::disk('local')->path($file->path), ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
