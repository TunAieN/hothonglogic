<?php

namespace App\Http\Controllers;

use App\Models\SupportCase;
use App\Services\Auth\PermissionService;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\CaseInvestigationService;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportCatalog;
use App\Services\Support\SupportWorkAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AssignedSupportWorkController extends Controller
{
    public function index(Request $r, SupportWorkAccess $access)
    {
        app(PermissionService::class)->authorize($r->user(), 'support_cases.read');
        $rows = $access->query($r->user())->whereNotIn('status', ['completed', 'rejected'])->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderBy('id')->limit(100)->get()->map(function ($work) {
            $case = SupportCase::findOrFail($work->support_case_id);

            return $work->only(['id', 'title', 'kind', 'department', 'status', 'assigned_to', 'due_at', 'version']) + ['case' => $case->only(['id', 'code', 'title', 'status']), 'order_code' => $case->order?->order_code];
        });

        return response()->json(['data' => $rows])->header('Cache-Control', 'no-store');
    }

    public function show(Request $r, int $work, SupportWorkAccess $access)
    {
        $work = $access->find($r->user(), $work);
        $case = SupportCase::findOrFail($work->support_case_id);
        $context = app(CaseInvestigationService::class)->inspect($case, $r->user());
        $group = app(SupportCatalog::class)->key($case);
        $departmentUrl = match ($work->department) {
            'china_warehouse' => '/china-warehouse', 'vietnam_warehouse' => '/vietnam-warehouse',
            'operations' => '/shipping/queue', 'accounting' => '/payment-vouchers',
            default => $case->order_id ? '/orders/show/'.$case->order_id : '/customer-support',
        };

        return response()->json([
            'work' => $work->attributesToArray(), 'case' => $case->only(['id', 'code', 'title', 'status']),
            'instruction' => collect($context['procedure']['steps'])->first(fn ($s) => $s['kind'] === $work->kind && $s['department'] === $work->department)['instruction'] ?? 'Thực hiện đúng công việc, lưu kết quả và chứng cứ.',
            'request_context' => app(SupportCatalog::class)->context($case),
            'items' => $context['items'], 'trackings' => $context['trackings'],
            'finance' => $work->department === 'accounting' ? $context['finance'] : null,
            'source_url' => $case->order_id && app(PermissionService::class)->allows($r->user(), 'orders.read') ? '/orders/show/'.$case->order_id : $departmentUrl,
            'source_action_url' => match ($group) {
                'delivery_change', 'not_received', 'delivery_delay' => '/shipping/queue', 'payment_issue', 'fee_dispute' => '/payment-vouchers', default => $departmentUrl
            },
        ])->header('Cache-Control', 'no-store');
    }

    public function claim(Request $r, int $work, SupportWorkAccess $access)
    {
        $record = $access->find($r->user(), $work, true);
        $data = $r->validate(['version' => 'required|integer|min:1']);
        DB::transaction(function () use ($record, $data, $r) {
            $case = SupportCase::lockForUpdate()->findOrFail($record->support_case_id);
            $work = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            abort_unless($work->version === $data['version'], 409, 'Công việc đã được cập nhật hoặc nhận bởi người khác.');
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            abort_unless(! $work->assigned_to || $work->assigned_to === $r->user()->id, 403);
            $work->update(['assigned_to' => $r->user()->id, 'status' => 'verifying', 'version' => $work->version + 1]);
            $case->increment('version');
            app(SupportCaseService::class)->record($case, 'work_claimed', ['work_id' => $work->id, 'department' => $work->department], $r->user()->id, null, true);
        });

        return response()->json(['ok' => true]);
    }

    public function update(Request $r, int $work, SupportWorkAccess $access)
    {
        $record = $access->find($r->user(), $work, true);
        $data = $r->validate(['version' => 'required|integer|min:1', 'status' => 'required|in:verifying,waiting_shop,waiting_partner,accepted,rejected,completed', 'result' => 'nullable|string|max:10000', 'external_reference' => 'nullable|string|max:255', 'evidence_attachment_id' => 'nullable|integer|min:1']);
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
        $file = SupportCase::findOrFail($work->support_case_id)->attachments()->findOrFail($work->evidence_attachment_id);

        return response()->file(Storage::disk('local')->path($file->path), ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
