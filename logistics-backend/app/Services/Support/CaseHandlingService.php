<?php

namespace App\Services\Support;

use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CaseHandlingService
{
    public function __construct(private SupportCaseService $cases) {}

    public function work(SupportCase $case, array $data, User $user, ?int $id = null, bool $assignedContext = false): CaseWorkItem
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        if ($assignedContext && $id) {
            $owned = app(SupportWorkAccess::class)->find($user, $id, true);
            abort_unless($owned->support_case_id === $case->id && $owned->assigned_to === $user->id, 403, 'Cần nhận việc trước khi cập nhật kết quả.');
            abort_if(collect($data)->keys()->diff(['version', 'status', 'result', 'evidence_attachment_id', 'external_reference'])->isNotEmpty(), 403, 'Chỉ cập nhật công việc được giao.');
        } else {
            $this->cases->authorize($user, $case);
        }

        return DB::transaction(function () use ($case, $data, $user, $id) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            if (! empty($data['evidence_attachment_id'])) {
                $case->attachments()->findOrFail($data['evidence_attachment_id']);
            }
            if (! empty($data['details']['order_item_id'])) {
                abort_unless($case->order && $case->order->items()->whereKey($data['details']['order_item_id'])->exists(), 422, 'Sản phẩm không thuộc đơn liên quan.');
            }
            if (array_key_exists('assigned_to', $data)) {
                $this->cases->authorize($user, $case, 'assign');
            }
            if (! empty($data['assigned_to'])) {
                $assignee = User::where('status', 'active')->findOrFail($data['assigned_to']);
                $department = $data['department'] ?? ($id ? CaseWorkItem::where('support_case_id', $case->id)->findOrFail($id)->department : null);
                abort_unless(app(SupportWorkAccess::class)->canReceive($assignee, $department), 422, 'Nhân viên phải có quyền nghiệp vụ và thuộc bộ phận nhận công việc.');
            }
            if ($id) {
                $work = CaseWorkItem::where('support_case_id', $case->id)->lockForUpdate()->findOrFail($id);
                abort_unless($work->version === $data['version'], 409, 'Công việc đã thay đổi.');
                $procedure = app(CaseProcedureService::class);
                $changedResult = collect($data)->except(['version', 'assigned_to', 'due_at', 'idempotency_key'])->contains(fn ($value, $key) => $work->{$key} != $value);
                if ($changedResult) {
                    abort_unless($procedure->canAct($user, $work->department) && (! $work->assigned_to || $work->assigned_to === $user->id || $procedure->admin($user)), 403, 'Chỉ nhân viên được giao hoặc đúng bộ phận mới được ghi kết quả; CSKH theo dõi và phân công.');
                    $key = $work->details['procedure_step'] ?? null;
                    if (! $key) {
                        $context = app(CaseInvestigationService::class)->inspect($case->fresh(), $user);
                        $match = collect($context['procedure']['steps'])->first(fn ($s) => $s['kind'] === $work->kind && $s['department'] === $work->department);
                        $key = $match['key'] ?? null;
                    }
                    if ($key) {
                        $procedure->assertStep($case, $user, $key);
                    }
                }
                abort_if(isset($data['kind']) && $data['kind'] !== $work->kind, 422, 'Không đổi loại công việc đã giao; tạo công việc bổ sung có truy vết.');
                if (isset($data['department']) && $data['department'] !== $work->department) {
                    $this->cases->authorize($user, $case, 'assign');
                    $assigned = array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $work->assigned_to;
                    abort_if($assigned && ! app(SupportWorkAccess::class)->canReceive(User::findOrFail($assigned), $data['department']), 422, 'Chuyển bộ phận cần phân công lại người thuộc bộ phận nhận.');
                }
                unset($data['version'], $data['idempotency_key'], $data['required']);
                if (isset($data['details'])) {
                    $data['details'] = [...($work->details ?? []), ...$data['details']];
                }
                $work->fill($data);
                if (in_array($work->status, ['completed', 'rejected'], true)) {
                    abort_unless(trim($work->result ?? '') !== '' && $work->evidence_attachment_id, 422, 'Cần kết quả và bằng chứng để hoàn tất công việc.');
                }
                if (in_array($work->kind, ['return', 'exchange', 'reshipment'], true) && in_array($work->status, ['returned', 'received', 'completed'], true)) {
                    app(SupportPublicPlan::class)->assertAccepted($case);
                    $plan = ['return' => 'return', 'exchange' => 'exchange', 'reshipment' => 'reship'][$work->kind];
                    abort_unless(CaseResolution::where('support_case_id', $case->id)->where('plan', $plan)->whereNotNull('approved_by')->exists() && $work->evidence_attachment_id && trim($work->result ?? '') !== '' && trim($work->external_reference ?? $work->details['tracking_number'] ?? '') !== '', 422, 'Thực hiện hàng hóa cần đúng phương án đã duyệt, mã bàn giao/vận chuyển, kết quả và chứng cứ.');
                }
                if ($work->kind === 'source_update' && $work->status === 'completed') {
                    abort_unless(CaseResolution::where('support_case_id', $case->id)->where('plan', 'source_update')->whereNotNull('approved_by')->exists(), 422, 'Thay đổi nguồn cần đúng phương án được duyệt.');
                    app(SupportPublicPlan::class)->assertAccepted($case);
                    abort_unless($work->external_reference && ! empty($work->details['source_fingerprint']), 422, 'Cần mã thực hiện và mốc nguồn để đối chiếu.');
                    app(SupportRequestContext::class)->assertApplied($case, $work->details['source_fingerprint']);
                }
                $work->version++;
                $work->save();
            } else {
                if (! app(PermissionService::class)->allows($user, 'support_cases.assign')) {
                    abort_unless(app(CaseProcedureService::class)->canAct($user, $data['department']), 403, 'Cần quyền phân công để giao việc sang bộ phận khác.');
                }
                if ($work = CaseWorkItem::where('idempotency_key', $data['idempotency_key'])->first()) {
                    abort_unless($work->support_case_id === $case->id && $work->created_by === $user->id, 409);
                    foreach ($data as $key => $value) {
                        $storedValue = $key === 'details' && $work->kind === 'source_update' ? collect($work->details)->except('source_fingerprint')->all() : $work->{$key};
                        $same = $key === 'due_at' && $value ? $work->due_at?->equalTo(Carbon::parse($value)) : $storedValue == $value;
                        abort_unless($same, 409, 'Mã công việc đã được dùng cho nội dung khác.');
                    }

                    return $work;
                }
                unset($data['status'], $data['version']);
                if ($key = $data['details']['procedure_step'] ?? null) {
                    $step = app(CaseProcedureService::class)->assertStep($case, $user, $key);
                    abort_unless($step['kind'] === $data['kind'] && $step['department'] === $data['department'], 422, 'Công việc không đúng bộ phận hoặc bước nghiệp vụ.');
                    abort_if(CaseWorkItem::where('support_case_id', $case->id)->where('details->procedure_step', $key)->whereNotIn('status', ['completed', 'rejected'])->exists(), 409, 'Bước này đã có công việc đang xử lý.');
                }
                if ($data['kind'] === 'source_update') {
                    abort_unless(CaseResolution::where('support_case_id', $case->id)->where('plan', 'source_update')->whereNotNull('approved_by')->exists(), 422, 'Cần phê duyệt thay đổi nguồn.');
                    app(SupportPublicPlan::class)->assertAccepted($case);
                    $data['details'] = [...($data['details'] ?? []), 'source_fingerprint' => app(SupportRequestContext::class)->fingerprint($case)];
                }
                $work = CaseWorkItem::create([...$data, 'support_case_id' => $case->id, 'created_by' => $user->id]);
            }
            $case->increment('version');
            $this->cases->record($case, 'work_updated', ['work_id' => $work->id, 'department' => $work->department, 'kind' => $work->kind, 'status' => $work->status, 'result' => $work->result, 'completed_by' => in_array($work->status, ['completed', 'rejected'], true) ? $user->id : null, 'completed_at' => in_array($work->status, ['completed', 'rejected'], true) ? now()->toISOString() : null], $user->id, null, true);

            return $work;
        }, 3);
    }

    public function resolution(SupportCase $case, array $data, User $user): CaseResolution
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->cases->authorize($user, $case, ($data['action'] ?? null) === 'approve' ? 'approve' : 'update');

        return DB::transaction(function () use ($case, $data, $user) {
            $action = $data['action'];
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            $resolution = CaseResolution::where('support_case_id', $case->id)->lockForUpdate()->first();
            abort_unless(($resolution?->version ?? 0) === $data['version'], 409, 'Phương án đã thay đổi.');
            if ($data['action'] === 'approve') {
                abort_unless($resolution && ! $resolution->approved_by, 422, 'Cần phương án chưa được duyệt.');
                abort_if($resolution->proposed_by === $user->id, 403, 'Không được tự duyệt phương án.');
                if ($resolution->plan !== 'investigate') {
                    $context = app(CaseInvestigationService::class)->inspect($case->fresh(), $user);
                    abort_unless(app(CaseProcedureService::class)->verificationComplete($case, $context['guidance']['stage']), 422, 'Cần kết quả xác minh của đúng bộ phận trước khi phê duyệt.');
                }
                if (! empty($data['evidence_attachment_id'])) {
                    $case->attachments()->findOrFail($data['evidence_attachment_id']);
                }
                abort_if($resolution->compensation_limit_vnd > 0 && ($resolution->responsible_party === 'unknown' || ! in_array($resolution->plan, ['refund', 'compensate'], true)), 422, 'Bồi thường cần xác định trách nhiệm và phương án tài chính.');
                $resolution->fill(['approved_by' => $user->id, 'approved_at' => now(), 'version' => $resolution->version + 1])->save();
            } else {
                abort_if($case->refunds()->where('status', '!=', 'rejected')->exists(), 422, 'Không đổi căn cứ khi đã có khoản hoàn đang xử lý.');
                app(CaseProcedureService::class)->assertResolution($case, $user, $data['plan']);
                if ($data['plan'] === 'explain') {
                    abort_unless($case->type === 'support' && ! CaseModuleService::incident($case) && (int) $data['compensation_limit_vnd'] === 0, 422, 'Giải thích không dùng cho hủy, sự cố hoặc ngân sách bồi thường.');
                }
                if ($data['plan'] === 'source_update') {
                    abort_unless(in_array(app(SupportCatalog::class)->key($case), ['order_change', 'delivery_change', 'payment_issue', 'fee_dispute'], true), 422, 'Hồ sơ không có nghiệp vụ thay đổi nguồn này.');
                }
                $case->attachments()->findOrFail($data['evidence_attachment_id']);
                unset($data['action']);
                $resolution = CaseResolution::updateOrCreate(['support_case_id' => $case->id], [...$data, 'version' => ($resolution?->version ?? 0) + 1, 'proposed_by' => $user->id, 'approved_by' => null, 'approved_at' => null]);
            }
            $case->increment('version');
            $this->cases->record($case, 'resolution_'.$action, ['resolution_id' => $resolution->id, 'plan' => $resolution->plan, 'compensation_limit_vnd' => $resolution->compensation_limit_vnd, 'action_evidence_attachment_id' => $data['evidence_attachment_id'] ?? $resolution->evidence_attachment_id], $user->id, null, true);

            return $resolution;
        }, 3);
    }

    public function assertCompletable(SupportCase $case, string $next, ?User $user = null): void
    {
        if (! Schema::hasTable('case_work_items')) {
            return;
        }
        if ($user) {
            $procedure = app(CaseProcedureService::class);
            abort_unless($procedure->canAct($user, CaseModuleService::incident($case) ? $case->department : 'customer_service'), 403, 'Người quản lý đúng bộ phận kết luận hồ sơ; không kết luận thay bộ phận khác.');
            $context = app(CaseInvestigationService::class)->inspect($case->fresh(), $user);
            $declineWithoutExecution = $next === 'rejected' && ! CaseResolution::where('support_case_id', $case->id)->exists();
            abort_unless($declineWithoutExecution || $procedure->verificationComplete($case, $context['guidance']['stage']), 422, 'Chưa đủ kết quả xác minh của các bộ phận để kết luận hồ sơ.');
            $resolution = CaseResolution::where('support_case_id', $case->id)->first();
            if (! $declineWithoutExecution && ! CaseModuleService::incident($case) && in_array($case->category, ['cancel', 'order_change', 'delivery_change', 'payment_issue', 'fee_dispute', 'not_received', 'item_claim', 'return_exchange'], true)) {
                abort_unless($resolution, 422, 'Cần tổng hợp phương án có căn cứ hoặc kết luận giải thích trước khi kết thúc yêu cầu này.');
            }
            if ($resolution && in_array($resolution->plan, ['return', 'reship', 'exchange'], true)) {
                $kind = ['return' => 'return', 'reship' => 'reshipment', 'exchange' => 'exchange'][$resolution->plan];
                abort_unless(CaseWorkItem::where('support_case_id', $case->id)->where('kind', $kind)->where('status', 'completed')->whereNotNull('evidence_attachment_id')->whereNotNull('external_reference')->exists(), 422, 'Cần kết quả thực hiện hàng hóa và chứng cứ bàn giao trước khi kết luận.');
            }
        }
        abort_if(CaseWorkItem::where('support_case_id', $case->id)->where('required', true)->whereNotIn('status', ['completed', 'rejected'])->exists(), 422, 'Còn công việc bắt buộc chưa hoàn tất.');
        app(SupportPublicPlan::class)->assertAccepted($case);
        if (! CaseModuleService::incident($case)) {
            abort_if(SupportCase::whereIn('id', app(CaseModuleService::class)->linkedIds($case))->whereNotIn('status', ['resolved', 'closed', 'rejected'])->exists(), 422, 'Sự cố liên quan còn nghĩa vụ điều tra; CSKH chưa thể chốt hỗ trợ.');
        }
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        abort_if($resolution && ! $resolution->approved_by && $resolution->plan !== 'explain', 422, 'Phương án chưa được phê duyệt.');
        if ($resolution?->plan === 'source_update') {
            $execution = CaseWorkItem::where('support_case_id', $case->id)->where('kind', 'source_update')->where('status', 'completed')->whereNotNull('evidence_attachment_id')->whereNotNull('external_reference')->latest('id')->first();
            abort_unless($execution, 422, 'Chưa có kết quả thực hiện tại nguồn.');
            app(SupportRequestContext::class)->assertApplied($case->fresh(), $execution->details['source_fingerprint'] ?? '');
        }
        abort_if($case->refunds()->whereNotNull('reversal_requested_by')->whereNull('reversal_ledger_id')->exists(), 422, 'Còn điều chỉnh tài chính chưa hoàn tất.');
        abort_if($resolution && $resolution->plan === 'investigate', 422, 'Phương án còn tra soát, chưa thể kết thúc.');
        // Reconciled loss/return/compensation can end an incident without pretending
        // a missing parcel was received. Physical corrections remain in warehouse services.
        $disposition = $resolution && $resolution->approved_by && in_array($resolution->plan, ['compensate', 'refund', 'return', 'reject_claim', 'continue_delivery'], true);
        if ($case->cn_package_id && $case->type === 'cn_warehouse') {
            abort_if($case->cnPackage?->status === 'unmatched' && ! $disposition, 422, 'Kiện chưa được đối chiếu tại kho và chưa có phương án xử lý được duyệt.');
        }
        if ($case->vn_batch_receipt_id) {
            abort_if(! $case->vnBatchReceipt?->packages()->where('cn_package_id', $case->cn_package_id)->exists() && ! $disposition, 422, 'Kiện thiếu chưa về bổ sung hoặc chưa có phương án xử lý được duyệt.');
        }
        if ($case->vn_package_id) {
            abort_if($case->vnPackage?->error_resolution_status !== 'resolved' && ! $disposition, 422, 'Lỗi kiểm hàng chưa được xử lý tại kho.');
        }
        if ($resolution?->compensation_limit_vnd > 0) {
            abort_unless((int) $case->refunds()->where('resolution_id', $resolution->id)->where('status', 'reconciled')->whereNull('reversal_ledger_id')->sum('amount_vnd') === $resolution->compensation_limit_vnd, 422, 'Ngân sách bồi thường chưa được quyết toán đầy đủ.');
        }
    }
}
