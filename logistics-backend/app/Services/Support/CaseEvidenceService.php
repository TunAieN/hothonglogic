<?php

namespace App\Services\Support;

use App\Models\CaseAttachment;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\VnPackageEvidence;
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CaseEvidenceService
{
    public function present(SupportCase $case, $files, bool $customer = false): array
    {
        $bindings = $case->actions()->where('action', 'work_evidence_selected')->get();
        $uses = $case->actions()->whereIn('action', ['resolution_propose', 'resolution_approve'])->get();
        $linked = $case->actions()->where('action', 'case_evidence_linked')->get();
        return collect($files)->map(function ($file) use ($case, $customer, $bindings, $uses, $linked) {
            $origin = $file;
            if ($event = $linked->first(fn ($a) => ($a->data['attachment_id'] ?? null) === $file->id)) {
                $origin = CaseAttachment::where('support_case_id', $event->data['source_case_id'])->find($event->data['source_attachment_id']) ?? $file;
            }
            $data = $file->only(['id', 'name', 'mime', 'size', 'internal', 'created_at']);
            $data['uploaded_by'] = $origin->customer_account_id ? 'Khách hàng' : ($customer ? 'Nhân viên hỗ trợ' : (User::find($origin->user_id)?->name ?? ($origin->user_id ? 'Nhân viên #'.$origin->user_id : 'Chưa ghi nhận')));
            $data['created_at'] = $origin->created_at;
            if (! $customer) {
                $data['work_ids'] = $bindings->filter(fn ($a) => ($a->data['attachment_id'] ?? null) === $file->id)->pluck('data.work_id')->merge($case->workItems()->where('evidence_attachment_id', $file->id)->pluck('id'))->unique()->values()->all();
                $data['used_by'] = $uses->filter(fn ($a) => ($a->data['action_evidence_attachment_id'] ?? null) === $file->id)->map(fn ($a) => 'Phương án #'.($a->data['resolution_id'] ?? '—').' · '.$a->created_at->toDateTimeString())->values()->all();
                $data['origin_attachment_id'] = $origin->id;
            }
            return $data;
        })->values()->all();
    }

    public function workFiles(\App\Models\CaseWorkItem $work)
    {
        $case = $work->supportCase;
        $ids = $case->actions()->where('action', 'work_evidence_selected')->where('data->work_id', $work->id)->pluck('data')->map(fn ($d) => $d['attachment_id'] ?? null)->push($work->evidence_attachment_id)->filter()->unique();
        return $case->attachments()->whereIn('id', $ids)->get();
    }

    public function financialIds(SupportCase $case): array
    {
        $ids = $case->refunds()->get(['basis_attachment_id', 'receipt_attachment_id'])->flatMap(fn ($r) => [$r->basis_attachment_id, $r->receipt_attachment_id]);
        $ids = $ids->concat($case->workItems()->where('department', 'accounting')->pluck('evidence_attachment_id'));
        if(\App\Services\Finance\FinancialSchema::installed())$ids=$ids->concat(\App\Models\FinancialAdjustment::where('support_case_id',$case->id)->pluck('evidence_attachment_id'));
        foreach ($case->actions()->where('action', 'evidence_added')->where('data->category', 'payment')->get() as $action) {
            $ids = $ids->concat($action->data['attachment_ids'] ?? []);
        }

        foreach ($case->actions()->where('action', 'case_evidence_linked')->where('data->category', 'payment')->get() as $action) $ids = $ids->push($action->data['attachment_id']);
        return $ids->filter()->unique()->values()->all();
    }

    public function linkCase(SupportCase $case, int $relatedId, int $attachmentId, User $actor): CaseAttachment
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor, $case);
        $related = SupportCase::findOrFail($relatedId);
        app(SupportCaseService::class)->authorize($actor, $related, 'read');
        $financial = in_array($attachmentId, $this->financialIds($related));
        if ($financial) {
            app(PermissionService::class)->authorize($actor, 'support_cases.refund.read');
        }
        abort_unless(in_array($relatedId, app(CaseModuleService::class)->linkedIds($case)), 404);

        return DB::transaction(function () use ($case, $related, $attachmentId, $actor, $financial) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
            $source = $related->attachments()->findOrFail($attachmentId);
            if ($event = $case->actions()->where('action', 'case_evidence_linked')->where('data->source_case_id', $related->id)->where('data->source_attachment_id', $source->id)->first()) {
                return $case->attachments()->findOrFail($event->data['attachment_id']);
            }
            abort_unless(Storage::disk('local')->exists($source->path), 422, 'Chưa đọc được tệp nguồn để dùng làm căn cứ.');
            abort_if($case->attachments()->count() >= 30, 422, 'Mỗi hồ sơ tối đa 30 tệp.');
            // The immutable private object is reused. No second upload and no
            // reduction in visibility; each case keeps its own access/audit record.
            $attachment = $case->attachments()->create($source->only(['path', 'name', 'mime', 'size']) + ['internal' => true, 'user_id' => $actor->id]);
            $case->increment('version');
            app(SupportCaseService::class)->record($case, 'case_evidence_linked', ['source_case_id' => $related->id, 'source_attachment_id' => $source->id, 'attachment_id' => $attachment->id, 'category' => $financial ? 'payment' : 'document'], $actor->id, null, true);

            return $attachment;
        });
    }

    public function linkWarehouse(SupportCase $case, int $sourceId, User $actor): CaseAttachment
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor, $case);
        $stored = null;
        try {
            return DB::transaction(function () use ($case, $sourceId, $actor, &$stored) {
                $case = SupportCase::lockForUpdate()->findOrFail($case->id);
                abort_if(in_array($case->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
                if ($event = $case->actions()->where('action', 'warehouse_evidence_linked')->where('data->source_id', $sourceId)->first()) {
                    return $case->attachments()->findOrFail($event->data['attachment_id']);
                }
                $source = VnPackageEvidence::with('package.cnPackage')->findOrFail($sourceId);
                $package = $source->package;
                $sameOrder = $case->order_id && $package?->cnPackage?->order_id === $case->order_id
                    && $case->order?->customer_id === $case->customer_id;
                abort_unless($package && ($package->id === $case->vn_package_id || $sameOrder), 404);
                abort_if($case->attachments()->count() >= 30, 422, 'Mỗi hồ sơ tối đa 30 tệp.');
                abort_unless(in_array($source->disk, ['local', 'public'], true), 422, 'Chứng cứ dùng kho lưu trữ chưa được hỗ trợ liên kết.');
                $content = Storage::disk($source->disk)->get($source->file_path);
                abort_unless(is_string($content) && strlen($content) > 0 && strlen($content) <= 5 * 1024 * 1024, 422, 'Không đọc được chứng cứ hoặc tệp vượt 5 MB.');
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
                abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true), 422, 'Chứng cứ cần là ảnh hoặc PDF hợp lệ.');
                abort_if(str_starts_with($mime, 'image/') && @getimagesizefromstring($content) === false, 422, 'Ảnh chứng cứ không hợp lệ.');
                $stored = 'support-cases/'.$case->id.'/'.Str::uuid();
                abort_unless(Storage::disk('local')->put($stored, $content), 500, 'Không thể lưu liên kết chứng cứ.');
                $attachment = $case->attachments()->create(['path' => $stored, 'name' => mb_substr(basename($source->original_name), 0, 200), 'mime' => $mime, 'size' => strlen($content), 'internal' => true, 'user_id' => $actor->id]);
                $case->increment('version');
                app(SupportCaseService::class)->record($case, 'warehouse_evidence_linked', ['source_id' => $source->id, 'package_id' => $package->id, 'attachment_id' => $attachment->id, 'category' => $source->evidence_type, 'sha256' => hash('sha256', $content)], $actor->id, null, true);

                return $attachment;
            }, 1);
        } catch (\Throwable $error) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            throw $error;
        }
    }
}
