<?php

namespace App\Http\Controllers;

use App\Models\CaseMessage;
use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\CnPackage;
use App\Models\Customer;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Orders\PurchaseOwnershipService;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Support\CancellationEligibility;
use App\Services\Support\CaseCustomerProgress;
use App\Services\Support\CaseEvidenceService;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\CaseInvestigationService;
use App\Services\Support\CaseModuleService;
use App\Services\Support\CaseProcedureService;
use App\Services\Support\CaseRefundService;
use App\Services\Support\CaseWorkflow;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportCatalog;
use App\Services\Support\SupportPublicPlan;
use App\Services\Support\SupportRequestContext;
use App\Services\Support\SupportWorkAccess;
use App\Services\Support\SupportWorkHandoff;
use App\Services\Support\WarehouseCaseService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SupportCaseController extends Controller
{
    public function __construct(private SupportCaseService $cases, private PermissionService $permissions) {}

    private function customer(Request $r): bool
    {
        return $r->is('customer-portal/*');
    }

    private function query(Request $r)
    {
        abort_unless(Schema::hasTable('support_cases'), 503, 'Trung tâm hỗ trợ chưa được kích hoạt migration.');
        $q = SupportCase::query();
        if ($this->customer($r)) {
            return $q->where('customer_id', $r->user('customer')->customer_id)->where(fn ($q) => $q->whereNull('source_key')->orWhere('source_key', 'not like', 'incident:%'));
        }
        $this->permissions->authorize($r->user(), 'support_cases.read');

        $q = $this->cases->scope($q, $r->user());
        $module = $r->is('api/customer-support*') ? 'customer' : ($r->is('api/incident-management*') ? 'incidents' : null);
        if ($module) {
            app(CaseModuleService::class)->scope($q, $module);
        }

        return $q;
    }

    private function find(Request $r, int $case): SupportCase
    {
        return $this->query($r)->findOrFail($case);
    }

    public function index(Request $r)
    {
        $data = $r->validate(['case_scope' => 'nullable|in:all,mine,unassigned,resolved', 'type' => ['nullable', Rule::in([...CaseWorkflow::TYPES, 'warehouse'])], 'status' => ['nullable', Rule::in(array_keys(CaseWorkflow::TRANSITIONS))], 'statuses' => 'nullable|array|min:1|max:9', 'statuses.*' => [Rule::in(array_keys(CaseWorkflow::TRANSITIONS))], 'q' => 'nullable|string|max:100', 'department' => 'nullable|string|max:40', 'category' => 'nullable|string|max:80', 'assigned_to' => 'nullable|integer|min:1', 'priority' => 'nullable|in:low,normal,high,urgent', 'page' => 'nullable|integer|min:1']);
        $base = $this->query($r);
        if (! $this->customer($r) && $r->is('api/customer-support*')) {
            match ($data['case_scope'] ?? 'all') {
                'mine' => $base->where('assigned_to', $r->user()->id),
                'unassigned' => $base->whereNull('assigned_to')->whereNotIn('status', ['resolved', 'closed', 'rejected']),
                'resolved' => $base->whereIn('status', ['resolved', 'closed', 'rejected']),
                default => null,
            };
        }
        $counts = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $sum = fn (array $statuses) => array_sum(array_map(fn ($status) => (int) ($counts[$status] ?? 0), $statuses));
        $stats = ['open' => $sum(['open']), 'verifying' => $sum(['assigned', 'verifying', 'in_progress', 'waiting_customer']), 'pending_approval' => $sum(['pending_approval']), 'overdue' => (clone $base)->whereNotIn('status', ['resolved', 'closed', 'rejected'])->where('due_at', '<', now())->count(),
            'total' => (int) $counts->sum(), 'processing' => $sum(['assigned', 'verifying', 'pending_approval', 'in_progress']), 'waiting_customer' => $sum(['waiting_customer']), 'resolved' => $sum(['resolved', 'closed', 'rejected'])];
        $stats['waiting_partner'] = (clone $base)->whereNotIn('status', ['resolved', 'closed', 'rejected'])->whereHas('workItems', fn ($q) => $q->whereIn('status', ['waiting_shop', 'waiting_partner']))->count();
        $stats['waiting_other'] = (clone $base)->whereNotIn('status', ['resolved', 'closed', 'rejected'])->where(function ($q) {
            $q->whereHas('workItems', fn ($w) => $w->where('department', '!=', 'customer_service')->whereNotIn('status', ['completed', 'rejected']))
                ->orWhereHas('actions', fn ($a) => $a->where('action', 'case_linked')->whereIn('data->related_id', SupportCase::whereNotIn('status', ['resolved', 'closed', 'rejected'])->select('id')));
        })->count();
        if (! empty($data['statuses'])) {
            $base->whereIn('status', $data['statuses']);
        }
        if (($data['type'] ?? null) === 'warehouse') {
            $base->whereIn('type', ['cn_warehouse', 'vn_warehouse']);
            unset($data['type']);
        }
        if (! empty($data['category'])) {
            if (in_array($data['category'], ['cancel', 'refund'], true)) {
                $base->where('type', $data['category']);
            } elseif ($data['category'] === 'tracking_mismatch') {
                $base->where('category', 'tracking_mismatch');
            } else {
                $aliases = ['consultation' => ['consultation', 'order', 'tracking', 'other'], 'item_claim' => ['item_claim', 'missing', 'damaged', 'wrong_sku'], 'payment_issue' => ['payment_issue', 'payment'], 'account_service' => ['account_service', 'account']];
                $base->where('type', 'support')->whereIn('category', $aliases[$data['category']] ?? [$data['category']]);
            }
        }
        foreach (['type', 'status', 'department', 'assigned_to', 'priority'] as $key) {
            if (! empty($data[$key])) {
                $base->where($key, $data[$key]);
            }
        }
        if (! empty($data['q'])) {
            $base->where(function ($q) use ($data) {
                $search = '%'.$data['q'].'%';
                $q->where('code', 'like', $search)->orWhere('title', 'like', $search)->orWhereHas('order', fn ($o) => $o->where('order_code', 'like', $search));
                $q->orWhereHas('cnPackage', fn ($p) => $p->where('tracking_number', 'like', $search))->orWhereHas('vnPackage', fn ($p) => $p->where('tracking_number_snapshot', 'like', $search))->orWhereHas('order.orderTrackings', fn ($t) => $t->where('tracking_number', 'like', $search));
                if (! $this->customer(request())) {
                    $q->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $search));
                }
            });
        }
        if (! $this->customer($r) && $r->is('api/customer-support*')) {
            $base->withCount(['workItems as pending_work_count' => fn ($q) => $q->whereNotIn('status', ['completed', 'rejected'])]);
        }
        $page = $base->with(['customer', 'order', 'assignee', 'cnPackage', 'vnPackage'])->latest('updated_at')->latest('id')->paginate(20);
        $orders = $this->customer($r) || $this->permissions->allows($r->user(), 'orders.read') ? Order::query()->when($this->customer($r), fn ($q) => $q->where('customer_id', $r->user('customer')->customer_id))->latest('id')->limit(100)->get(['id', 'order_code']) : [];
        $customers = ! $this->customer($r) && $this->permissions->allows($r->user(), 'customers.read') ? Customer::latest('id')->limit(100)->get(['id', 'code', 'name'])->map(fn ($c) => $c->only(['id', 'code', 'name'])) : [];
        $notifications = $this->customer($r) || ! Schema::hasTable('case_staff_notifications') ? [] : DB::table('case_staff_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->whereIn('support_case_id', $this->query($r)->select('id'))->latest('id')->limit(20)->get(['id', 'support_case_id', 'created_at']);
        $notifications = collect($notifications)->map(fn ($n) => ['id' => $n->id, 'support_case_id' => $n->support_case_id, 'created_at' => CarbonImmutable::parse($n->created_at, 'UTC')->toISOString()]);

        return response()->json(['data' => $page->map(fn ($c) => $this->summary($c, $this->customer($r))), 'meta' => ['total' => $page->total(), 'last_page' => $page->lastPage(), 'current_page' => $page->currentPage()], 'stats' => $stats, 'orders' => $orders, 'customers' => $customers, 'notifications' => $notifications, 'staff' => ! $this->customer($r) && $this->permissions->allows($r->user(), 'support_cases.assign') ? User::where('status', 'active')->get(['id', 'name']) : [], 'catalog' => app(SupportCatalog::class)->groups(), 'permissions' => $this->customer($r) ? [] : $this->allowed($r->user())])->header('Cache-Control', 'no-store');
    }

    private function allowed(User $user): array
    {
        return array_values(array_filter(['read', 'update', 'assign', 'approve', 'refund.propose', 'refund.review', 'refund.approve', 'refund.execute', 'refund.reconcile', 'refund.reject', ...array_map(fn ($type) => $type.'.read', CaseWorkflow::TYPES)], fn ($p) => $this->permissions->allows($user, 'support_cases.'.$p)));
    }

    private function summary(SupportCase $c, bool $customer): array
    {
        $result = $c->only(['id', 'code', 'type', 'category', 'title', 'status', 'priority', 'created_at', 'updated_at', 'resolved_at', 'due_at', 'version']);
        $catalog = app(SupportCatalog::class);
        $result['group'] = $catalog->key($c);
        if ($c->getAttribute('pending_work_count') !== null) $result['pending_work_count'] = (int) $c->getAttribute('pending_work_count');
        $result['group_label'] = $catalog->displayGroups()[$result['group']]['label'];
        $result['withdrawal'] = app(\App\Services\Support\SupportWithdrawal::class)->state($c);
        $result['order'] = $c->order?->only(['id', 'order_code', 'status']);
        $result['wallet_cancellation'] = app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($c);
        if (! $customer) {
            $result += ['customer' => $c->customer?->only(['id', 'name']), 'assignee' => $c->assignee?->only(['id', 'name']), 'department' => $c->department];
            $result += ['module' => CaseModuleService::incident($c) ? 'incidents' : 'customer', 'source_label' => $c->cnPackage?->tracking_number ?? $c->vnPackage?->tracking_number_snapshot, 'source_id' => $c->cn_package_id ?? $c->vn_package_id, 'receipt_id' => $c->vn_batch_receipt_id];
        }

        return $result;
    }

    public function show(Request $r, int $case, CancellationEligibility $cancellation)
    {
        $c = $this->find($r, $case)->load(['order', 'customer', 'assignee']);
        $customer = $this->customer($r);
        $financialRead = $customer || $this->permissions->allows($r->user(), 'support_cases.refund.read');
        $blockedFiles = $financialRead ? [] : app(CaseEvidenceService::class)->financialIds($c);
        $result = $this->summary($c, $customer) + $c->only(['description', 'result']);
        if (! $customer) {
            $result['related_cases'] = app(CaseModuleService::class)->related($c, $r->user());
        }
        if ($customer) $result['withdrawal'] = app(\App\Services\Support\SupportWithdrawal::class)->inspect($c);
        $result['request_context'] = app(SupportCatalog::class)->context($c);
        $result['public_plan'] = app(SupportPublicPlan::class)->current($c);
        $result['order_snapshot'] = $c->actions()->where('action', 'created')->oldest('id')->first()?->data['order_snapshot'] ?? null;
        $result['messages'] = $c->messages()->when($customer, fn ($q) => $q->where('internal', false))->with('author')->orderBy('id')->get()->map(fn ($m) => $m->only(['id', 'body', 'internal', 'created_at']) + ['evidence_attachment_ids' => $c->actions()->where('action', 'message_added')->where('data->message_id', $m->id)->first()?->data['evidence_attachment_ids'] ?? [], 'author' => $m->customer_account_id ? 'Khách hàng' : ($customer ? 'Nhân viên hỗ trợ' : $m->author?->name)]);
        $categories = [];
        foreach ($c->actions()->whereIn('action', ['evidence_added', 'warehouse_evidence_linked'])->get() as $event) {
            foreach ($event->data['attachment_ids'] ?? [$event->data['attachment_id'] ?? null] as $id) {
                if ($id) {
                    $categories[$id] = $event->data['category'] ?? 'other';
                }
            }
        }
        $result['attachments'] = collect(app(CaseEvidenceService::class)->present($c, $c->attachments()->whereNotIn('id', $blockedFiles)->when($customer, fn ($q) => $q->where('internal', false))->orderBy('id')->get(), $customer))->map(fn ($a) => $a + ['category' => $categories[$a['id']] ?? 'other']);
        $result['actions'] = $c->actions()->when($customer, fn ($q) => $q->where('internal', false))->with('author')->orderBy('id')->get()->filter(fn ($a) => $customer || $financialRead || ! str_starts_with($a->action, 'refund'))->map(function ($a) use ($customer, $financialRead) {
            $data = $a->action === 'resolution_draft_saved' ? ['draft_owner_id' => $a->user_id] : $a->data;
            unset($data['approval_snapshot']);
            if ($customer) {
                foreach (['request_hash', 'idempotency_key', 'finance_signature', 'resolution_id', 'resolution_version', 'super_admin_self_approval', 'approval_scope', 'authorization_basis', 'actor_user_id', 'actor_role', 'self_approval_reason', 'independent_decision'] as $key) {
                    unset($data[$key]);
                }
            } if (! $financialRead && (($data['department'] ?? '') === 'accounting' || ($data['kind'] ?? '') === 'financial_verification')) {
                unset($data['result'], $data['note']);
            }

            return $a->only(['id', 'action', 'created_at']) + ['data' => $data, 'author' => $a->customer_account_id ? 'Khách hàng' : ($a->user_id ? ($customer ? 'Nhân viên hỗ trợ' : $a->author?->name) : 'Hệ thống')];
        })->values();
        $result['refunds'] = $financialRead ? $c->refunds()->orderBy('id')->get()->map(fn ($f) => $customer ? $f->only(['id', 'amount_vnd', 'deduction_vnd', 'status', 'executed_at', 'settlement_method', 'source_type', 'credited_ledger_id', 'payment_reference', 'reversal_ledger_id','financial_adjustment_id']) : $f->toArray()) : [];
        if (!$customer && $financialRead && app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($c)) $result['wallet_cancellation_vouchers'] = $c->order?->paymentVouchers()->where('voucher_type', 'deposit')->get(['id', 'voucher_code', 'paid_amount']);
        $result['financial_adjustments']=$financialRead ? app(\App\Services\Finance\FinancialReadService::class)->caseDocuments($c,$customer) : [];
        $result['financial_adjustment_available']=$financialRead && \App\Services\Finance\FinancialSchema::installed() && (bool)$c->order?->financial_policy_version;
        if ($customer) {
            $result['progress'] = app(CaseCustomerProgress::class)->describe($c);
        }
        if (! $customer) {
            $result['wallet_cancellation_single_actor'] = app(\App\Services\Support\WalletCancellationActorPolicy::class)->allows($c, $r->user());
            $result['can_self_approve_refund'] = (! app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($c) && app(\App\Services\Support\SupportApprovalPolicy::class)->allowsSelfApproval($r->user()));
            $result['approval'] = app(\App\Services\Support\SupportApproval::class)->present($c,$r->user());
            $result['investigation'] = DB::transaction(fn () => app(CaseInvestigationService::class)->inspect($c, $r->user()));
            if (app(CaseProcedureService::class)->canAct($r->user(), CaseModuleService::incident($c) ? $c->department : 'customer_service')) $result['proposal'] = app(\App\Services\Support\SupportProposal::class)->context($c, $r->user(), $result['investigation']);
            $workEvents = $c->actions()->whereIn('action', ['work_updated', 'work_withdrawn'])->orderBy('id')->get()->keyBy(fn ($a) => (string) $a->data['work_id']);
            $result['work_items'] = Schema::hasTable('case_work_items') ? CaseWorkItem::where('support_case_id', $c->id)->orderBy('id')->get()->map(function ($work) use ($workEvents, $r) {
                $event = $workEvents->get((string) $work->id);

                return app(SupportWorkAccess::class)->present($work, $r->user()) + ['completed_by' => in_array($work->status, ['completed', 'rejected'], true) ? $event?->user_id : null, 'completed_at' => in_array($work->status, ['completed', 'rejected'], true) ? $event?->created_at : null];
            }) : [];
            $result['resolution'] = Schema::hasTable('case_resolutions') ? CaseResolution::where('support_case_id', $c->id)->first() : null;
            $result['balance_vnd'] = $c->customer_id && $this->permissions->allows($r->user(), 'support_cases.refund.read') ? app(CustomerLedgerService::class)->balance($c->customer_id) : null;
            $result['ledger_sources'] = $c->customer_id && $this->permissions->allows($r->user(), 'support_cases.refund.propose') ? CustomerBalanceLedger::where('customer_id', $c->customer_id)->where('type', 'debit')->whereNull('transaction_id')
                ->whereHas('voucher', fn ($q) => $q->where('customer_id', $c->customer_id)->when($c->order_id,
                    fn ($q) => $q->where(fn($q)=>$q->where('order_id',$c->order_id)->orWhereHas('packages',fn($p)=>$p->where('order_id',$c->order_id)))))
                ->get(['id', 'payment_voucher_id', 'amount', 'description']) : [];
            $result['transitions'] = CaseWorkflow::next($c->type, $c->status);
            $result['work_results'] = app(SupportWorkHandoff::class)->signals($c);
            $result['capabilities'] = [
                'can_claim' => ! CaseModuleService::incident($c) && ! $c->assigned_to && ! in_array($c->status, ['resolved', 'closed', 'rejected'], true) && $r->user()->status === 'active' && ($this->permissions->isSuperAdmin($r->user()) || app(SupportWorkAccess::class)->department($r->user()) === 'customer_service') && $this->permissions->allows($r->user(), 'support_cases.'.$c->type.'.read') && $this->permissions->allows($r->user(), 'support_cases.update'),
                'can_coordinate' => ! in_array($c->status, ['resolved', 'closed', 'rejected'], true) && app(CaseProcedureService::class)->canAct($r->user(), CaseModuleService::incident($c) ? $c->department : 'customer_service') && ($c->assigned_to === $r->user()->id || $this->permissions->allows($r->user(), 'support_cases.assign')),
            ];
            $result['purchase_assignment'] = $c->order ? app(PurchaseOwnershipService::class)->describe($c->order) : null;
            $result['assignees'] = User::with('role')->where('status', 'active')->get()->filter(fn ($u) => ($this->permissions->allows($u, 'support_cases.'.$c->type.'.read') && $this->permissions->allows($u, 'support_cases.update')) || app(SupportWorkAccess::class)->canReceive($u, $u->department))->map(fn ($u) => [...$u->only(['id', 'name']), 'department' => app(SupportWorkAccess::class)->department($u), 'is_super_admin' => $this->permissions->isSuperAdmin($u)] + ['can_manage_case' => app(CaseProcedureService::class)->canAct($u, CaseModuleService::incident($c) ? $c->department : 'customer_service')])->values();
            $result['cn_package'] = $c->cnPackage?->only(['id', 'tracking_number', 'status', 'note', 'weight']);
            $result['vn_package'] = $c->vnPackage?->load(['inspectedItems'])->only(['id', 'cn_batch_id', 'tracking_number_snapshot', 'inspection_status', 'physical_condition', 'item_inspection_status', 'error_resolution_status', 'exception_reason', 'actual_weight', 'cn_weight_snapshot', 'resolution_result', 'inspectedItems']);
            $result['vn_receipt'] = $c->vnBatchReceipt?->only(['id', 'cn_batch_id', 'status', 'total_expected_packages', 'total_received_packages', 'total_missing_packages']);
            $result['transactions'] = $c->customer_id && $this->permissions->allows($r->user(), 'support_cases.refund.propose')
                ? PaymentTransaction::with('voucher')->where('status', 'confirmed')
                    ->whereHas('voucher', fn ($q) => $q->where('customer_id', $c->customer_id)->when($c->order_id,
                        fn ($q) => $q->where(fn($q)=>$q->where('order_id',$c->order_id)->orWhereHas('packages',fn($p)=>$p->where('order_id',$c->order_id)))))
                    ->get(['id', 'payment_voucher_id', 'transaction_code', 'amount', 'payment_method'])
                    ->map(fn ($t) => app(CaseRefundService::class)->budget($t,$c->order_id)) : [];
        }
        $result['cancellation'] = $c->order ? $cancellation->inspect($c->order) : null;

        return response()->json(['case' => $result])->header('Cache-Control', 'no-store');
    }

    public function store(Request $r)
    {
        $this->query($r);
        if (is_string($r->input('request_context'))) {
            $decoded = json_decode($r->input('request_context'), true);
            abort_unless(is_array($decoded), 422, 'Dữ liệu yêu cầu bổ sung chưa hợp lệ.');
            $r->merge(['request_context' => $decoded]);
        }
        $customer = $this->customer($r);
        $data = $r->validate(['idempotency_key' => 'required|uuid', 'type' => ['required', Rule::in($customer ? ['support', 'cancel', 'refund'] : CaseWorkflow::TYPES)], 'category' => 'required|string|max:80', 'title' => 'required|string|min:5|max:255', 'description' => 'required|string|min:10|max:10000', 'order_id' => 'nullable|integer|min:1']);
        $data += $r->validate([
            'request_context' => 'sometimes|array:order_item_id,affected_quantity,received_quantity,issue_type,requested_color,requested_size,requested_sku,requested_quantity,purchase_note,requested_address_id,requested_phone,delivery_method,payment_voucher_id,tracking_id,previous_case_id,fee_component',
            'request_context.order_item_id' => 'nullable|integer|min:1', 'request_context.affected_quantity' => 'nullable|integer|min:1|max:1000000', 'request_context.received_quantity' => 'nullable|integer|min:0|max:1000000',
            'request_context.issue_type' => 'nullable|in:missing,wrong_sku,damaged,not_as_described',
            'request_context.requested_color' => 'nullable|string|max:255', 'request_context.requested_size' => 'nullable|string|max:255', 'request_context.requested_sku' => 'nullable|string|max:255',
            'request_context.requested_quantity' => 'nullable|integer|min:1|max:1000000', 'request_context.purchase_note' => 'nullable|string|max:2000',
            'request_context.requested_address_id' => 'nullable|integer|min:1', 'request_context.requested_phone' => 'nullable|string|max:30', 'request_context.delivery_method' => 'nullable|in:pickup_at_warehouse,delivery',
            'request_context.payment_voucher_id' => 'nullable|integer|min:1', 'request_context.tracking_id' => 'nullable|integer|min:1', 'request_context.previous_case_id' => 'nullable|integer|min:1',
            'request_context.fee_component' => 'nullable|in:product,service,exchange,international,weight,domestic,surcharge',
        ]);
        if (! $customer) {
            $this->permissions->authorize($r->user(), 'support_cases.update');
            $this->permissions->authorize($r->user(), 'support_cases.'.$data['type'].'.read');
            abort_if(in_array($data['type'], ['cn_warehouse', 'vn_warehouse'], true), 422, 'Tạo hồ sơ kho từ kiện nguồn để bảo đảm truy vết.');
            if (! empty($data['order_id'])) {
                $this->permissions->authorize($r->user(), 'orders.read');
            }
            if ($r->filled('customer_id')) {
                $this->permissions->authorize($r->user(), 'customers.read');
                $data += $r->validate(['customer_id' => 'required|integer|exists:customers,id']);
            }
            abort_unless(! empty($data['order_id']) || ! empty($data['customer_id']), 422, 'Cần chọn khách hàng hoặc đơn liên quan.');
        }
        $evidence = $this->validatedEvidence($r, false);
        abort_if($customer && ($evidence['internal'] ?? false), 403);
        if (! empty($evidence['files'])) {
            $data['evidence_hashes'] = array_map(fn ($file) => ['name' => $file->getClientOriginalName(), 'sha256' => hash_file('sha256', $file->getRealPath())], $evidence['files']);
        }
        $stored = [];
        try {
            $case = DB::transaction(function () use ($data, $customer, $r, $evidence, &$stored) {
                $case = $this->cases->create($data, $customer ? null : $r->user(), $customer ? $r->user('customer')->customer_id : ($data['customer_id'] ?? null), $customer ? $r->user('customer')->id : null);
                if ($case->wasRecentlyCreated && ! empty($evidence['files'])) {
                    $this->storeEvidence($case, $evidence, $customer, $r, $stored);
                }

                return $case;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return response()->json(['id' => $case->id, 'code' => $case->code, 'status' => $case->status], 201);
    }

    public function claim(Request $r, int $case)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'priority' => 'sometimes|in:low,normal,high,urgent', 'due_at' => 'sometimes|nullable|date', 'assigned_to' => 'prohibited', 'user_id' => 'prohibited']);
        $this->cases->claim($this->find($r, $case), $data, $r->user());

        return $this->show($r, $case, app(CancellationEligibility::class));
    }

    public function update(Request $r, int $case)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'status' => ['sometimes', Rule::in(array_keys(CaseWorkflow::TRANSITIONS))], 'assigned_to' => 'sometimes|nullable|integer', 'transfer_reason' => 'sometimes|string|min:5|max:2000', 'department' => ['sometimes', Rule::in(['customer_service', 'china_warehouse', 'vietnam_warehouse', 'sales', 'accounting', 'operations'])], 'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])], 'result' => 'sometimes|nullable|string|max:10000', 'due_at' => 'sometimes|nullable|date']);
        $this->cases->update($this->find($r, $case), $data, $r->user());

        return $this->show($r, $case, app(CancellationEligibility::class));
    }

    public function message(Request $r, int $case)
    {
        $c = $this->find($r, $case);
        $customer = $this->customer($r);
        if (! $customer) {
            $this->cases->authorize($r->user(), $c);
        }
        $data = $r->validate(['body' => 'required|string|min:1|max:10000', 'internal' => 'sometimes|boolean', 'idempotency_key' => 'required|uuid', 'evidence_attachment_ids' => 'sometimes|array|max:5', 'evidence_attachment_ids.*' => 'integer|min:1|distinct']);
        abort_if($customer && ($data['internal'] ?? false), 403, 'Khách hàng không được tạo ghi chú nội bộ.');
        DB::transaction(function () use ($c, $data, $r, $customer) {
            $c = SupportCase::lockForUpdate()->findOrFail($c->id);
            abort_if(in_array($c->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
            $userId = $customer ? null : $r->user()->id;
            $accountId = $customer ? $r->user('customer')->id : null;
            $evidenceIds = $data['evidence_attachment_ids'] ?? [];
            abort_unless($c->attachments()->whereIn('id', $evidenceIds)->when(! ($data['internal'] ?? false), fn ($q) => $q->where('internal', false))->count() === count($evidenceIds), 422, 'Tệp phải thuộc hồ sơ và có phạm vi chia sẻ phù hợp với phản hồi.');
            $existing = CaseMessage::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless($existing->support_case_id === $c->id && $existing->user_id === $userId && $existing->customer_account_id === $accountId && $existing->body === $data['body'] && $existing->internal === (bool) ($data['internal'] ?? false), 409, 'Mã gửi tin nhắn đã được sử dụng.');
                abort_unless(($c->actions()->where('action', 'message_added')->where('data->message_id', $existing->id)->first()?->data['evidence_attachment_ids'] ?? []) === $evidenceIds, 409, 'Mã gửi phản hồi đã dùng với tài liệu khác.');

                return;
            }
            unset($data['evidence_attachment_ids']);
            $m = $c->messages()->create([...$data, 'user_id' => $userId, 'customer_account_id' => $accountId]);
            if ($customer && $c->status === 'waiting_customer') {
                $c->status = 'verifying';
            }
            $c->version++;
            $c->save();
            $this->cases->record($c, 'message_added', ['message_id' => $m->id, 'evidence_attachment_ids' => $evidenceIds], $userId, $accountId, $m->internal);
        });

        return response()->json(['ok' => true]);
    }

    public function linkedEvidence(Request $r, int $case, CaseEvidenceService $evidence)
    {
        $data = $r->validate(['related_id' => 'required|integer|min:1', 'attachment_id' => 'required|integer|min:1']);
        $attachment = $evidence->linkCase($this->find($r, $case), $data['related_id'], $data['attachment_id'], $r->user());

        return response()->json(['attachment' => $attachment->only(['id', 'name', 'mime', 'size', 'internal'])]);
    }

    public function upload(Request $r, int $case)
    {
        $c = $this->find($r, $case);
        $customer = $this->customer($r);
        if (! $customer) {
            $this->cases->authorize($r->user(), $c);
        }
        $data = $this->validatedEvidence($r, true);
        abort_if($customer && ($data['internal'] ?? false), 403);
        $stored = [];
        $attachmentIds = [];
        try {
            DB::transaction(function () use ($c, $customer, $r, $data, &$stored, &$attachmentIds) {
                $c = SupportCase::lockForUpdate()->findOrFail($c->id);
                $attachmentIds = $this->storeEvidence($c, $data, $customer, $r, $stored);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return response()->json(['ok' => true, 'attachments' => app(CaseEvidenceService::class)->present($c, $c->attachments()->whereIn('id', $attachmentIds)->get(), $this->customer($r))], 201);
    }

    public function assignedUpload(Request $r, int $work)
    {
        $record = app(SupportWorkAccess::class)->find($r->user(), $work, true);
        abort_unless($record->assigned_to === $r->user()->id, 403, 'Cần nhận công việc trước khi tải chứng cứ.');
        $r->merge(['internal' => true]);
        $data = $this->validatedEvidence($r, true);
        if ($record->department === 'accounting') {
            $data['evidence_category'] = 'payment';
        }
        $stored = [];
        try {
            $ids = DB::transaction(function () use ($record, $data, $r, &$stored) {
                $case = SupportCase::lockForUpdate()->findOrFail($record->support_case_id);
                $currentWork = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
                abort_unless($currentWork->assigned_to === $r->user()->id && $r->user()->status === 'active' && app(SupportWorkAccess::class)->canReceive($r->user(), $currentWork->department), 403, 'Công việc đã chuyển người xử lý.');
                abort_if(in_array($currentWork->status, ['completed', 'rejected'], true) || in_array($case->status, ['closed', 'resolved', 'rejected'], true), 422, 'Kết quả đã hoàn tất; cần công việc bổ sung.');
                $ids = $this->storeEvidence($case, $data, false, $r, $stored);
                foreach ($ids as $id) {
                    $this->cases->record($case, 'work_evidence_selected', ['work_id' => $record->id, 'attachment_id' => $id], $r->user()->id, null, true);
                }

                return $ids;
            });
        } catch (\Throwable $error) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return response()->json(['attachments' => app(CaseEvidenceService::class)->present($record->supportCase, $record->supportCase->attachments()->whereIn('id', $ids)->get())], 201);
    }

    public function reviewWorkResult(Request $r, int $case, SupportWorkHandoff $handoff)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'result_action_id' => 'required|integer|min:1', 'decision' => 'required|in:review,clarify', 'note' => 'required|string|min:5|max:3000', 'idempotency_key' => 'required|uuid']);
        $handoff->review($this->find($r, $case), $data, $r->user());

        return response()->json(['ok' => true]);
    }

    public function publishPlan(Request $r, int $case, SupportPublicPlan $plans)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'summary' => 'required|string|min:10|max:5000', 'requires_acceptance' => 'required|boolean', 'idempotency_key' => 'required|uuid', 'consignment_change' => 'sometimes|array', 'vas_change' => 'sometimes|array']);

        return response()->json(['plan' => $plans->publish($this->find($r, $case), $data, $r->user())]);
    }

    public function executeValueAddedChange(Request $r, int $case): array
    {
        $data = $r->validate(['plan_id' => 'required|integer|min:1']);
        return app(\App\Services\Support\ValueAddedChangePlan::class)->execute($this->find($r, $case), $r->user(), (int) $data['plan_id']);
    }

    public function executeConsignmentChange(Request $r, int $case): array
    {
        $data = $r->validate(['plan_id' => 'required|integer|min:1']);
        return app(\App\Services\Support\ConsignmentChangePlan::class)->execute($this->find($r, $case), $r->user(), (int) $data['plan_id']);
    }

    public function linkContext(Request $r, int $case)
    {
        $record = $this->find($r, $case);
        $this->cases->authorize($r->user(), $record);
        abort_unless(! CaseModuleService::incident($record) && app(CaseProcedureService::class)->canAct($r->user(), 'customer_service'), 403);
        $data = $r->validate(['version' => 'required|integer|min:1', 'idempotency_key' => 'required|uuid', 'order_id' => 'nullable|integer|min:1', 'request_context' => 'present|array:order_item_id,payment_voucher_id,tracking_id,previous_case_id', 'request_context.*' => 'nullable|integer|min:1']);
        DB::transaction(function () use ($record, $data, $r) {
            $case = SupportCase::lockForUpdate()->findOrFail($record->id);
            $hash = hash('sha256', json_encode(collect($data)->except('version')->all()));
            if ($event = $case->actions()->where('action', 'context_linked')->where('data->idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($event->user_id === $r->user()->id && $event->data['request_hash'] === $hash, 409);

                return;
            }
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi.');
            abort_if(in_array($case->status, ['closed', 'resolved', 'rejected'], true) || $case->refunds()->exists() || CaseResolution::where('support_case_id', $case->id)->exists(), 422, 'Không đổi nguồn khi hồ sơ đã có phương án hoặc khoản hoàn.');
            $orderId = $data['order_id'] ?? $case->order_id;
            abort_if($case->order_id && $orderId !== $case->order_id, 422, 'Không thay đơn nguồn đã liên kết.');
            $context = [...app(SupportCatalog::class)->context($case), ...array_filter($data['request_context'], fn ($value) => $value !== null)];
            app(SupportRequestContext::class)->validate(['type' => $case->type, 'category' => $case->category, 'order_id' => $orderId, 'request_context' => $context], $case->customer_id);
            $case->update(['order_id' => $orderId, 'version' => $case->version + 1]);
            $this->cases->record($case, 'context_linked', ['request_context' => $context, 'order_id' => $orderId, 'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash], $r->user()->id, null, true);
        });

        return response()->json(['ok' => true]);
    }

    public function requestInfo(Request $r, int $case)
    {
        $record = $this->find($r, $case);
        $this->cases->authorize($r->user(), $record);
        abort_unless(app(CaseProcedureService::class)->canAct($r->user(), 'customer_service'), 403, 'CSKH yêu cầu khách bổ sung thông tin.');
        $data = $r->validate(['version' => 'required|integer|min:1', 'body' => 'required|string|min:10|max:10000', 'idempotency_key' => 'required|uuid']);
        $r->merge(['internal' => false]);
        DB::transaction(function () use ($record, $r, $data) {
            $record = SupportCase::lockForUpdate()->findOrFail($record->id);
            if ($record->messages()->where('idempotency_key', $data['idempotency_key'])->exists()) {
                $this->message($r, $record->id);

                return;
            }
            abort_unless($record->version === $data['version'], 409, 'Hồ sơ đã thay đổi.');
            $this->message($r, $record->id);
            $this->cases->update($record->fresh(), ['version' => $record->fresh()->version, 'status' => 'waiting_customer'], $r->user());
        });

        return response()->json(['ok' => true]);
    }

    public function withdraw(Request $r, int $case, \App\Services\Support\SupportWithdrawal $withdrawal)
    {
        abort_unless($this->customer($r), 403);
        $data = $r->validate(['version' => 'required|integer|min:1', 'reason' => 'nullable|string|max:1000', 'idempotency_key' => 'required|uuid', 'customer_account_id' => 'prohibited', 'actor_user_id' => 'prohibited', 'status' => 'prohibited']);
        $withdrawal->withdraw($this->find($r, $case), $r->user('customer'), $data);
        return $this->show($r, $case, app(CancellationEligibility::class));
    }

    public function decidePlan(Request $r, int $case, SupportPublicPlan $plans)
    {
        abort_unless($this->customer($r), 403);
        $data = $r->validate(['plan_id' => 'required|integer|min:1', 'decision' => 'required|in:accept,reject', 'idempotency_key' => 'required|uuid']);

        return response()->json(['plan' => $plans->decide($this->find($r, $case), $data, $r->user('customer')->id)]);
    }

    public function reopen(Request $r, int $case)
    {
        $case = $this->find($r, $case);
        $this->cases->authorize($r->user(), $case, 'approve');
        $data = $r->validate(['version' => 'required|integer|min:1', 'reason' => 'required|string|min:10|max:3000', 'idempotency_key' => 'required|uuid']);
        DB::transaction(function () use ($case, $data, $r) {
            $case = SupportCase::lockForUpdate()->findOrFail($case->id);
            if ($event = $case->actions()->where('action', 'reopened')->where('data->idempotency_key', $data['idempotency_key'])->first()) {
                abort_unless($event->user_id === $r->user()->id && $event->data['reason'] === $data['reason'], 409);

                return;
            }
            abort_unless($case->version === $data['version'], 409, 'Hồ sơ đã thay đổi.');
            abort_unless(in_array($case->status, ['resolved', 'closed', 'rejected'], true), 422, 'Chỉ mở lại hồ sơ đã có kết quả.');
            $case->update(['status' => 'verifying', 'resolved_at' => null, 'version' => $case->version + 1]);
            $this->cases->record($case, 'reopened', ['reason' => $data['reason'], 'idempotency_key' => $data['idempotency_key']], $r->user()->id);
        });

        return response()->json(['ok' => true]);
    }

    private function validatedEvidence(Request $r, bool $required): array
    {
        $data = $r->validate(['files' => ($required ? 'required' : 'sometimes').'|array|min:1|max:5', 'files.*' => 'required|file|mimetypes:image/jpeg,image/png,image/webp,application/pdf|max:5120', 'internal' => 'sometimes|boolean', 'evidence_category' => 'sometimes|in:inspection,reconciliation,resolution,document,shop,transport,payment,other']);
        foreach ($data['files'] ?? [] as $file) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true), 422, 'Nội dung tệp không đúng định dạng ảnh hoặc PDF.');
            if (str_starts_with($mime, 'image/')) {
                abort_unless(@getimagesize($file->getRealPath()) !== false, 422, 'Ảnh không hợp lệ.');
            }
        }

        return $data;
    }

    private function storeEvidence(SupportCase $c, array $data, bool $customer, Request $r, array &$stored): array
    {
        abort_if(in_array($c->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
        $attachmentIds = [];
        foreach ($data['files'] as $file) {
            $name = mb_substr(basename($file->getClientOriginalName()), 0, 200);
            $hash = hash_file('sha256', $file->getRealPath());
            $existing = $c->attachments()->where('name', $name)->where('size', $file->getSize())->where('internal', (bool) ($data['internal'] ?? false))->get()->first(fn ($a) => Storage::disk('local')->exists($a->path) && hash_equals($hash, hash_file('sha256', Storage::disk('local')->path($a->path))));
            if ($existing) {
                $attachmentIds[] = $existing->id;

                continue;
            }
            abort_if($c->attachments()->count() >= 30, 422, 'Mỗi hồ sơ tối đa 30 tệp.');
            $path = $file->store('support-cases/'.$c->id, 'local');
            abort_unless($path, 500, 'Không thể lưu bằng chứng.');
            $stored[] = $path;
            $attachmentIds[] = $c->attachments()->create(['path' => $path, 'name' => mb_substr(basename($file->getClientOriginalName()), 0, 200), 'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'internal' => $data['internal'] ?? false, 'user_id' => $customer ? null : $r->user()->id, 'customer_account_id' => $customer ? $r->user('customer')->id : null])->id;
        }
        if (! $stored) {
            return $attachmentIds;
        }
        $c->version++;
        $c->save();
        $this->cases->record($c, 'evidence_added', ['count' => count($attachmentIds), 'attachment_ids' => $attachmentIds, 'category' => $data['evidence_category'] ?? 'other'], $customer ? null : $r->user()->id, $customer ? $r->user('customer')->id : null, (bool) ($data['internal'] ?? false));

        return $attachmentIds;
    }

    public function linkEvidence(Request $r, int $case, CaseEvidenceService $evidence)
    {
        $data = $r->validate(['source_id' => 'required|integer|min:1']);
        $file = $evidence->linkWarehouse($this->find($r, $case), $data['source_id'], $r->user());

        return response()->json(['attachment_id' => $file->id], 201);
    }

    public function download(Request $r, int $case, int $attachment)
    {
        $c = $this->find($r, $case);
        if (! $this->customer($r) && in_array($attachment, app(CaseEvidenceService::class)->financialIds($c))) {
            $this->permissions->authorize($r->user(), 'support_cases.refund.read');
        }
        $file = $c->attachments()->when($this->customer($r), fn ($q) => $q->where('internal', false))->findOrFail($attachment);
        abort_unless(Storage::disk('local')->exists($file->path), 404, 'Không tìm thấy tệp chứng cứ trong kho lưu trữ.');

        return Storage::disk('local')->download($file->path, $file->name, ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function financialAdjustments(Request $r, int $case): array
    {
        $record=$this->find($r,$case);$this->cases->authorize($r->user(),$record,'refund.read');
        $order=$record->order;
        $logistics = [];
        if ($order && \App\Services\Finance\FinancialSchema::installed()) {
            $vouchers = \App\Models\PaymentVoucher::where('customer_id', $record->customer_id)->whereNull('cancelled_at')->whereNotNull('financial_version')
                ->where(fn ($q) => $q->where('order_id', $order->id)->orWhereHas('packages', fn ($p) => $p->where('order_id', $order->id)))->orderBy('id')->get();
            foreach ($vouchers as $voucher) foreach (app(\App\Services\Finance\PaymentAllocationService::class)->components($voucher) as $key => $component) {
                if ((int) $component['order_id'] === (int) $order->id && ! in_array($component['component_type'], ['order_amount', 'purchase_fee'], true)) {
                    $logistics[] = ['voucher_id' => $voucher->id, 'voucher_code' => $voucher->voucher_code, 'component_key' => $key,
                        'component_type' => $component['component_type'], 'amount_vnd' => $component['amount_vnd'], 'description' => $component['description'] ?? $component['component_type']];
                }
            }
        }
        return ['installed'=>\App\Services\Finance\FinancialSchema::installed(),
            'documents'=>app(\App\Services\Finance\FinancialReadService::class)->caseDocuments($record),
            'order'=>$order?->only(['id','order_code','product_total_vnd','exchange_rate','financial_policy_version']),
            'items'=>$order?->items()->get(['id','product_name','quantity','subtotal_vnd']),
            'logistics_components' => $logistics,
            'position'=>$order ? app(\App\Services\Finance\FinancialReadService::class)->orderPosition($order):null];
    }

    public function financialAdjustmentPreview(Request $r, int $case): array
    {
        return app(\App\Services\Finance\FinancialAdjustmentService::class)->preview($this->find($r,$case),$r->all(),$r->user());
    }

    public function financialAdjustment(Request $r, int $case): array
    {
        $document=app(\App\Services\Finance\FinancialAdjustmentService::class)->propose($this->find($r,$case),$r->all(),$r->user());
        return ['adjustment'=>$document];
    }

    public function financialAdjustmentAction(Request $r, int $case, int $adjustment): array
    {
        abort_unless(\App\Services\Finance\FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        $record=$this->find($r,$case);
        $document=\App\Models\FinancialAdjustment::findOrFail($adjustment);
        $workflow = app(\App\Services\Support\WalletCancellationWorkflow::class);
        if ($r->input('action') === 'post' && $workflow->applies($record)) {
            return DB::transaction(function () use ($record, $document, $r, $workflow) {
                $posted = app(\App\Services\Finance\FinancialAdjustmentService::class)->act($record, $document, $r->all(), $r->user());
                $workflow->preparePostedRefunds($record->fresh(), $posted, $r->user());
                return ['adjustment' => $posted];
            }, 3);
        }
        return ['adjustment'=>app(\App\Services\Finance\FinancialAdjustmentService::class)->act($record,$document,$r->all(),$r->user())];
    }

    public function financialAdjustmentReversal(Request $r, int $case, int $adjustment): array
    {
        abort_unless(\App\Services\Finance\FinancialSchema::installed(),503,'Chưa cài cấu trúc điều chỉnh tài chính.');
        $record=$this->find($r,$case);$document=\App\Models\FinancialAdjustment::findOrFail($adjustment);
        return ['adjustment'=>app(\App\Services\Finance\FinancialAdjustmentService::class)->proposeReversal($record,$document,$r->all(),$r->user())];
    }

    public function refund(Request $r, int $case, CaseRefundService $refunds)
    {
        abort_unless(config('business.financial_writes_enabled'), 423, 'Chức năng ghi tài chính đang khóa.');
        $data = $r->validate(['source_type' => 'sometimes|in:receipt,wallet,compensation', 'settlement_method' => 'sometimes|in:wallet,manual', 'payment_transaction_id' => 'nullable|integer|min:1', 'source_ledger_id' => 'nullable|integer|min:1', 'resolution_id' => 'nullable|integer|min:1', 'amount_vnd' => 'required|integer|min:1|max:999999999999', 'deduction_vnd' => 'sometimes|integer|min:0|max:999999999999', 'reason' => 'required|string|min:10|max:4000', 'evidence_attachment_id' => 'nullable|integer|min:1', 'idempotency_key' => 'required|uuid']);
        // Old clients keep manual semantics; the current form explicitly defaults to wallet.
        $data += $r->validate(['financial_adjustment_id'=>'nullable|integer|min:1']);
        $data += ['settlement_method' => 'manual'];
        $refunds->propose($this->find($r, $case), $data, $r->user());

        return response()->json(['ok' => true], 201);
    }

    public function refundAction(Request $r, int $case, int $refund, CaseRefundService $refunds)
    {
        abort_unless(config('business.financial_writes_enabled'), 423, 'Chức năng ghi tài chính đang khóa.');
        $data = $r->validate(['action' => 'required|in:review,approve,execute,reconcile,reject,request_reversal,approve_reversal,reverse', 'note' => 'required|string|min:10|max:4000', 'receipt_attachment_id' => 'nullable|integer', 'payment_reference' => 'nullable|string|max:150', 'reviewed_eligible_vnd' => 'nullable|integer|min:1|max:999999999999', 'basis_attachment_id' => 'nullable|integer']);
        $data+=$r->validate(['idempotency_key'=>'sometimes|uuid']);
        $walletCase = $this->find($r, $case);
        if (app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($walletCase)) {
            $data += $r->validate(['version' => 'required|integer|min:1', 'idempotency_key' => 'required|uuid']);
            return response()->json(app(\App\Services\Support\WalletCancellationWorkflow::class)->advanceRefund($walletCase, $refund, $data, $r->user()));
        }
        DB::transaction(function()use($r,$case,$refund,$data,$refunds){
            $record=$this->cases->lockFinancialContext($this->find($r,$case));if($data['action']==='execute'){$this->cases->authorize($r->user(),$record,'refund.execute');app(\App\Services\Support\SupportApproval::class)->assertFinancialExecution($record);}$refunds->advance($record,$refund,$data,$r->user());
            app(\App\Services\Support\SupportApproval::class)->sync($record->fresh(),$r->user());
        });

        return response()->json(['ok' => true]);
    }

    public function work(Request $r, int $case, CaseHandlingService $handling, ?int $work = null)
    {
        $data = $r->validate([
            'idempotency_key' => ($work ? 'sometimes' : 'required').'|uuid', 'version' => ($work ? 'required' : 'sometimes').'|integer|min:1',
            'kind' => ($work ? 'sometimes' : 'required').'|in:customer_verification,shop_verification,warehouse_verification,partner_claim,reshipment,return,exchange,damage,missing_items,missing_package,financial_verification,source_update',
            'title' => ($work ? 'sometimes' : 'required').'|string|min:5|max:255', 'department' => ($work ? 'sometimes' : 'required').'|in:customer_service,china_warehouse,vietnam_warehouse,sales,accounting,operations',
            'assigned_to' => 'nullable|integer|min:1', 'required' => 'sometimes|boolean', 'priority' => 'sometimes|in:low,normal,high,urgent',
            'transfer_reason' => 'sometimes|string|min:5|max:2000', 'assignment_mode' => 'sometimes|in:owner,queue,person', 'status' => 'sometimes|in:pending,verifying,waiting_shop,waiting_partner,waiting_information,accepted,rejected,reshipping,received,returned,completed',
            'external_party' => 'nullable|string|max:255', 'external_reference' => 'nullable|string|max:255', 'due_at' => 'nullable|date',
            'result' => 'nullable|string|max:10000', 'evidence_attachment_id' => 'nullable|integer|min:1',
            'details' => 'nullable|array:procedure_step,expected_quantity,received_quantity,missing_quantity,damaged_quantity,order_item_id,sku,claim_amount_vnd,accepted_amount_vnd,tracking_number,reason',
            'details.procedure_step' => 'nullable|string|max:60',
            'details.expected_quantity' => 'nullable|integer|min:0', 'details.received_quantity' => 'nullable|integer|min:0', 'details.missing_quantity' => 'nullable|integer|min:0', 'details.damaged_quantity' => 'nullable|integer|min:0',
            'details.order_item_id' => 'nullable|integer|min:1', 'details.sku' => 'nullable|string|max:255', 'details.claim_amount_vnd' => 'nullable|integer|min:0|max:999999999999', 'details.accepted_amount_vnd' => 'nullable|integer|min:0|max:999999999999',
            'details.tracking_number' => 'nullable|string|max:255', 'details.reason' => 'nullable|string|max:4000',
        ]);
        $handling->work($this->find($r, $case), $data, $r->user(), $work);

        return response()->json(['ok' => true]);
    }

    public function resolution(Request $r, int $case, CaseHandlingService $handling)
    {
        if ($r->input('action') === 'draft') {
            $data = $r->validate([
                'draft_version' => 'required|integer|min:0', 'idempotency_key' => 'required|uuid',
                'values' => 'required|array:root_cause,responsible_party,plan,findings,compensation_limit_vnd,evidence_attachment_id,handling_direction',
                'values.root_cause' => 'nullable|string|max:80', 'values.responsible_party' => 'nullable|string|max:80',
                'values.plan' => 'nullable|string|max:80', 'values.handling_direction' => 'nullable|string|max:80',
                'values.findings' => 'nullable|string|max:10000', 'values.compensation_limit_vnd' => 'nullable|integer|min:0|max:999999999999',
                'values.evidence_attachment_id' => 'nullable|integer|min:1', 'actor_user_id' => 'prohibited',
            ]);
            return response()->json(['draft' => app(\App\Services\Support\SupportProposal::class)->draft($this->find($r, $case), $r->user(), $data)]);
        }
        $approval = $r->input('action') === 'approve';
        if ($approval && app(\App\Services\Support\WalletCancellationWorkflow::class)->applies($this->find($r, $case))) $r->validate(['source_checked' => 'accepted']);
        $data = $r->validate([
            'idempotency_key' => 'sometimes|uuid', 'actor_user_id' => 'prohibited', 'handling_direction'=>'sometimes|in:cancel,cancel_refund,refund_full,refund_partial,return,exchange,reship,compensate,source_update,investigate,explain,reject_claim,continue_delivery', 'action' => 'required|in:propose,approve', 'version' => 'required|integer|min:0',
            'root_cause' => ($approval ? 'sometimes' : 'required').'|in:unknown,shop_shortage,cn_inspection,packing,transport_loss,wrong_receipt,damage,customer_request,shop_cancel_accepted,shop_cancel_rejected',
            'responsible_party' => ($approval ? 'sometimes' : 'required').'|in:unknown,shop,china_warehouse,carrier,vietnam_warehouse,domestic_delivery,customer,viettrung',
            'plan' => ($approval ? 'sometimes' : 'required').'|in:investigate,cancel,reship,exchange,return,refund,compensate,reject_claim,continue_delivery,explain,source_update',
            'findings' => ($approval ? 'sometimes' : 'required').'|string|min:10|max:10000',
            'decision_note'=>'sometimes|string|min:10|max:4000',
            'compensation_limit_vnd' => ($approval ? 'sometimes' : 'required').'|integer|min:0|max:999999999999',
            'evidence_attachment_id' => ($approval ? 'sometimes' : 'required').'|integer|min:1',
        ], ['findings.required' => 'Vui lòng nhập kết quả xác minh và căn cứ.', 'findings.min' => 'Kết quả xác minh cần ít nhất 10 ký tự.', 'evidence_attachment_id.required' => 'Vui lòng chọn chứng cứ cho phương án xử lý.']);
        $record = $this->find($r, $case);
        $workflow = app(\App\Services\Support\WalletCancellationWorkflow::class);
        if ($approval && $workflow->applies($record)) {
            DB::transaction(function () use ($workflow, $handling, $record, $data, $r) {
                $locked = $this->cases->lockFinancialContext($record);
                $workflow->assertReceiptsUnchanged($locked);
                $handling->resolution($locked, $data, $r->user());
                $workflow->approvePendingAdjustments($locked->fresh(), $r->user(), $data['decision_note'] ?? $locked->description);
            }, 3);
        } else {
            $handling->resolution($record, $data, $r->user());
        }

        return response()->json(['ok' => true]);
    }

    public function cancel(Request $r, int $case)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'result' => 'required|string|min:10|max:4000']);
        $this->cases->cancelOrder($this->find($r, $case), $r->user(), $data['version'], $data['result']);

        return response()->json(['ok' => true]);
    }

    public function eligibility(Request $r, int $order, CancellationEligibility $eligibility)
    {
        $this->query($r);
        $order = Order::where('customer_id', $r->user('customer')->customer_id)->findOrFail($order);

        return response()->json($eligibility->inspect($order));
    }

    public function warehouse(Request $r, WarehouseCaseService $warehouse)
    {
        $data = $r->validate(['case_scope' => 'nullable|in:all,mine,unassigned,resolved', 'type' => 'required|in:cn_warehouse,vn_warehouse', 'package_id' => 'required|integer|min:1']);
        $this->permissions->authorize($r->user(), 'support_cases.'.$data['type'].'.read');
        $this->permissions->authorize($r->user(), 'support_cases.update');
        $case = $warehouse->sync($data['type'], $data['package_id']);
        abort_unless($case, 422, 'Kiện nguồn chưa có sự cố cần tạo hồ sơ.');

        return response()->json(['id' => $case->id]);
    }

    public function readNotification(Request $r, int $notification)
    {
        DB::table('case_staff_notifications')->where('id', $notification)->where('user_id', $r->user()->id)->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function options(Request $r)
    {
        $this->query($r);
        $data = $r->validate(['kind' => 'required|in:order,customer,cn_package,vn_package,vn_receipt', 'q' => 'nullable|string|max:100']);
        $customer = $this->customer($r);
        if ($data['kind'] === 'vn_receipt') {
            abort_if($customer, 403);
            $this->permissions->authorize($r->user(), 'support_cases.vn_warehouse.read');
            $rows = VnBatchReceipt::whereIn('status', ['mismatched', 'confirmed'])->where('total_missing_packages', '>', 0)->where('batch_code', 'like', '%'.($data['q'] ?? '').'%')->latest('id')->limit(50)->get()->map(fn ($receipt) => ['id' => $receipt->id, 'label' => $receipt->batch_code.' · Phiếu #'.$receipt->id.' · Thiếu '.$receipt->total_missing_packages.' kiện']);
        } elseif (in_array($data['kind'], ['cn_package', 'vn_package'], true)) {
            abort_if($customer, 403);
            $cn = $data['kind'] === 'cn_package';
            $this->permissions->authorize($r->user(), 'support_cases.'.($cn ? 'cn_warehouse' : 'vn_warehouse').'.read');
            $column = $cn ? 'tracking_number' : 'tracking_number_snapshot';
            $rows = ($cn ? CnPackage::query() : VnPackage::query())->where($column, 'like', '%'.($data['q'] ?? '').'%')->latest('id')->limit(50)->get()->map(fn ($p) => ['id' => $p->id, 'label' => $p->$column.' · Kiện #'.$p->id]);
        } elseif ($data['kind'] === 'customer') {
            abort_if($customer, 403);
            $this->permissions->authorize($r->user(), 'customers.read');
            $rows = Customer::query()->where(fn ($q) => $q->where('code', 'like', '%'.($data['q'] ?? '').'%')->orWhere('name', 'like', '%'.($data['q'] ?? '').'%'))->latest('id')->limit(50)->get(['id', 'code', 'name'])->map(fn ($c) => $c->only(['id', 'code', 'name']));
        } else {
            if (! $customer) {
                $this->permissions->authorize($r->user(), 'orders.read');
            }
            $rows = Order::query()->when($customer, fn ($q) => $q->where('customer_id', $r->user('customer')->customer_id))->where('order_code', 'like', '%'.($data['q'] ?? '').'%')->latest('id')->limit(50)->get(['id', 'order_code']);
        }

        return response()->json(['data' => $rows])->header('Cache-Control', 'no-store');
    }

    public function requestOptions(Request $r)
    {
        $this->query($r);
        $data = $r->validate(['order_id' => 'nullable|integer|min:1', 'customer_id' => 'nullable|integer|min:1']);
        $customer = $this->customer($r);
        if (empty($data['order_id'])) {
            if (! $customer) {
                $this->permissions->authorize($r->user(), 'customers.read');
            }
            $owner = $customer ? $r->user('customer')->customer_id : ($data['customer_id'] ?? 0);
            Customer::findOrFail($owner);

            return response()->json(app(SupportRequestContext::class)->customerOptions($owner, $customer || $this->permissions->allows($r->user(), 'support_cases.refund.read')))->header('Cache-Control', 'no-store');
        }
        if (! $customer) {
            $this->permissions->authorize($r->user(), 'orders.read');
        }
        $order = Order::query()->when($customer, fn ($q) => $q->where('customer_id', $r->user('customer')->customer_id))->findOrFail($data['order_id']);

        return response()->json(app(SupportRequestContext::class)->options($order, $customer || $this->permissions->allows($r->user(), 'support_cases.refund.read')))->header('Cache-Control', 'no-store');
    }

    public function syncSource(Request $r, int $case, WarehouseCaseService $warehouse)
    {
        $c = $this->find($r, $case);
        $this->cases->authorize($r->user(), $c);
        if ($c->vn_batch_receipt_id) {
            $warehouse->syncReceipt($c->vn_batch_receipt_id);
        } elseif ($c->vn_package_id) {
            $warehouse->sync('vn_warehouse', $c->vn_package_id);
        } elseif ($c->cn_package_id) {
            $warehouse->sync('cn_warehouse', $c->cn_package_id);
        }

        return response()->json(['ok' => true]);
    }
}
