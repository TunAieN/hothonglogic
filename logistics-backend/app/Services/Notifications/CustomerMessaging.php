<?php

namespace App\Services\Notifications;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\CustomerNotificationTemplate;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Lookups\LookupCatalog;
use App\Services\Payments\CustomerNotificationService;
use App\Support\BusinessWriteGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CustomerMessaging
{
    public function __construct(private PermissionService $permissions, private CustomerMessageContext $contexts) {}

    private function allow(User $actor, string $permission): void
    {
        $this->permissions->authorize($actor, 'customer_notifications.'.$permission);
    }

    public function customers(User $actor): Builder
    {
        return $this->contexts->customers($actor);
    }

    private function recipient(User $actor, int $id): Customer
    {
        return $this->customers($actor)->findOrFail($id);
    }

    public function catalog(User $actor): array
    {
        $this->allow($actor, 'send');
        $types = [];
        foreach (NotificationCatalog::TYPES as $key => [$label, $permission]) {
            if ($this->permissions->allows($actor, $permission) && $this->permissions->allows($actor, 'customer_notifications.send_'.$key)) {
                $types[] = ['key' => $key, 'label' => $label];
            }
        }
        $templates = NotificationCatalog::templates();
        if (Schema::hasTable('customer_notification_templates')) {
            foreach (CustomerNotificationTemplate::orderBy('id')->get() as $template) {
                $templates[] = ['id' => 'custom-'.$template->id, 'type' => $template->type, 'title' => $template->title, 'body' => $template->body];
            }
        }

        return ['types' => $types, 'templates' => array_values(array_filter($templates, fn ($t) => in_array($t['type'], array_column($types, 'key'), true)))];
    }

    public function saveTemplate(User $actor, array $input): array
    {
        $this->allow($actor, 'templates_manage');
        BusinessWriteGuard::assertEnabled('save_customer_notification_template');
        abort_unless(Schema::hasTable('customer_notification_templates'), 503, 'Chưa kích hoạt bảng mẫu thông báo.');
        $data = Validator::make($input, ['id' => ['nullable', 'integer', 'min:1'], 'type' => ['required', Rule::in(array_column($this->catalog($actor)['types'], 'key'))], 'title' => ['required', 'string', 'max:180'], 'body' => ['required', 'string', 'max:5000']])->validate();
        abort_if(preg_match('/<[^>]*>/us', $data['title'].' '.$data['body']), 422, 'Mẫu chỉ hỗ trợ văn bản.');

        return DB::transaction(function () use ($actor, $data) {
            $row = ! empty($data['id']) ? CustomerNotificationTemplate::lockForUpdate()->findOrFail($data['id']) : new CustomerNotificationTemplate(['created_by' => $actor->id]);
            $row->fill(array_intersect_key($data, array_flip(['type', 'title', 'body'])))->save();
            AuditLog::create(['user_id' => $actor->id, 'action' => 'save_customer_notification_template', 'entity_type' => 'CustomerNotificationTemplate', 'entity_id' => $row->id, 'after_data' => ['type' => $row->type], 'created_at' => now()]);

            return ['id' => 'custom-'.$row->id, 'type' => $row->type, 'title' => $row->title, 'body' => $row->body];
        });
    }

    public function audience(User $actor, array $filters): array
    {
        $this->allow($actor, 'send');
        $this->allow($actor, 'send_bulk');
        $this->permissions->authorize($actor, 'customers.read');
        $filters = Validator::make($filters, ['all' => ['nullable', 'boolean'], 'vip_tier_id' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', Rule::in(['active', 'inactive'])]])->validate();
        if (! empty($filters['all'])) {
            $this->allow($actor, 'send_all');
        } else {
            abort_unless(! empty($filters['vip_tier_id']) || ! empty($filters['status']), 422, 'Chọn tiêu chí nhóm khách hàng.');
        }
        $query = $this->customers($actor);
        foreach (['vip_tier_id', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        abort_if((clone $query)->count() > 500, 422, 'Tối đa 500 người nhận mỗi chiến dịch. Hãy thu hẹp tiêu chí.');

        return $query->orderBy('id')->get(['id', 'code', 'name'])->map(fn ($c) => $this->customerData($c))->all();
    }

    /** URL/selection is only a hint. Persisted relations determine recipients. */
    public function context(User $actor, string $kind, int $id, bool $lock = false): array
    {
        $this->allow($actor, 'send');
        $resolved = $this->contexts->resolve($actor, $kind, $id, $lock);
        $row = $resolved['row'];
        $ids = $resolved['customer_ids'];
        $spec = LookupCatalog::all()[$kind];
        $customers = Customer::whereIn('id', $ids)->get(['id', 'code', 'name']);
        abort_unless(count($ids) === $customers->count(), 403, 'Ngữ cảnh ngoài phạm vi khách hàng được cấp.');

        return ['kind' => $kind, 'id' => $id, 'code' => (string) $row->{$spec[5]}, 'customers' => $customers->map(fn ($c) => $this->customerData($c))->all(), 'proof' => $resolved['proof']];
    }

    private function customerData(Customer $customer): array
    {
        return ['id' => $customer->id, 'code' => $customer->code, 'name' => $customer->name];
    }

    public function search(User $actor, string $term): array
    {
        $this->allow($actor, 'send');
        $this->permissions->authorize($actor, 'customers.read');
        abort_unless(mb_strlen(trim($term)) >= 2 && mb_strlen($term) <= 100, 422, 'Nhập từ 2 đến 100 ký tự.');
        $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($term)).'%';

        return $this->customers($actor)->where(function ($q) use ($term) {
            foreach (['code', 'name', 'phone', 'email'] as $column) {
                $q->orWhereRaw($column." LIKE ? ESCAPE '!'", [$term]);
            }
        })->orderBy('id')->limit(20)->get(['id', 'code', 'name'])->map(fn ($c) => $this->customerData($c))->all();
    }

    private function validate(User $actor, array $input, bool $lock = false): array
    {
        $this->allow($actor, 'send');
        $data = Validator::make($input, [
            'customer_ids' => ['required', 'array', 'min:1', 'max:500'], 'customer_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'type' => ['required', Rule::in(array_column($this->catalog($actor)['types'], 'key'))],
            'title' => ['required', 'string', 'max:180'], 'body' => ['required', 'string', 'max:5000'],
            'priority' => ['required', Rule::in(['normal', 'important', 'urgent'])],
            'context_kind' => ['nullable', 'string', 'max:30'], 'context_id' => ['nullable', 'integer', 'min:1', 'required_with:context_kind'],
        ])->validate();
        if (count($data['customer_ids']) > 1) {
            $this->allow($actor, 'send_bulk');
            abort_if(! empty($data['context_kind']), 422, 'Gửi nhiều khách hàng không được đính kèm một đối tượng riêng.');
        }
        foreach (['title', 'body'] as $field) {
            $data[$field] = trim($data[$field]);
            $label = $field === 'title' ? 'tiêu đề' : 'nội dung';
            if ($data[$field] === '' || preg_match('/<[^>]*>/us', $data[$field])) {
                throw ValidationException::withMessages([$field => "Vui lòng nhập {$label} bằng văn bản thuần, không dùng thẻ HTML."]);
            }
            if (preg_match('/\{\{.*?\}\}|\[[A-Z_]{2,}\]/us', $data[$field])) {
                $requirement = str_contains($data[$field], '{{chi_tiet}}') ? 'thay {{chi_tiet}} bằng chi tiết thực tế' : 'điền đầy đủ các biến';
                throw ValidationException::withMessages([$field => "Vui lòng {$requirement} trong {$label} trước khi xem trước."]);
            }
        }
        if (in_array($data['type'], ['deposit', 'payment'], true)) {
            abort_unless(($data['context_kind'] ?? null) === 'vouchers', 422, 'Thông báo tài chính phải đính kèm phiếu thanh toán hợp lệ.');
            abort_if(preg_match('~https?://|www\.|\bQR\b|\bSTK\b|số tài khoản~iu', $data['body'].' '.$data['title']), 422, 'Chỉ hướng dẫn thanh toán qua phiếu chính thức, không nhập URL hoặc tài khoản thanh toán.');
        }
        $context = ! empty($data['context_kind']) ? $this->context($actor, $data['context_kind'], (int) $data['context_id'], $lock) : null;
        if ($context) {
            abort_unless(in_array((int) $data['customer_ids'][0], array_column($context['customers'], 'id'), true), 422, 'Đối tượng không thuộc khách hàng đã chọn.');
        }
        $query = $context ? Customer::query()->whereIn('id', array_column($context['customers'], 'id')) : $this->customers($actor);
        $customers = $query->whereIn('id', $data['customer_ids'])->get(['id', 'code', 'name'])->keyBy('id');
        abort_unless($customers->count() === count($data['customer_ids']), 403, 'Người nhận ngoài phạm vi khách hàng được cấp.');
        $data['recipients'] = array_map(fn ($id) => $this->customerData($customers->get($id)), $data['customer_ids']);
        $data['action_url'] = null;
        $data['order_id'] = null;
        $data['payment_voucher_id'] = null;
        if (! empty($data['context_kind'])) {
            if ($context['kind'] === 'orders') {
                $order = Order::findOrFail($context['id']);
                $data['order_id'] = $order->id;
                $data['action_url'] = '/tai-khoan/don-mua-ho/chi-tiet?id='.$order->id;
            } elseif ($context['kind'] === 'vouchers') {
                $data['payment_voucher_id'] = $context['id'];
                $data['action_url'] = '/tai-khoan/thanh-toan-don?voucher='.$context['id'];
            } elseif ($context['kind'] === 'support') {
                $data['action_url'] = '/tai-khoan/ho-tro?case='.$context['id'];
            } elseif (in_array($context['kind'], ['purchases', 'cn_tracking', 'cn_packages', 'vn_packages', 'vn_tracking'], true)) {
                $spec = LookupCatalog::all()[$context['kind']];
                $row = $spec[2]::findOrFail($context['id']);
                $order = match ($context['kind']) {
                    'vn_packages' => $row->cnPackage?->order,
                    'vn_tracking' => $row->deliveryRequest?->order,
                    default => $row->order,
                };
                if ($order && $order->customer_id === (int) $data['customer_ids'][0]) {
                    $data['order_id'] = $order->id;
                    $data['action_url'] = '/tai-khoan/don-mua-ho/chi-tiet?id='.$order->id;
                }
            }
            $data['context'] = $context;
        }

        return $data;
    }

    public function preview(User $actor, array $input): array
    {
        $data = $this->validate($actor, $input);

        return [...$data, 'token' => Crypt::encryptString(json_encode(['actor' => $actor->id, 'expires' => now()->addMinutes(15)->timestamp, 'input' => $input,
            'principal' => $this->contexts->principal($actor), 'context_proof' => $data['context']['proof'] ?? null], JSON_THROW_ON_ERROR))];
    }

    public function send(User $actor, string $token, string $key, int $offset = 0): array
    {
        $this->allow($actor, 'send');
        BusinessWriteGuard::assertEnabled('send_customer_notification');
        Validator::make(['key' => $key], ['key' => ['required', 'uuid']])->validate();
        try {
            $preview = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(422, 'Bản xem trước không hợp lệ.');
        }
        abort_unless($preview['actor'] === $actor->id && $preview['expires'] >= now()->timestamp, 422, 'Bản xem trước đã hết hạn. Vui lòng xem trước lại.');
        $data = $this->validate($actor, $preview['input']);
        $this->verifyPreviewAccess($actor, $data, $preview);
        abort_unless($offset >= 0 && $offset % 50 === 0 && $offset < count($data['customer_ids']), 422, 'Đợt gửi không hợp lệ.');
        $limiter = 'customer-messaging:'.$actor->id;
        abort_if(RateLimiter::tooManyAttempts($limiter, 20), 429, 'Đã đạt giới hạn gửi. Vui lòng thử lại sau một phút.');
        RateLimiter::hit($limiter, 60);
        $hash = hash('sha256', json_encode($preview['input'], JSON_THROW_ON_ERROR));
        $previous = CustomerNotification::where('idempotency_key', 'like', 'manual:'.$actor->id.':'.$key.':%')->first();
        abort_if($previous && ($previous->metadata['request_hash'] ?? null) !== $hash, 409, 'Mã gửi đã được dùng cho nội dung khác.');
        $results = [];
        foreach (array_slice($data['customer_ids'], $offset, 50) as $customerId) {
            try {
                $row = DB::transaction(function () use ($actor, $key, $hash, $data, $customerId, $preview) {
                    // Serialize retries and conflicting uses of a key by the same actor.
                    $freshActor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                    $freshActor->setRelation('role', Role::whereKey($freshActor->role_id)->lockForUpdate()->firstOrFail());
                    if (count($preview['input']['customer_ids']) > 1) {
                        $this->allow($freshActor, 'send_bulk');
                    }
                    $data = $this->validate($freshActor, array_replace($preview['input'], ['customer_ids' => [(int) $customerId]]), true);
                    $this->verifyPreviewAccess($freshActor, $data, $preview);
                    if (empty($data['context_kind'])) {
                        $this->recipient($freshActor, (int) $customerId);
                    }
                    if ($data['order_id']) {
                        $order = Order::whereKey($data['order_id'])->lockForUpdate()->firstOrFail();
                        abort_unless($order->customer_id === (int) $customerId, 422, 'Đơn hàng đã thay đổi khách hàng.');
                    }
                    $prefix = 'manual:'.$actor->id.':'.$key.':';
                    $previous = CustomerNotification::where('idempotency_key', 'like', $prefix.'%')->first();
                    abort_if($previous && ($previous->metadata['request_hash'] ?? null) !== $hash, 409, 'Mã gửi đã được dùng cho nội dung khác.');
                    $row = app(CustomerNotificationService::class)->create([
                        'customer_id' => $customerId, 'order_id' => $data['order_id'], 'payment_voucher_id' => $data['payment_voucher_id'],
                        'sent_by' => $actor->id, 'type' => $data['type'], 'title' => $data['title'], 'body' => $data['body'],
                        'action_url' => $data['action_url'], 'idempotency_key' => $prefix.$customerId,
                        'metadata' => ['source' => 'staff', 'priority' => $data['priority'], 'request_hash' => $hash,
                            'context_kind' => $data['context_kind'] ?? null, 'context_id' => $data['context_id'] ?? null],
                    ]);
                    if ($row->wasRecentlyCreated) {
                        AuditLog::create(['user_id' => $actor->id, 'action' => 'send_customer_notification', 'entity_type' => 'CustomerNotification', 'entity_id' => $row->id,
                            'after_data' => ['customer_id' => $customerId, 'notification_id' => $row->id], 'ip' => request()->ip(), 'user_agent' => request()->userAgent(), 'created_at' => now()]);
                    }

                    return $row;
                });
                $results[] = ['customer_id' => $customerId, 'id' => $row->id, 'status' => 'sent', 'error' => null];
            } catch (\Throwable $error) {
                report($error);
                try {
                    AuditLog::create(['user_id' => $actor->id, 'action' => 'customer_notification_failed', 'entity_type' => 'Customer', 'entity_id' => $customerId,
                        'after_data' => ['request_key' => $key, 'request_hash' => $hash, 'failure_code' => class_basename($error)], 'created_at' => now()]);
                } catch (\Throwable $auditError) {
                    report($auditError);
                }
                $results[] = ['customer_id' => $customerId, 'id' => null, 'status' => 'failed', 'error' => 'Chưa gửi được. Thử lại với cùng mã gửi để tránh trùng.'];
            }
        }

        return $results;
    }

    private function verifyPreviewAccess(User $actor, array $data, array $preview): void
    {
        abort_unless(($preview['principal'] ?? null) === $this->contexts->principal($actor), 422, 'Quyền đã thay đổi. Vui lòng xem trước lại.');
        abort_unless(($preview['context_proof'] ?? null) === ($data['context']['proof'] ?? null), 422, 'Phân công hoặc quan hệ đã thay đổi. Vui lòng xem trước lại.');
    }

    public function history(User $actor, array $filters): array
    {
        $this->allow($actor, 'read');
        $filters = Validator::make($filters, ['page' => ['nullable', 'integer', 'min:1', 'max:10000'], 'search' => ['nullable', 'string', 'max:100'], 'type' => ['nullable', 'string', 'max:60'],
            'source' => ['nullable', Rule::in(['staff', 'system'])], 'priority' => ['nullable', Rule::in(['normal', 'important', 'urgent'])], 'read' => ['nullable', Rule::in(['read', 'unread'])],
            'sender_id' => ['nullable', 'integer'], 'customer_id' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']])->validate();
        $q = CustomerNotification::query()->where(function ($scope) use ($actor) {
            $scope->whereIn('customer_id', $this->customers($actor)->select('id'));
            foreach (LookupCatalog::all() as $kind => $spec) {
                try {
                    $ids = $this->contexts->historyIds($actor, $kind);
                } catch (HttpException) {
                    continue;
                }
                // Only this sender's exact context records; never all records of its customers.
                $scope->orWhere(fn ($own) => $own->where('sent_by', $actor->id)->where('metadata->context_kind', $kind)->whereIn('metadata->context_id', $ids));
            }
        });
        if (! $this->permissions->allows($actor, 'customer_notifications.read_all')) {
            $q->where('sent_by', $actor->id);
        }
        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%';
            $q->where(fn ($w) => $w->whereRaw("title LIKE ? ESCAPE '!'", [$term])->orWhereHas('customer', fn ($c) => $c->whereRaw("code LIKE ? ESCAPE '!'", [$term])->orWhereRaw("name LIKE ? ESCAPE '!'", [$term])));
        }
        foreach (['type', 'sender_id', 'customer_id'] as $field) {
            if (! empty($filters[$field])) {
                $q->where($field === 'sender_id' ? 'sent_by' : $field, $filters[$field]);
            }
        }
        if (($filters['source'] ?? null) === 'staff') {
            $q->where(fn ($w) => $w->where('metadata->source', 'staff')->orWhere(fn ($r) => $r->where('type', 'deposit_reminder')->whereNotNull('sent_by')));
        }
        if (($filters['source'] ?? null) === 'system') {
            $q->where(fn ($w) => $w->whereNull('metadata->source')->orWhere('metadata->source', '!=', 'staff'))->where(fn ($w) => $w->where('type', '!=', 'deposit_reminder')->orWhereNull('sent_by'));
        }
        if (! empty($filters['priority'])) {
            $q->where(fn ($w) => $w->where('metadata->priority', $filters['priority'])->when($filters['priority'] === 'normal', fn ($r) => $r->orWhereNull('metadata->priority')));
        }
        if (! empty($filters['read'])) {
            $filters['read'] === 'read' ? $q->whereNotNull('read_at') : $q->whereNull('read_at');
        }
        foreach (['from' => '>=', 'to' => '<='] as $field => $op) {
            if (! empty($filters[$field])) {
                $q->whereDate('created_at', $op, $filters[$field]);
            }
        }
        $total = (clone $q)->count();
        $read = (clone $q)->whereNotNull('read_at')->count();
        $stats = ['total' => $total, 'sent' => (clone $q)->where('status', 'sent')->count(), 'read' => $read, 'unread' => $total - $read, 'failed' => (clone $q)->where('status', 'failed')->count()];
        $rows = $q->with(['customer:id,code,name', 'sender:id,name'])->latest('id')->paginate(20, ['*'], 'page', $filters['page'] ?? 1);

        return ['stats' => $stats, 'total' => $total, 'rows' => collect($rows->items())->map(fn ($r) => [
            'id' => $r->id, 'title' => $r->title, 'body' => $r->body, 'type' => $r->type, 'status' => $r->status, 'customer' => $r->customer ? $this->customerData($r->customer) : null,
            'sender' => $r->sender?->name ?? 'Hệ thống', 'source' => ($r->metadata['source'] ?? ($r->type === 'deposit_reminder' && $r->sent_by ? 'staff' : 'system')), 'priority' => $r->metadata['priority'] ?? 'normal',
            'sent_at' => $r->sent_at?->toIso8601String(), 'read_at' => $r->read_at?->toIso8601String(), 'action_url' => $r->action_url,
            'context_kind' => $r->metadata['context_kind'] ?? null, 'context_id' => $r->metadata['context_id'] ?? null,
        ])->all()];
    }
}
