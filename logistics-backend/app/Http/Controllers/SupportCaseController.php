<?php

namespace App\Http\Controllers;

use App\Models\CaseMessage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Support\CancellationEligibility;
use App\Services\Support\CaseRefundService;
use App\Services\Support\CaseWorkflow;
use App\Services\Support\SupportCaseService;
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
            return $q->where('customer_id', $r->user('customer')->customer_id);
        }
        $this->permissions->authorize($r->user(), 'support_cases.read');

        return $this->cases->scope($q, $r->user());
    }

    private function find(Request $r, int $case): SupportCase
    {
        return $this->query($r)->findOrFail($case);
    }

    public function index(Request $r)
    {
        $data = $r->validate(['type' => ['nullable', Rule::in([...CaseWorkflow::TYPES, 'warehouse'])], 'status' => ['nullable', Rule::in(array_keys(CaseWorkflow::TRANSITIONS))], 'q' => 'nullable|string|max:100', 'department' => 'nullable|string|max:40', 'page' => 'nullable|integer|min:1']);
        $base = $this->query($r);
        $stats = ['open' => (clone $base)->where('status', 'open')->count(), 'verifying' => (clone $base)->whereIn('status', ['assigned', 'verifying', 'in_progress', 'waiting_customer'])->count(), 'pending_approval' => (clone $base)->where('status', 'pending_approval')->count(), 'overdue' => (clone $base)->whereNotIn('status', ['resolved', 'closed', 'rejected'])->where('due_at', '<', now())->count()];
        if (($data['type'] ?? null) === 'warehouse') {
            $base->whereIn('type', ['cn_warehouse', 'vn_warehouse']);
            unset($data['type']);
        }
        foreach (['type', 'status', 'department'] as $key) {
            if (! empty($data[$key])) {
                $base->where($key, $data[$key]);
            }
        }
        if (! empty($data['q'])) {
            $base->where(function ($q) use ($data) {
                $search = '%'.$data['q'].'%';
                $q->where('code', 'like', $search)->orWhere('title', 'like', $search)->orWhereHas('order', fn ($o) => $o->where('order_code', 'like', $search));
                if (! $this->customer(request())) {
                    $q->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $search));
                }
            });
        }
        $page = $base->with(['customer', 'order', 'assignee'])->latest('updated_at')->latest('id')->paginate(20);
        $orders = $this->customer($r) || $this->permissions->allows($r->user(), 'orders.read') ? Order::query()->when($this->customer($r), fn ($q) => $q->where('customer_id', $r->user('customer')->customer_id))->latest('id')->limit(100)->get(['id', 'order_code']) : [];
        $customers = ! $this->customer($r) && $this->permissions->allows($r->user(), 'customers.read') ? Customer::latest('id')->limit(100)->get(['id', 'code', 'name'])->map(fn ($c) => $c->only(['id', 'code', 'name'])) : [];
        $notifications = $this->customer($r) || ! Schema::hasTable('case_staff_notifications') ? [] : DB::table('case_staff_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->whereIn('support_case_id', $this->query($r)->select('id'))->latest('id')->limit(20)->get(['id', 'support_case_id', 'created_at']);
        $notifications = collect($notifications)->map(fn ($n) => ['id' => $n->id, 'support_case_id' => $n->support_case_id, 'created_at' => CarbonImmutable::parse($n->created_at, 'UTC')->toISOString()]);

        return response()->json(['data' => $page->map(fn ($c) => $this->summary($c, $this->customer($r))), 'meta' => ['total' => $page->total(), 'last_page' => $page->lastPage(), 'current_page' => $page->currentPage()], 'stats' => $stats, 'orders' => $orders, 'customers' => $customers, 'notifications' => $notifications, 'permissions' => $this->customer($r) ? [] : $this->allowed($r->user())])->header('Cache-Control', 'no-store');
    }

    private function allowed(User $user): array
    {
        return array_values(array_filter(['read', 'update', 'assign', 'approve', 'refund.propose', 'refund.review', 'refund.approve', 'refund.execute', 'refund.reconcile', 'refund.reject', ...array_map(fn ($type) => $type.'.read', CaseWorkflow::TYPES)], fn ($p) => $this->permissions->allows($user, 'support_cases.'.$p)));
    }

    private function summary(SupportCase $c, bool $customer): array
    {
        $result = $c->only(['id', 'code', 'type', 'category', 'title', 'status', 'priority', 'created_at', 'updated_at', 'resolved_at', 'due_at', 'version']);
        $result['order'] = $c->order?->only(['id', 'order_code', 'status']);
        if (! $customer) {
            $result += ['customer' => $c->customer?->only(['id', 'name']), 'assignee' => $c->assignee?->only(['id', 'name']), 'department' => $c->department];
        }

        return $result;
    }

    public function show(Request $r, int $case, CancellationEligibility $cancellation)
    {
        $c = $this->find($r, $case)->load(['order', 'customer', 'assignee']);
        $customer = $this->customer($r);
        $result = $this->summary($c, $customer) + $c->only(['description', 'result']);
        $result['order_snapshot'] = $c->actions()->where('action', 'created')->oldest('id')->first()?->data['order_snapshot'] ?? null;
        $result['messages'] = $c->messages()->when($customer, fn ($q) => $q->where('internal', false))->with('author')->orderBy('id')->get()->map(fn ($m) => $m->only(['id', 'body', 'internal', 'created_at']) + ['author' => $m->customer_account_id ? 'Khách hàng' : ($customer ? 'Nhân viên hỗ trợ' : $m->author?->name)]);
        $result['attachments'] = $c->attachments()->when($customer, fn ($q) => $q->where('internal', false))->orderBy('id')->get(['id', 'name', 'mime', 'size', 'internal', 'created_at']);
        $result['actions'] = $c->actions()->when($customer, fn ($q) => $q->where('internal', false))->with('author')->orderBy('id')->get()->map(fn ($a) => $a->only(['id', 'action', 'data', 'created_at']) + ['author' => $a->customer_account_id ? 'Khách hàng' : ($a->user_id ? ($customer ? 'Nhân viên hỗ trợ' : $a->author?->name) : 'Hệ thống')]);
        $result['refunds'] = $c->refunds()->orderBy('id')->get()->map(fn ($f) => $customer ? $f->only(['id', 'amount_vnd', 'status', 'executed_at']) : $f->toArray());
        if (! $customer) {
            $result['transitions'] = CaseWorkflow::next($c->type, $c->status);
            $result['assignees'] = User::with('role')->where('status', 'active')->get()->filter(fn ($u) => $this->permissions->allows($u, 'support_cases.'.$c->type.'.read') && $this->permissions->allows($u, 'support_cases.update'))->map(fn ($u) => $u->only(['id', 'name', 'department']))->values();
            $result['cn_package'] = $c->cnPackage?->only(['id', 'tracking_number', 'status', 'note', 'weight']);
            $result['vn_package'] = $c->vnPackage?->load(['inspectedItems'])->only(['id', 'cn_batch_id', 'tracking_number_snapshot', 'inspection_status', 'physical_condition', 'item_inspection_status', 'error_resolution_status', 'exception_reason', 'actual_weight', 'cn_weight_snapshot', 'resolution_result', 'inspectedItems']);
            $result['vn_receipt'] = $c->vnBatchReceipt?->only(['id', 'cn_batch_id', 'status', 'total_expected_packages', 'total_received_packages', 'total_missing_packages']);
            $result['transactions'] = $c->customer_id && $this->permissions->allows($r->user(), 'support_cases.refund.propose') ? PaymentTransaction::where('status', 'confirmed')->whereHas('voucher', fn ($q) => $q->where('customer_id', $c->customer_id)->when($c->order_id, fn ($q) => $q->where('order_id', $c->order_id)))->get(['id', 'transaction_code', 'amount', 'payment_method'])->map(fn ($t) => app(CaseRefundService::class)->budget($t)) : [];
        }
        $result['cancellation'] = $c->order ? $cancellation->inspect($c->order) : null;

        return response()->json(['case' => $result])->header('Cache-Control', 'no-store');
    }

    public function store(Request $r)
    {
        $this->query($r);
        $customer = $this->customer($r);
        $data = $r->validate(['idempotency_key' => 'required|uuid', 'type' => ['required', Rule::in($customer ? ['support', 'cancel', 'refund'] : CaseWorkflow::TYPES)], 'category' => 'required|string|max:80', 'title' => 'required|string|min:5|max:255', 'description' => 'required|string|min:10|max:10000', 'order_id' => 'nullable|integer|min:1']);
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

    public function update(Request $r, int $case)
    {
        $data = $r->validate(['version' => 'required|integer|min:1', 'status' => ['sometimes', Rule::in(array_keys(CaseWorkflow::TRANSITIONS))], 'assigned_to' => 'sometimes|nullable|integer', 'department' => ['sometimes', Rule::in(['customer_service', 'china_warehouse', 'vietnam_warehouse', 'sales', 'accounting'])], 'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])], 'result' => 'sometimes|nullable|string|max:10000', 'due_at' => 'sometimes|nullable|date']);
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
        $data = $r->validate(['body' => 'required|string|min:1|max:10000', 'internal' => 'sometimes|boolean', 'idempotency_key' => 'required|uuid']);
        abort_if($customer && ($data['internal'] ?? false), 403, 'Khách hàng không được tạo ghi chú nội bộ.');
        DB::transaction(function () use ($c, $data, $r, $customer) {
            $c = SupportCase::lockForUpdate()->findOrFail($c->id);
            abort_if(in_array($c->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
            $userId = $customer ? null : $r->user()->id;
            $accountId = $customer ? $r->user('customer')->id : null;
            $existing = CaseMessage::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless($existing->support_case_id === $c->id && $existing->user_id === $userId && $existing->customer_account_id === $accountId && $existing->body === $data['body'] && $existing->internal === (bool) ($data['internal'] ?? false), 409, 'Mã gửi tin nhắn đã được sử dụng.');

                return;
            }
            $m = $c->messages()->create([...$data, 'user_id' => $userId, 'customer_account_id' => $accountId]);
            if ($customer && $c->status === 'waiting_customer') {
                $c->status = 'verifying';
            }
            $c->version++;
            $c->save();
            $this->cases->record($c, 'message_added', ['message_id' => $m->id], $userId, $accountId, $m->internal);
        });

        return response()->json(['ok' => true]);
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
        try {
            DB::transaction(function () use ($c, $customer, $r, $data, &$stored) {
                $c = SupportCase::lockForUpdate()->findOrFail($c->id);
                $this->storeEvidence($c, $data, $customer, $r, $stored);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return response()->json(['ok' => true], 201);
    }

    private function validatedEvidence(Request $r, bool $required): array
    {
        $data = $r->validate(['files' => ($required ? 'required' : 'sometimes').'|array|min:1|max:5', 'files.*' => 'required|file|mimetypes:image/jpeg,image/png,image/webp,application/pdf|max:5120', 'internal' => 'sometimes|boolean']);
        foreach ($data['files'] ?? [] as $file) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true), 422, 'Nội dung tệp không đúng định dạng ảnh hoặc PDF.');
            if (str_starts_with($mime, 'image/')) {
                abort_unless(@getimagesize($file->getRealPath()) !== false, 422, 'Ảnh không hợp lệ.');
            }
        }

        return $data;
    }

    private function storeEvidence(SupportCase $c, array $data, bool $customer, Request $r, array &$stored): void
    {
        abort_if(in_array($c->status, CaseWorkflow::TERMINAL, true), 422, 'Hồ sơ đã kết thúc.');
        abort_if($c->attachments()->count() + count($data['files']) > 30, 422, 'Mỗi hồ sơ tối đa 30 tệp.');
        foreach ($data['files'] as $file) {
            $path = $file->store('support-cases/'.$c->id, 'local');
            abort_unless($path, 500, 'Không thể lưu bằng chứng.');
            $stored[] = $path;
            $c->attachments()->create(['path' => $path, 'name' => mb_substr(basename($file->getClientOriginalName()), 0, 200), 'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'internal' => $data['internal'] ?? false, 'user_id' => $customer ? null : $r->user()->id, 'customer_account_id' => $customer ? $r->user('customer')->id : null]);
        }
        $c->version++;
        $c->save();
        $this->cases->record($c, 'evidence_added', ['count' => count($stored)], $customer ? null : $r->user()->id, $customer ? $r->user('customer')->id : null, (bool) ($data['internal'] ?? false));
    }

    public function download(Request $r, int $case, int $attachment)
    {
        $c = $this->find($r, $case);
        $file = $c->attachments()->when($this->customer($r), fn ($q) => $q->where('internal', false))->findOrFail($attachment);

        return Storage::disk('local')->download($file->path, $file->name, ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function refund(Request $r, int $case, CaseRefundService $refunds)
    {
        abort_unless(config('business.financial_writes_enabled'), 423, 'Chức năng ghi tài chính đang khóa.');
        $data = $r->validate(['payment_transaction_id' => 'required|integer', 'amount_vnd' => 'required|integer|min:1|max:999999999999', 'deduction_vnd' => 'sometimes|integer|min:0|max:999999999999', 'reason' => 'required|string|min:10|max:4000', 'idempotency_key' => 'required|uuid']);
        $refunds->propose($this->find($r, $case), $data, $r->user());

        return response()->json(['ok' => true], 201);
    }

    public function refundAction(Request $r, int $case, int $refund, CaseRefundService $refunds)
    {
        abort_unless(config('business.financial_writes_enabled'), 423, 'Chức năng ghi tài chính đang khóa.');
        $data = $r->validate(['action' => 'required|in:review,approve,execute,reconcile,reject', 'note' => 'required|string|min:10|max:4000', 'receipt_attachment_id' => 'nullable|integer', 'payment_reference' => 'nullable|string|max:150', 'reviewed_eligible_vnd' => 'nullable|integer|min:1|max:999999999999', 'basis_attachment_id' => 'nullable|integer']);
        $refunds->advance($this->find($r, $case), $refund, $data, $r->user());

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
        $data = $r->validate(['type' => 'required|in:cn_warehouse,vn_warehouse', 'package_id' => 'required|integer|min:1']);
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
        $data = $r->validate(['kind' => 'required|in:order,customer', 'q' => 'nullable|string|max:100']);
        $customer = $this->customer($r);
        if ($data['kind'] === 'customer') {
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
