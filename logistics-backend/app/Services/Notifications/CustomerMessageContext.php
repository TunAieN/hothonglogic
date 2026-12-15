<?php

namespace App\Services\Notifications;

use App\Models as M;
use App\Services\Auth\PermissionService;
use App\Services\Lookups\LookupCatalog;
use App\Services\Orders\PurchaseOwnershipService;
use App\Services\Support\CaseWorkflow;
use App\Services\Support\SupportCaseService;
use App\Services\Support\SupportWorkAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** Notification-only access. Never changes the native business query or customer pool. */
final class CustomerMessageContext
{
    public function __construct(private PermissionService $permissions) {}

    public function customers(M\User $actor): Builder
    {
        return M\Customer::query()->when(! $this->permissions->allows($actor, 'customer_notifications.customers_all'),
            fn ($q) => $q->whereHas('orders', fn ($o) => $o->where(fn ($w) => $w->where('account_manager_id', $actor->id)->orWhere('created_by', $actor->id))));
    }

    /** A SQL scope is also used for own-message history, with no broad customer grant. */
    public function query(M\User $actor, string $kind): Builder
    {
        $spec = LookupCatalog::all()[$kind] ?? null;
        abort_unless($spec && in_array($kind, ['customers', 'orders', 'purchases', 'cn_tracking', 'vn_tracking', 'cn_packages', 'vn_packages', 'vouchers', 'tasks', 'slips', 'support'], true), 422, 'Ngữ cảnh chưa được hỗ trợ.');
        $this->permissions->authorize($actor, $spec[3]);
        $query = $spec[2]::query();
        if ($this->permissions->isSuperAdmin($actor)) {
            return $query;
        }

        return match ($kind) {
            'customers' => $this->customers($actor),
            'orders' => $this->orders($query, $actor),
            'purchases', 'cn_tracking' => $query->whereHas('order', fn ($q) => $this->orders($q, $actor)),
            // Native staff package reads are global unless a CN warehouse map restricts them.
            // An explicit empty assignment denies all; absence follows the native global read.
            'cn_packages' => $this->china($query, $actor),
            // Native VietnamWarehouseResolver::packages and PaymentVoucherResolver::show
            // have permission-wide read scopes. Neither has a per-staff owner assignment.
            'vn_packages', 'vouchers' => $query,
            'tasks' => $query->where('delivery_staff_id', $actor->id),
            'slips' => $query->whereHas('task', fn ($q) => $q->where('delivery_staff_id', $actor->id))
                ->where(fn ($q) => $q->whereNull('delivery_staff_id')->orWhere('delivery_staff_id', $actor->id)),
            'vn_tracking' => $query->whereHas('deliveryRequest.shippingTask', fn ($q) => $q->where('delivery_staff_id', $actor->id)),
            'support' => $this->support($query, $actor),
        };
    }

    private function orders(Builder $query, M\User $actor): Builder
    {
        return $query->where(function ($q) use ($actor) {
            // Preserve the existing standalone customer grant, without expanding it.
            $q->whereIn('customer_id', $this->customers($actor)->select('id'));
            if (Schema::hasTable('order_purchase_assignments') && app(PurchaseOwnershipService::class)->eligible($actor)) {
                $q->orWhereHas('purchaseAssignment', fn ($a) => $a->where('owner_id', $actor->id));
            }
        });
    }

    private function china(Builder $query, M\User $actor): Builder
    {
        $assignments = config('cn_warehouse.batch_warehouse_assignments', []);

        return array_key_exists($actor->id, $assignments) ? $query->whereIn('warehouse_id', $assignments[$actor->id]) : $query;
    }

    private function support(Builder $query, M\User $actor): Builder
    {
        $work = app(SupportWorkAccess::class);
        $query->where(fn ($read) => $read->whereIn('type', array_values(array_filter(CaseWorkflow::TYPES,
            fn ($type) => $this->permissions->allows($actor, 'support_cases.'.$type.'.read'))))
            ->orWhereIn('id', $work->query($actor)->select('support_case_id')));
        if ($work->canManageAll($actor)) {
            return $query;
        }

        return $query->where(fn ($q) => $q->where('assigned_to', $actor->id)
            ->orWhereIn('id', $work->query($actor, 'mine')->select('support_case_id')));
    }

    public function resolve(M\User $actor, string $kind, int $id, bool $lock = false): array
    {
        $query = $this->query($actor, $kind);
        $row = ($lock ? $query->lockForUpdate() : $query)->find($id);
        // Do not reveal whether an ID exists outside the authorized scope.
        abort_unless($row, 403, 'Đối tượng ngoài phạm vi nghiệp vụ được cấp.');
        if ($kind === 'support') {
            app(SupportCaseService::class)->authorize($actor, $row, 'read');
        }
        $proof = ['kind' => $kind, 'id' => $id, 'principal' => $this->principal($actor)];
        $take = function ($query) use ($lock, &$proof): ?Model {
            $model = ($lock ? $query->lockForUpdate() : $query)->first();
            if ($model) {
                $proof['relations'][] = [$model->getTable(), $model->getKey(), $model->only(['order_id', 'customer_id', 'warehouse_id', 'vn_warehouse_id', 'owner_id', 'assigned_at', 'version', 'assigned_to', 'department', 'delivery_staff_id', 'shipping_task_id', 'delivery_request_id', 'cn_package_id', 'cn_batch_id', 'vn_batch_receipt_id', 'account_manager_id', 'created_by'])];
            }

            return $model;
        };
        $take($row->newQuery()->whereKey($id));
        $order = null;
        $ids = [];
        switch ($kind) {
            case 'customers': $ids = [$id];
                break;
            case 'orders': $order = $row;
                $ids = [$row->customer_id];
                break;
            case 'purchases':
            case 'cn_tracking':
            case 'cn_packages':
                $order = $take($row->order());
                $ids = [$order?->customer_id];
                break;
            case 'vn_packages':
                $package = $take($row->cnPackage());
                $take($row->receipt());
                $order = $package ? $take($package->order()) : null;
                $ids = [$order?->customer_id];
                break;
            case 'vouchers':
            case 'support':
            case 'slips':
                $ids = [$row->customer_id];
                if ($kind === 'slips') {
                    $take($row->task());
                }
                if ($kind === 'support') {
                    $works = app(SupportWorkAccess::class)->query($actor, 'mine')->where('support_case_id', $id)->orderBy('id');
                    $proof['work'] = ($lock ? $works->lockForUpdate() : $works)->get()->map(fn ($w) => $w->only(['id', 'assigned_to', 'department', 'version']))->all();
                }
                break;
            case 'tasks':
                $orders = $row->orders()->orderBy('orders.id');
                $orders = ($lock ? $orders->lockForUpdate() : $orders)->get();
                $ids = $orders->pluck('customer_id')->all();
                $proof['task_orders'] = $orders->map(fn ($o) => $o->only(['id', 'customer_id']))->all();
                break;
            case 'vn_tracking':
                $delivery = $take($row->deliveryRequest());
                if ($delivery) {
                    $take($delivery->shippingTask());
                }
                $order = $delivery ? $take($delivery->order()) : null;
                $ids = [$delivery?->customer_id];
                break;
        }
        if ($order && Schema::hasTable('order_purchase_assignments')) {
            $take(M\OrderPurchaseAssignment::whereKey($order->id));
        }
        if ($kind === 'cn_packages') {
            $map = config('cn_warehouse.batch_warehouse_assignments', []);
            $proof['warehouse_scope'] = $map[$actor->id] ?? 'native_global_read';
        }
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
        sort($ids);
        abort_unless($ids, 422, 'Đối tượng chưa có quan hệ khách hàng xác minh được.');
        $proof['customers'] = $ids;

        return ['row' => $row, 'customer_ids' => $ids, 'proof' => hash('sha256', json_encode($proof, JSON_THROW_ON_ERROR))];
    }

    public function principal(M\User $actor): string
    {
        $permissions = $actor->role?->permissions ?? [];
        sort($permissions);

        return hash('sha256', json_encode([$actor->id, $actor->status, $actor->department, $actor->role_id, $actor->role?->key, $permissions], JSON_THROW_ON_ERROR));
    }

    public function historyIds(M\User $actor, string $kind): Builder
    {
        $query = $this->query($actor, $kind);
        $table = $query->getModel()->getTable();
        $customer = 'customer_notifications.customer_id';
        $related = fn ($q) => $q->whereColumn('customer_id', $customer);
        $order = fn ($q) => $q->whereColumn('orders.customer_id', $customer)->whereColumn('orders.id', 'customer_notifications.order_id');
        match ($kind) {
            'customers' => $query->whereColumn($table.'.id', $customer),
            'orders' => $query->whereColumn($table.'.customer_id', $customer)->whereColumn($table.'.id', 'customer_notifications.order_id'),
            'vouchers' => $query->whereColumn($table.'.customer_id', $customer)->whereColumn($table.'.id', 'customer_notifications.payment_voucher_id'),
            'support', 'slips' => $query->whereColumn($table.'.customer_id', $customer),
            'purchases', 'cn_tracking', 'cn_packages' => $query->whereHas('order', $order),
            'vn_packages' => $query->whereHas('cnPackage.order', $order),
            'tasks' => $query->whereHas('orders', $related),
            'vn_tracking' => $query->whereHas('deliveryRequest', fn ($q) => $related($q)->where(fn ($link) => $link->whereNull('customer_notifications.order_id')->orWhereColumn('order_id', 'customer_notifications.order_id'))),
        };

        return $query->select($table.'.id');
    }
}
