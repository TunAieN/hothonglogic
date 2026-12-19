<?php

namespace App\Services\Support;

use App\Models\AuditLog;
use App\Models\CaseAction;
use App\Models\CaseResolution;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerNotification;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Orders\TaobaoPurchaseOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SupportCaseService
{
    public function __construct(private PermissionService $permissions, private CancellationEligibility $cancellation) {}

    public function scope(Builder $query, User $user): Builder
    {
        return $query->whereIn('type', array_values(array_filter(CaseWorkflow::TYPES, fn ($type) => $this->permissions->allows($user, 'support_cases.'.$type.'.read'))));
    }

    public function authorize(User $user, SupportCase $case, string $action = 'update'): void
    {
        if ($action === 'read' && app(SupportWorkAccess::class)->canRead($user, $case)) {
            return;
        }
        $this->permissions->authorize($user, 'support_cases.'.$case->type.'.read');
        $this->permissions->authorize($user, 'support_cases.'.$action);
    }

    public function create(array $data, ?User $user, ?int $customerId, ?int $accountId): SupportCase
    {
        return DB::transaction(function () use ($data, $user, $customerId, $accountId) {
            // Serialize submissions per actor before checking the unique idempotency key.
            if ($accountId) {
                CustomerAccount::lockForUpdate()->findOrFail($accountId);
            } elseif ($user) {
                User::lockForUpdate()->findOrFail($user->id);
            }
            $hash = hash('sha256', json_encode($data));
            if ($existing = SupportCase::where('idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless(($accountId === null || $existing->customer_id === $customerId) && $existing->customer_account_id === $accountId && $existing->created_by === $user?->id && hash_equals($existing->request_hash, $hash), 409, 'Mã gửi yêu cầu đã được sử dụng cho nội dung khác.');

                return $existing;
            }
            $order = null;
            if (! empty($data['order_id'])) {
                $order = Order::query()->when($accountId !== null, fn ($q) => $q->where('customer_id', $customerId))->lockForUpdate()->findOrFail($data['order_id']);
                abort_if($customerId !== null && $customerId !== $order->customer_id, 422, 'Đơn hàng không thuộc khách hàng đã chọn.');
                $customerId = $order->customer_id;
            }
            if ($data['type'] === 'cancel') {
                abort_unless($order, 422, 'Yêu cầu hủy phải liên kết đơn hàng.');
            }
            if (! empty($data['source_key']) && ($existing = SupportCase::where('source_key', $data['source_key'])->first())) {
                return $existing;
            }
            $record = $data;
            $requestContext = app(SupportRequestContext::class)->validate($data, $customerId);
            if ($accountId && $data['type'] === 'cancel') {
                // The order lock serializes even submissions from different accounts
                // of the same customer. Compare the validated scope, not the reason.
                $candidates = SupportCase::where('customer_id', $customerId)->where('order_id', $order->id)
                    ->where('type', 'cancel')->whereNotIn('status', CaseWorkflow::TERMINAL)
                    ->where(fn ($q) => $q->whereNull('source_key')->orWhere('source_key', 'not like', 'incident:%'))
                    ->orderBy('id')->get();
                foreach ($candidates as $candidate) {
                    if (app(SupportCatalog::class)->context($candidate) == $requestContext) {
                        return $candidate;
                    }
                }
                abort_unless(app(\App\Services\Orders\CustomerOrderCancellation::class)->canRequest($order), 422, 'Đơn đã kết thúc hoặc không thuộc phạm vi hủy thông thường. Vui lòng gửi yêu cầu hỗ trợ hậu mãi.');
            }
            unset($record['evidence_hashes'], $record['request_context']);
            $case = SupportCase::create([
                ...$record, 'code' => 'YC-'.strtoupper((string) Str::ulid()),
                'request_hash' => $hash, 'customer_id' => $customerId,
                'created_by' => $user?->id, 'customer_account_id' => $accountId,
                'department' => match ($data['type']) {
                    'cn_warehouse' => 'china_warehouse', 'vn_warehouse' => 'vietnam_warehouse', 'refund' => 'accounting', default => 'customer_service'
                },
            ]);
            $createdData = ['request_context' => $requestContext];
            if (! CaseModuleService::incident($case)) {
                $createdData['first_response_due_at'] = now()->addMinutes(config('support_center.first_response_minutes.'.$case->priority, 240))->toISOString();
            }
            if ($order) {
                $createdData['order_snapshot'] = $order->only(['id', 'order_code', 'status']) + ['captured_at' => now()->toISOString()];
            }
            $this->record($case, 'created', $createdData, $user?->id, $accountId, str_starts_with($case->source_key ?? '', 'incident:'));

            return $case;
        });
    }

    public function claim(SupportCase $case, array $data, User $user): SupportCase
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->authorize($user, $case);
        abort_unless($user->status === 'active' && (app(PermissionService::class)->isSuperAdmin($user) || app(SupportWorkAccess::class)->department($user) === 'customer_service') && ! CaseModuleService::incident($case), 403, 'Chỉ CSKH đủ quyền hoặc Super Admin đang hoạt động được tiếp nhận yêu cầu khách hàng.');

        return DB::transaction(function () use ($case, $data, $user) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_if(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Hồ sơ đã kết thúc.');
            if ($case->assigned_to === $user->id) {
                return $case;
            }
            abort_if($case->assigned_to !== null, 409, 'Hồ sơ đã được nhân viên khác tiếp nhận.');
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi.');
            $before = $case->only(['assigned_to', 'status']);
            $case->fill(collect($data)->only(['priority', 'due_at'])->all());
            $case->assigned_to = $user->id;
            $case->status = in_array($case->status, ['open', 'assigned'], true) ? 'verifying' : $case->status;
            $case->version++;
            $case->save();
            $this->record($case, 'case_claimed', ['before' => $before, 'after' => $case->only(['assigned_to', 'status'])], $user->id, null, true);
            if ($before['status'] !== $case->status) {
                $this->record($case, 'status_changed', ['status' => $case->status], $user->id);
            }

            return $case;
        }, 3);
    }

    public function update(SupportCase $case, array $data, User $user): SupportCase
    {
        $this->authorize($user, $case);
        abort_unless(app(CaseProcedureService::class)->canAct($user, CaseModuleService::incident($case) ? $case->department : 'customer_service'), 403, 'Người quản lý đúng bộ phận cập nhật hồ sơ; nhân viên chuyên môn cập nhật công việc được giao.');

        return DB::transaction(function () use ($case, $data, $user) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi. Vui lòng tải lại trước khi lưu.');
            abort_if(in_array($case->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
            if (array_key_exists('assigned_to', $data) || array_key_exists('department', $data)) {
                $this->permissions->authorize($user, 'support_cases.assign');
                if (CaseModuleService::incident($case) && isset($data['department'])) {
                    $allowedDepartments = match ($case->type) {
                        'cn_warehouse' => ['china_warehouse'], 'vn_warehouse' => ['vietnam_warehouse'], default => ['sales', 'operations'],
                    };
                    abort_unless(in_array($data['department'], $allowedDepartments, true), 422, 'Giữ bộ phận nghiệp vụ của sự cố; CSKH quản lý yêu cầu liên quan.');
                }
                if (! empty($data['assigned_to'])) {
                    $assignee = User::findOrFail($data['assigned_to']);
                    abort_unless($this->permissions->allows($assignee, 'support_cases.'.$case->type.'.read') && $this->permissions->allows($assignee, 'support_cases.update'), 422, 'Nhân viên không có quyền xử lý nhóm hồ sơ này.');
                    if (CaseModuleService::incident($case)) {
                        abort_unless(in_array('all', $assignee->role?->permissions ?? [], true) || $assignee->department === ($data['department'] ?? $case->department), 422, 'Người phụ trách sự cố phải thuộc bộ phận được giao.');
                    }
                }
            }
            $next = $data['status'] ?? $case->status;
            if (app(WalletCancellationWorkflow::class)->applies($case) && in_array($next, ['rejected', 'closed', 'resolved'], true) && $case->order?->status !== 'cancelled') {
                abort_if($next !== 'rejected' || $case->refunds()->whereNotNull('credited_ledger_id')->exists() || $case->refunds()->where('status', '!=', 'rejected')->exists()
                    || \App\Models\FinancialAdjustment::where('support_case_id', $case->id)->whereNotIn('status', ['rejected', 'cancelled'])->exists(),
                    422, 'Cần kết thúc khoản hoàn và chứng từ điều chỉnh đúng quy trình trước khi đóng hồ sơ hoặc giải phóng khóa.');
            }

            if (array_key_exists('assigned_to', $data) && $case->assigned_to && $data['assigned_to'] !== $case->assigned_to && ! CaseModuleService::incident($case)) {
                abort_unless(mb_strlen(trim($data['transfer_reason'] ?? '')) >= 5, 422, 'Cần lý do chuyển giao người phụ trách.');
            }
            if ($next !== $case->status) {
                abort_unless(in_array($next, CaseWorkflow::next($case->type, $case->status), true), 422, 'Chuyển trạng thái không hợp lệ.');
                if ($case->status === 'pending_approval' && $next === 'in_progress') {
                    $this->permissions->authorize($user, 'support_cases.approve');
                }
                if ($next === 'assigned') {
                    abort_unless($data['assigned_to'] ?? $case->assigned_to, 422, 'Cần chọn người phụ trách.');
                }
                if (in_array($next, ['resolved', 'closed', 'rejected'], true)) {
                    $reopened = $case->actions()->where('action', 'reopened')->latest('id')->first();
                    if ($reopened && ($data['result'] ?? $case->result) === $case->result) {
                        abort_unless($case->actions()->where('action', 'message_added')->where('id', '>', $reopened->id)->whereNotNull('user_id')->where('internal', false)->exists(), 422, 'Hồ sơ mở lại cần kết quả hoặc phản hồi mới trước khi kết thúc.');
                    }
                    app(CaseHandlingService::class)->assertCompletable($case, $next, $user);
                    abort_unless(trim($data['result'] ?? $case->result ?? '') !== '', 422, 'Cần ghi kết quả hoặc lý do.');
                    abort_if($case->refunds()->whereNotIn('status', ['reconciled', 'rejected'])->exists(), 422, 'Đề xuất hoàn tiền chưa hoàn tất đối soát.');
                    if ($case->type === 'refund') {
                        abort_unless($next === 'rejected' || $case->refunds()->where('status', 'reconciled')->exists(), 422, 'Hồ sơ hoàn tiền phải có kết quả thực hiện đã đối soát.');
                    }
                }
            }
            $before = $case->only(['status', 'assigned_to', 'department', 'priority', 'result', 'due_at']);
            unset($data['version']);
            $transferReason = $data['transfer_reason'] ?? null;
            unset($data['transfer_reason']);
            $case->fill($data);
            $case->version++;
            if ($next === 'resolved') {
                $case->resolved_at = now();
            }
            $case->save();
            $this->record($case, 'updated', ['before' => $before, 'after' => $case->only(array_keys($before)), 'transfer_reason' => $transferReason], $user->id, null, true);
            if ($before['status'] !== $case->status) {
                $this->record($case, 'status_changed', ['status' => $case->status, 'result' => $case->result], $user->id);
            }

            return $case;
        });
    }

    public function record(SupportCase $case, string $action, array $data = [], ?int $userId = null, ?int $accountId = null, bool $internal = false): CaseAction
    {
        $operational = str_starts_with($case->source_key ?? '', 'incident:');
        $internal = $internal || ($operational && $action !== 'refund_execute');
        $actor = $userId ? User::find($userId) : null;
        $auditContext = $actor ? app(SupportQaContext::class)->metadata($actor, $data['department'] ?? null) : [];
        if ($actor && $this->permissions->isSuperAdmin($actor) && in_array($action, ['case_claimed', 'work_claimed'], true)) {
            $targetDepartment = $action === 'case_claimed' ? 'customer_service' : ($data['department'] ?? null);
            if ($targetDepartment !== app(SupportWorkAccess::class)->department($actor)) $auditContext['override_reason'] = 'Super Admin nhận trách nhiệm xuyên bộ phận bằng quyền all.';
        }
        $auditContext += ['customer_account_id' => $accountId, 'support_case_id' => $case->id, 'work_item_id' => $data['work_id'] ?? null, 'action' => $action, 'occurred_at' => now()->toISOString()];
        if ($actor && ($data['wallet_single_actor_exception'] ?? false) === true) {
            $auditContext['wallet_single_actor'] = array_intersect_key($data, array_flip([
                'wallet_single_actor_exception', 'step', 'actor_user_id', 'actor_role', 'reason', 'database_port',
            ]));
        }
        if ($internal && $actor) $data['audit_context'] = $auditContext;
        $case->touch();
        if ($actor && !empty($data['super_admin_self_approval']) && app(SupportApprovalPolicy::class)->allowsSelfApproval($actor)) {
            $auditContext['super_admin_self_approval'] = array_intersect_key($data, array_flip(['super_admin_self_approval','approval_scope','authorization_basis','actor_user_id','actor_role','self_approval_reason','independent_decision']));
        }
        if ($actor && !empty($data['qa_approval_override']) && app(SupportApprovalQaOverride::class)->available($actor)) {
            $auditContext['is_qa_simulation'] = true;
            $auditContext['approval_qa_override'] = array_intersect_key($data, array_flip(['qa_approval_override','qa_override_reason','actor_user_id','actor_role','qa_database','qa_database_port','independent_decision']));
        }
        $entry = $case->actions()->create(['action' => $action, 'data' => $data, 'user_id' => $userId, 'customer_account_id' => $accountId, 'internal' => $internal]);
        if (Schema::hasTable('case_staff_notifications')) {
            $recipients = [];
            if ($case->assigned_to && $case->assigned_to !== $userId) {
                $recipients[] = $case->assigned_to;
            }
            if ($action === 'created') {
                $recipients = [...$recipients, ...User::with('role')->where('status', 'active')->get()->filter(fn ($u) => $this->permissions->allows($u, 'support_cases.assign') && $this->permissions->allows($u, 'support_cases.'.$case->type.'.read'))->pluck('id')->all()];
            }
            foreach (array_unique($recipients) as $recipient) {
                DB::table('case_staff_notifications')->insert(['support_case_id' => $case->id, 'case_action_id' => $entry->id, 'user_id' => $recipient, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        AuditLog::create(['user_id' => $userId, 'action' => 'support_case.'.$action, 'entity_type' => 'SupportCase', 'entity_id' => $case->id, 'before_data' => $data['before'] ?? null, 'after_data' => ['action_id' => $entry->id, 'context' => $auditContext, 'after' => $data['after'] ?? null, 'override_reason' => $data['transfer_reason'] ?? $auditContext['override_reason'] ?? null], 'created_at' => now()]);
        if (! $internal && $case->customer_id) {
            CustomerNotification::create([
                'customer_id' => $case->customer_id, 'order_id' => $case->order_id, 'sent_by' => $userId,
                'type' => 'support_case_updated', 'channel' => 'in_app', 'status' => 'sent',
                'title' => 'Cập nhật hồ sơ '.$case->code, 'body' => $action === 'refund_execute' && ($data['settlement_method'] ?? '') === 'wallet'
                    ? 'VietTrung đã hoàn '.number_format($data['amount_vnd'], 0, ',', '.').'đ vào số dư tài khoản. Mã giao dịch: '.$data['reference'].'. Bạn có thể dùng số dư để thanh toán dịch vụ VietTrung Order.'
                    : 'Hồ sơ của bạn có cập nhật mới. Mở hồ sơ để xem chi tiết.',
                'action_url' => $operational ? '/tai-khoan/vi' : '/tai-khoan/ho-tro?case='.$case->id,
                'idempotency_key' => 'support-action:'.$entry->id, 'sent_at' => now(),
            ]);
        }

        return $entry;
    }

    public function cancelOrder(SupportCase $case, User $user, int $version, string $result): void
    {
        $this->authorize($user, $case, 'approve');
        abort_unless(config('business.writes_enabled') && config('business.financial_writes_enabled'), 423, 'Cần mở quyền ghi nghiệp vụ và tài chính để duyệt hủy.');
        abort_if(trim($result) === '', 422, 'Cần ghi căn cứ hủy đơn.');
        DB::transaction(function () use ($case, $user, $version, $result) {
            $case = $this->lockFinancialContext($case);
            abort_unless($case->version === $version && $case->type === 'cancel' && $case->status === 'pending_approval', 409, 'Cần hồ sơ hủy đang chờ phê duyệt và phiên bản mới nhất.');
            app(SupportApproval::class)->sync($case,$user);
            app(CaseHandlingService::class)->assertCompletable($case, 'resolved', $user,true);
            $order = Order::lockForUpdate()->findOrFail($case->order_id);
            $vouchers = $order->paymentVouchers()->orderBy('id')->lockForUpdate()->get();
            foreach ($vouchers as $voucher) {
                $voucher->transactions()->orderBy('id')->lockForUpdate()->get();
            }
            $eligibility = $this->cancellation->inspect($order);
            abort_unless($eligibility['can_cancel'], 422, $eligibility['reason']);
            if ($order->taobaoPurchaseOrders()->exists()) {
                $resolution = CaseResolution::where('support_case_id', $case->id)->lockForUpdate()->firstOrFail();
                app(TaobaoPurchaseOrderService::class)->cancelForSupport($order, $resolution, $user);
            }
            if($order->financial_policy_version){
                $finance=app(\App\Services\Finance\FinancialCancellationService::class);
                $finance->withApprovedCancellation($order,$case,function()use($order,$case,$user,$result,$vouchers){
                    $before=$order->only(['status','deposit_status','deposit_paid_amount_vnd','deposit_remaining_amount_vnd']);
                    // Keep the settlement and its earned-fee receivable. A deposit
                    // is archived only after its allocations moved or were refunded.
                    foreach($vouchers->where('voucher_type','deposit') as $voucher){
                        abort_unless(app(\App\Services\Finance\PaymentAllocationService::class)->availableRows($voucher)===[],409,'Cọc còn nguồn chưa quyết toán.');
                        if(!$voucher->cancelled_at)$voucher->update(['status'=>'cancelled','cancelled_at'=>now(),'cancelled_by'=>$user->id,'cancelled_reason'=>'Quyết toán tại Support '.$case->code]);
                    }
                    $order->update(['status'=>'cancelled','deposit_status'=>'cancelled','deposit_remaining_amount_vnd'=>0]);
                    $case->setRelation('order',$order);app(SupportApproval::class)->sync($case,$user);
                    $case->update(['status'=>'resolved','result'=>$result,'version'=>$case->version+1,'resolved_at'=>now()]);
                    $this->record($case,'financial_cancellation_settled',['order_id'=>$order->id,'before_order'=>$before,
                        'after_order'=>$order->only(array_keys($before)),'position'=>app(\App\Services\Finance\FinancialReadService::class)->orderPosition($order)],$user->id,null,true);
                    $this->record($case,'order_cancelled',['order_id'=>$order->id,'result'=>$result],$user->id);
                });
                return;
            }
            $settled = [];
            foreach ($vouchers as $voucher) {
                if ($voucher->cancelled_at) {
                    continue;
                }
                $before = $voucher->only(['status', 'total_amount', 'paid_amount', 'cancelled_at']);
                // This is a support-approved settlement, not ordinary voucher cancel.
                // Preserve the original receipts, invoice, totals and refund records.
                $voucher->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $user->id,
                    'cancelled_reason' => 'Support '.$case->code.': '.$result]);
                $settled[] = ['voucher_id' => $voucher->id, 'before' => $before,
                    'after' => $voucher->only(array_keys($before)),
                    'transaction_ids' => $voucher->transactions()->pluck('id')->all()];
            }
            $snapshot = $order->only(['status', 'deposit_status', 'deposit_paid_amount_vnd', 'deposit_remaining_amount_vnd']);
            $order->update(['status' => 'cancelled', 'deposit_status' => 'cancelled', 'deposit_remaining_amount_vnd' => 0,
                'deposit_paid_amount_vnd' => (int) round($order->paymentVouchers()->where('voucher_type', 'deposit')->sum('paid_amount'))]);
            $case->setRelation('order',$order);
            app(SupportApproval::class)->sync($case,$user);
            $case->update(['status' => 'resolved', 'result' => $result, 'version' => $case->version + 1, 'resolved_at' => now()]);
            $this->record($case, 'deposit_obligations_settled', ['order_id' => $order->id, 'vouchers' => $settled,
                'before_order' => $snapshot, 'after_order' => $order->only(array_keys($snapshot)),
                'refund_ids' => RefundRequest::whereIn('payment_transaction_id', $order->paymentVouchers()->join('payment_transactions', 'payment_transactions.payment_voucher_id', '=', 'payment_vouchers.id')->select('payment_transactions.id'))->where('status', 'reconciled')->pluck('id')->all()], $user->id, null, true);
            $this->record($case, 'order_cancelled', ['order_id' => $order->id, 'result' => $result], $user->id);
        });
    }

    public function lockFinancialContext(SupportCase $case): SupportCase
    {
        // Same customer lock as wallet/SePay, then the order lock used by deposit
        // confirmation. Refund and cancel writers use this order consistently.
        Customer::lockForUpdate()->findOrFail($case->customer_id);
        if ($case->order_id) {
            $order = Order::lockForUpdate()->findOrFail($case->order_id);
            abort_unless($order->customer_id === $case->customer_id, 422, 'Hồ sơ và đơn hàng không cùng khách hàng.');
        }

        return SupportCase::lockForUpdate()->findOrFail($case->id);
    }
}
