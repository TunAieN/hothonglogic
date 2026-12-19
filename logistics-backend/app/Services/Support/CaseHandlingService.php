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

    public function work(SupportCase $case, array $data, User $user, ?int $id = null, bool $assignedContext = false, ?int $parentId = null): CaseWorkItem
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        if ($assignedContext && $id) {
            $owned = app(SupportWorkAccess::class)->find($user, $id, true);
            abort_unless(empty($owned->details['accept_due_at']) || ! empty($owned->details['claimed_at']), 422, 'Cần nhận công việc trước khi cập nhật kết quả.');
            abort_if(isset($data['details']) && array_diff(array_keys($data['details']), ['performed_work', 'conclusion', 'recommendation', 'missing_conditions']), 403, 'Chỉ bổ sung báo cáo chuyên môn của công việc.');
            abort_unless($owned->support_case_id === $case->id && $owned->assigned_to === $user->id, 403, 'Cần nhận việc trước khi cập nhật kết quả.');
            abort_if(collect($data)->keys()->diff(['version', 'status', 'result', 'evidence_attachment_id', 'external_reference', 'details'])->isNotEmpty(), 403, 'Chỉ cập nhật công việc được giao.');
        } elseif ($parentId) {
            $parent = app(SupportWorkAccess::class)->find($user, $parentId, true);
            abort_unless($parent->support_case_id === $case->id && $parent->assigned_to === $user->id && ! empty($parent->details['claimed_at']), 403, 'Cần nhận công việc trước khi yêu cầu phối hợp.');
        } else {
            $this->cases->authorize($user, $case);
        }

        return DB::transaction(function () use ($case, $data, $user, $id, $assignedContext, $parentId) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            abort_if(array_key_exists('parent_work_id', $data['details'] ?? []), 422, 'Liên kết công việc cha do hệ thống xác định và không được thay đổi.');
            if ($parentId) {
                $parent = CaseWorkItem::where('support_case_id', $case->id)->lockForUpdate()->findOrFail($parentId);
                abort_unless($parent->assigned_to === $user->id && app(SupportWorkAccess::class)->canReceive($user, $parent->department) && ! empty($parent->details['claimed_at']), 403, 'Công việc đã chuyển người phụ trách.');
                abort_if(in_array($parent->status, ['completed', 'rejected'], true), 422, 'Không tạo nhánh phối hợp từ công việc đã kết thúc.');
                abort_unless(in_array($data['kind'], ['customer_verification', 'shop_verification', 'warehouse_verification', 'partner_claim', 'damage', 'missing_items', 'missing_package', 'financial_verification'], true), 422, 'Phối hợp chỉ tạo công việc xác minh; thực hiện nguồn cần phê duyệt riêng.');
                $data['required'] = true;
            }
            if (! $id && ! CaseModuleService::incident($case)) {
                $allowed = ['customer_verification' => ['customer_service'], 'shop_verification' => ['sales'], 'warehouse_verification' => ['china_warehouse', 'vietnam_warehouse'], 'financial_verification' => ['accounting'], 'partner_claim' => ['operations'], 'damage' => ['china_warehouse', 'vietnam_warehouse'], 'missing_items' => ['china_warehouse', 'vietnam_warehouse'], 'missing_package' => ['china_warehouse', 'vietnam_warehouse']];
                if (isset($allowed[$data['kind']])) abort_unless(in_array($data['department'], $allowed[$data['kind']], true), 422, 'Loại xác minh không thuộc bộ phận được yêu cầu.');
            }
            if (! empty($data['evidence_attachment_id'])) {
                $case->attachments()->findOrFail($data['evidence_attachment_id']);
            }
            if (! empty($data['details']['order_item_id'])) {
                abort_unless($case->order && $case->order->items()->whereKey($data['details']['order_item_id'])->exists(), 422, 'Sản phẩm không thuộc đơn liên quan.');
            }
            if (array_key_exists('assigned_to', $data)) {
                if (! $parentId) $this->cases->authorize($user, $case, 'assign');
            }
            if (! empty($data['assigned_to'])) {
                $assignee = User::where('status', 'active')->findOrFail($data['assigned_to']);
                $department = $data['department'] ?? ($id ? CaseWorkItem::where('support_case_id', $case->id)->findOrFail($id)->department : null);
                abort_unless(app(SupportWorkAccess::class)->canReceive($assignee, $department), 422, 'Nhân viên phải có quyền nghiệp vụ và thuộc bộ phận nhận công việc.');
            }
            if ($id) {
                $work = CaseWorkItem::where('support_case_id', $case->id)->lockForUpdate()->findOrFail($id);
                if ($assignedContext) {
                    abort_unless($work->assigned_to === $user->id && $user->status === 'active' && app(SupportWorkAccess::class)->canReceive($user, $work->department), 403, 'Công việc đã được chuyển cho người khác.');
                    abort_unless(empty($work->details['accept_due_at']) || ! empty($work->details['claimed_at']), 422, 'Cần nhận công việc trước khi cập nhật kết quả.');
                }
                $beforeWork = $work->only(['status', 'assigned_to', 'department', 'version', 'due_at']);
                app(SupportApproval::class)->assertExecutionResult($work,$data['status']??$work->status);
                $oldStatus = $work->status;
                $oldAssignee = $work->assigned_to;
                abort_if(isset($data['assignment_mode']), 422, 'Chế độ giao việc chỉ dùng khi tạo công việc.');
                abort_if(in_array($work->status, ['completed', 'rejected'], true), 422, 'Kết quả đã trả về: tạo việc bổ sung để giữ nguyên lịch sử.');
                abort_unless($work->version === $data['version'], 409, 'Công việc đã thay đổi.');
                $procedure = app(CaseProcedureService::class);
                $changedResult = collect($data)->except(['version', 'assigned_to', 'due_at', 'idempotency_key', 'transfer_reason'])->contains(fn ($value, $key) => $work->{$key} != $value);
                if (array_key_exists('due_at', $data)) {
                    $this->cases->authorize($user, $case, 'assign');
                }
                if ($changedResult && empty($work->details['approval_request_id'])) {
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
                if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== $work->assigned_to) {
                    abort_unless(trim($data['transfer_reason'] ?? '') !== '', 422, 'Cần lý do chuyển công việc.');
                    $data['details'] = [...($data['details'] ?? []), 'transfer_reason' => $data['transfer_reason'], 'assigned_at' => now()->toISOString(), 'accept_due_at' => now()->addMinutes(config('support_center.work_sla.default.accept_minutes'))->toISOString(), 'claimed_at' => null];
                }
                unset($data['version'], $data['idempotency_key'], $data['required'], $data['transfer_reason']);
                if (isset($data['details'])) {
                    $data['details'] = [...($work->details ?? []), ...$data['details']];
                }
                $work->fill($data);
                if (in_array($work->status, ['completed', 'rejected'], true)) {
                    abort_if(CaseWorkItem::where('support_case_id', $case->id)->where('details->parent_work_id', $work->id)->where('required', true)->whereNotIn('status', ['completed', 'rejected'])->exists(), 422, 'Công việc còn yêu cầu phối hợp bắt buộc chưa có kết quả.');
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
                if (in_array($work->status, ['waiting_shop', 'waiting_partner', 'waiting_information'], true) && $oldStatus !== $work->status) {
                    $work->details = [...($work->details ?? []), 'wait_due_at' => now()->addMinutes($work->details['wait_minutes'] ?? config('support_center.work_sla.default.wait_minutes'))->toISOString()];
                }
                $work->version++;
                $work->save();
            } else {
                if (! $parentId && ! app(PermissionService::class)->allows($user, 'support_cases.assign') && ! (! CaseModuleService::incident($case) && $case->assigned_to === $user->id && app(CaseProcedureService::class)->canAct($user, 'customer_service'))) {
                    abort_unless(app(CaseProcedureService::class)->canAct($user, $data['department']), 403, 'Cần quyền phân công để giao việc sang bộ phận khác.');
                }
                if (isset($data['priority'])) { $data['details'] = [...($data['details'] ?? []), 'priority' => $data['priority']]; unset($data['priority']); }
                $requestData = collect($data)->except(['status', 'version'])->sortKeys()->all();
                $inputHash = hash('sha256', json_encode($parentId ? [$requestData, $parentId] : $requestData));
                if ($work = CaseWorkItem::where('idempotency_key', $data['idempotency_key'])->first()) {
                    if (isset($work->details['_request_hash'])) {
                        abort_unless($work->support_case_id === $case->id && $work->created_by === $user->id && $work->details['_request_hash'] === $inputHash, 409, 'Mã công việc đã dùng với nội dung khác.');

                        return $work;
                    }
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
                    if (CaseModuleService::incident($case)) {
                        abort_if(CaseWorkItem::where('support_case_id', $case->id)->where('details->procedure_step', $key)->whereNotIn('status', ['completed', 'rejected'])->exists(), 409, 'Bước này đã có công việc đang xử lý.');
                    }
                }
                if ($parentId) $data['details'] = [...($data['details'] ?? []), 'parent_work_id' => $parentId];
                if ($data['kind'] === 'source_update') {
                    abort_unless(CaseResolution::where('support_case_id', $case->id)->where('plan', 'source_update')->whereNotNull('approved_by')->exists(), 422, 'Cần phê duyệt thay đổi nguồn.');
                    app(SupportPublicPlan::class)->assertAccepted($case);
                    $data['details'] = [...($data['details'] ?? []), 'source_fingerprint' => app(SupportRequestContext::class)->fingerprint($case)];
                }
                $data = app(SupportWorkHandoff::class)->prepare($case, $data);
                $data['details'] = [...($data['details'] ?? []), '_request_hash' => $inputHash];
                $work = CaseWorkItem::create([...$data, 'support_case_id' => $case->id, 'created_by' => $user->id]);
            }
            $case->increment('version');
            $event = $this->cases->record($case, 'work_updated', ['before' => $beforeWork ?? null, 'after' => $work->only(['status', 'assigned_to', 'department', 'version', 'due_at']), 'work_id' => $work->id, 'parent_work_id' => $work->details['parent_work_id'] ?? null, 'requested_by' => $work->created_by, 'department' => $work->department, 'kind' => $work->kind, 'status' => $work->status, 'result' => $work->result, 'assigned_to' => $work->assigned_to, 'previous_assigned_to' => $oldAssignee ?? null, 'transfer_reason' => $work->details['transfer_reason'] ?? null, 'completed_by' => in_array($work->status, ['completed', 'rejected'], true) ? $user->id : null, 'completed_at' => in_array($work->status, ['completed', 'rejected'], true) ? now()->toISOString() : null], $user->id, null, true);

            if (! isset($oldAssignee) || $oldAssignee !== $work->assigned_to) {
                app(SupportWorkHandoff::class)->notifyAssignee($case, $work, $event->id);
            }
            if (isset($oldStatus) && ! in_array($oldStatus, ['completed', 'rejected'], true) && in_array($work->status, ['completed', 'rejected'], true)) {
                app(SupportWorkHandoff::class)->completed($case, $work, $user);
            }

            if(in_array($work->status,['completed','rejected'],true)&&!empty($work->details['parent_work_id']))app(SupportApproval::class)->sync($case,$user);
            return $work;
        }, 3);
    }

    public function resolution(SupportCase $case, array $data, User $user): CaseResolution
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->cases->authorize($user, $case, ($data['action'] ?? null) === 'approve' ? 'approve' : 'update');

        return DB::transaction(function () use ($case, $data, $user) {
            $action = $data['action'];
            if ($action === 'approve') app(WalletCancellationWorkflow::class)->assertIndependent($case, $user);
            $key = $data['idempotency_key'] ?? null;
            $hashData = $data; unset($hashData['idempotency_key']); ksort($hashData);
            $requestHash = hash('sha256', json_encode($hashData));
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            $resolution = CaseResolution::where('support_case_id', $case->id)->lockForUpdate()->first();
            if ($action === 'approve' && app(WalletCancellationWorkflow::class)->applies($case)) abort_if((int) $resolution?->proposed_by === (int) $user->id && ! app(WalletCancellationActorPolicy::class)->allows($case, $user), 403, 'Người đề xuất phương án hoàn và hủy không được tự phê duyệt.');
            if ($key && ($prior = $case->actions()->where('action', 'resolution_'.$action)->where('data->idempotency_key', $key)->first())) {
                abort_unless($prior->user_id === $user->id && ($prior->data['request_hash'] ?? '') === $requestHash && $resolution?->version === ($prior->data['resolution_version'] ?? null), 409, 'Mã gửi phương án đã dùng hoặc quyết định đã thay đổi. Tải lại để đối chiếu.');
                return $resolution;
            }
            abort_unless(($resolution?->version ?? 0) === $data['version'], 409, 'Phương án đã thay đổi.');
            $proofId = $data['evidence_attachment_id'] ?? $resolution?->evidence_attachment_id;
            if ($proofId && in_array($proofId, app(CaseEvidenceService::class)->financialIds($case))) app(PermissionService::class)->authorize($user, 'support_cases.refund.read');
            if ($case->type === 'cancel' || ! CaseModuleService::incident($case)) app(SupportProposal::class)->assertReady($case, $user, $action === 'approve' ? ($resolution?->plan ?? 'investigate') : ($data['plan'] ?? 'investigate'));
            $approvalService=app(SupportApproval::class);
            $request=$approvalService->latest($case);
            $qaDecisionData=[];
            if ($data['action'] === 'approve') {
                if($request){$state=$approvalService->present($case,$user,$request);abort_unless(in_array($state['status'],['pending','reviewing'],true),409,'Yêu cầu đã có quyết định hoặc cần bổ sung; không duyệt phiên bản cũ.');}

                abort_unless($resolution && ! $resolution->approved_by, 422, 'Cần phương án chưa được duyệt.');
                if($request&&($data['_approval_request_id']??null)===$request->id&&($state['qa_override']??false))$qaDecisionData=app(SupportApprovalQaOverride::class)->metadata($user,$data['qa_override_reason']??'');
                if($resolution->proposed_by===$user->id&&app(SupportApprovalPolicy::class)->allowsSelfApproval($user))$qaDecisionData=app(SupportApprovalPolicy::class)->metadata($user,'proposal',$data['decision_note']??'');
                abort_if($resolution->proposed_by === $user->id&&!$qaDecisionData, 403, 'Không được tự duyệt phương án.');
                if (app(WalletCancellationWorkflow::class)->applies($case)
                    && in_array((int) $user->id, [(int) $case->created_by, (int) $resolution->proposed_by], true)) {
                    $qaDecisionData += app(WalletCancellationActorPolicy::class)->metadata($case, $user, 'approve_plan', $data['decision_note'] ?? '');
                }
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
                abort_if($resolution?->approved_by, 409, 'Phương án đã được duyệt; không ghi đè quyết định còn hiệu lực.');
                app(CaseProcedureService::class)->assertResolution($case, $user, $data['plan']);
                if ($data['plan'] === 'explain') {
                    abort_unless($case->type === 'support' && ! CaseModuleService::incident($case) && (int) $data['compensation_limit_vnd'] === 0, 422, 'Giải thích không dùng cho hủy, sự cố hoặc ngân sách bồi thường.');
                }
                if ($data['plan'] === 'source_update') {
                    abort_unless(in_array(app(SupportCatalog::class)->key($case), ['order_change', 'delivery_change', 'payment_issue', 'fee_dispute'], true), 422, 'Hồ sơ không có nghiệp vụ thay đổi nguồn này.');
                }
                $case->attachments()->findOrFail($data['evidence_attachment_id']);
                if($request&&$resolution&&!in_array($resolution->plan,['investigate','explain'],true)){
                    $state=$approvalService->present($case,$user,$request);abort_if(in_array($state['status'],['pending','reviewing','needs_routing'],true),409,'Phương án đã gửi và đang chờ quyết định; không ghi đè.');
                }
                $direction=$data['handling_direction']??null;
                $directions=['cancel'=>['cancel','cancel_refund'],'refund'=>['refund_full','refund_partial'],'compensate'=>['compensate'],'return'=>['return'],'exchange'=>['exchange'],'reship'=>['reship'],'source_update'=>['source_update'],'investigate'=>['investigate'],'explain'=>['explain'],'reject_claim'=>['reject_claim'],'continue_delivery'=>['continue_delivery']];
                abort_if($direction!==null&&!in_array($direction,$directions[$data['plan']]??[],true),422,'Hướng xử lý không khớp phương án gửi duyệt.');
                unset($data['action'], $data['idempotency_key'],$data['handling_direction']);
                $resolution = CaseResolution::updateOrCreate(['support_case_id' => $case->id], [...$data, 'version' => ($resolution?->version ?? 0) + 1, 'proposed_by' => $user->id, 'approved_by' => null, 'approved_at' => null]);
            }
            $case->increment('version');
            $event=$this->cases->record($case, 'resolution_'.$action, ['resolution_id' => $resolution->id, 'resolution_version' => $resolution->version, 'idempotency_key' => $key, 'request_hash' => $requestHash, 'plan' => $resolution->plan, 'compensation_limit_vnd' => $resolution->compensation_limit_vnd, 'action_evidence_attachment_id' => $data['evidence_attachment_id'] ?? $resolution->evidence_attachment_id, ...($action==='propose'?['previous_approval_id'=>$request?->id,'approval_snapshot'=>$approvalService->snapshot($case,$resolution,$user,$direction??null),'execution_workflow'=>isset($direction)]:['approval_request_id'=>$request?->id,'decision_note'=>$data['decision_note']??'Phê duyệt phương án theo chính sách hiện có.','decision_key'=>$data['idempotency_key']??null,'source_status_at_approval'=>$case->order?->status,'source_fingerprint_at_approval'=>$approvalService->sourceFingerprint($case)]),...$qaDecisionData], $user->id, null, true);
            if($action==='propose')$approvalService->notify($case,$event);
            if($action==='approve'&&$request&&(!empty($request->data['execution_workflow'])||!empty($data['_approval_request_id'])))$approvalService->dispatch($case,$resolution,$request,$user);

            return $resolution;
        }, 3);
    }

    public function assertCompletable(SupportCase $case, string $next, ?User $user = null, bool $sourceCancellation = false): void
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
        abort_if(CaseWorkItem::where('support_case_id', $case->id)->where('required', true)->whereNotIn('status', ['completed', 'rejected'])->when($sourceCancellation,fn($q)=>$q->where(fn($q)=>$q->whereNull('details->execution_role')->orWhere('details->execution_role','!=','source_cancellation')))->exists(), 422, 'Còn công việc bắt buộc chưa hoàn tất.');
        app(SupportPublicPlan::class)->assertAccepted($case);
        if (! CaseModuleService::incident($case)) {
            abort_if(SupportCase::whereIn('id', app(CaseModuleService::class)->linkedIds($case))->whereNotIn('status', ['resolved', 'closed', 'rejected'])->exists(), 422, 'Sự cố liên quan còn nghĩa vụ điều tra; CSKH chưa thể chốt hỗ trợ.');
        }
        $resolution = CaseResolution::where('support_case_id', $case->id)->first();
        // A rejected, unexecuted wallet-cancellation request is not a cancellation decision.
        $walletDecline = $next === 'rejected' && app(WalletCancellationWorkflow::class)->applies($case);
        if ($walletDecline) {
            abort_if($case->refunds()->whereNotNull('credited_ledger_id')->exists() || \App\Models\FinancialAdjustment::where('support_case_id', $case->id)->whereNotIn('status', ['rejected', 'cancelled'])->exists(), 422, 'Can xu ly chung tu va khoan hoan truoc khi tu choi.');
        }
        abort_if(!$walletDecline&&!$sourceCancellation&&$case->type==='cancel'&&$resolution?->approved_by&&$resolution->plan==='cancel'&&$case->order?->status!=='cancelled',422,'Phương án hủy đã duyệt nhưng Order chưa hủy thành công tại nguồn; chưa thể kết thúc hồ sơ.');
        abort_if(!$walletDecline && $resolution && ! $resolution->approved_by && $resolution->plan !== 'explain', 422, 'Phương án chưa được phê duyệt.');
        if ($resolution?->plan === 'source_update') {
            $execution = CaseWorkItem::where('support_case_id', $case->id)->where('kind', 'source_update')->where('status', 'completed')->whereNotNull('evidence_attachment_id')->whereNotNull('external_reference')->latest('id')->first();
            abort_unless($execution, 422, 'Chưa có kết quả thực hiện tại nguồn.');
            app(SupportRequestContext::class)->assertApplied($case->fresh(), $execution->details['source_fingerprint'] ?? '');
        }
        abort_if($case->refunds()->whereNotNull('reversal_requested_by')->whereNull('reversal_ledger_id')->exists(), 422, 'Còn điều chỉnh tài chính chưa hoàn tất.');
        if(\App\Services\Finance\FinancialSchema::installed()){
            abort_if(\App\Models\FinancialAdjustment::where('support_case_id',$case->id)->whereIn('status',['draft','pending_approval','approved'])->exists(),422,'Còn chứng từ điều chỉnh tài chính chưa xử lý xong.');
            abort_if(\App\Models\RefundAllocation::whereHas('refund',fn($q)=>$q->where('support_case_id',$case->id))->whereIn('status',['reserved','executed'])->exists(),422,'Còn khoản hoàn chờ thực hiện hoặc đối soát.');
            if($case->order?->financial_policy_version && \App\Models\FinancialAdjustment::where('support_case_id',$case->id)->where('status','posted')->exists()){
                $position=app(\App\Services\Finance\FinancialReadService::class)->orderPosition($case->order);
                abort_unless($position['trusted'] && $position['excess_vnd']===0,422,'Còn tiền thừa hoặc nguồn chưa đối soát; chưa thể kết thúc hồ sơ tài chính.');
            }
        }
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
