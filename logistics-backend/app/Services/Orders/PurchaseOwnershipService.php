<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPurchaseAssignment;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PurchaseOwnershipService
{
    /** Receive responsibility only; deposit setup remains a separate transaction. */
    public function confirmReceipt(Order $order, User $actor, string $key): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless(\Illuminate\Support\Str::isUuid($key), 422, 'Mã tiếp nhận không hợp lệ.');
        return DB::transaction(function () use ($order, $actor, $key) {
            Customer::lockForUpdate()->findOrFail($order->customer_id);
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            abort_unless($locked->customer_id === $order->customer_id, 409, 'Khách hàng của đơn đã thay đổi.');
            app(PermissionService::class)->authorize($actor, 'orders.update');
            abort_unless($this->eligible($actor), 403, 'Cần quyền tiếp nhận Mua hàng hoặc Super Admin.');
            $prior = AuditLog::where('entity_type', 'Order')->where('entity_id', $locked->id)
                ->where('action', 'order_confirmed')->where('after_data->intake_key', $key)->first();
            if ($prior) {
                abort_unless($prior->user_id === $actor->id, 409, 'Mã tiếp nhận đã được sử dụng.');
                return $this->describe($locked);
            }
            abort_unless($locked->status === 'pending', 409, 'Đơn không còn chờ tiếp nhận. Vui lòng tải lại.');
            $before = $locked->only(['status', 'approved_by', 'approved_at', 'created_by', 'account_manager_id']);
            $this->receiveForConfirmation($locked, $actor, $locked->status);
            if (! $locked->approved_at) {
                $locked->forceFill(['approved_by' => $actor->id, 'approved_at' => now()])->save();
                AuditLog::create(['user_id' => $actor->id, 'action' => 'order_confirmed', 'entity_type' => 'Order', 'entity_id' => $locked->id,
                    'before_data' => $before, 'after_data' => [...$locked->only(['order_code', 'status', 'approved_by', 'approved_at']),
                        'origin' => 'order_intake', 'intake_key' => $key], 'created_at' => now()]);
            }
            return $this->describe($locked);
        }, 3);
    }

    public function eligible(?User $user): bool
    {
        return $user && $user->status === 'active'
            && (app(PermissionService::class)->isSuperAdmin($user) || $user->department === 'sales')
            && app(PermissionService::class)->allows($user, 'orders.update');
    }

    /** Caller already holds Customer -> Order locks inside the confirmation transaction. */
    public function receiveForConfirmation(Order $order, User $actor, string $nextStatus): void
    {
        abort_if($order->service_order_kind === 'consignment', 422, 'Đơn ký gửi không có nghiệp vụ tiếp nhận mua hàng.');
        if (DB::transactionLevel() === 0) throw new \LogicException('Confirmation requires an order transaction.');
        app(PermissionService::class)->authorize($actor, 'orders.update');
        abort_unless($this->eligible($actor), 403, 'Chỉ nhân viên Mua hàng đủ quyền hoặc Super Admin được xác nhận và tiếp nhận đơn.');
        abort_unless(Schema::hasTable('order_purchase_assignments'), 503, 'Chưa triển khai phân công mua hàng; không thể ghi nhận tiếp nhận.');
        $a = OrderPurchaseAssignment::lockForUpdate()->find($order->id);
        abort_if($a && $a->owner_id !== $actor->id, 409, 'Đơn đã có người mua phụ trách khác. Cần chuyển giao có lý do trước khi xác nhận.');
        if ($a?->accepted_at) return;
        $before = $a?->attributesToArray();
        if (! $a) {
            $a = new OrderPurchaseAssignment(['order_id' => $order->id, 'owner_id' => $actor->id, 'assigned_by' => $actor->id, 'assigned_at' => now(), 'version' => 0]);
        }
        $a->accepted_at = now();
        $a->started_at = $a->started_at ?? now();
        $a->version++;
        $a->save();
        AuditLog::create(['user_id' => $actor->id, 'action' => 'purchase_owner_accept', 'entity_type' => 'OrderPurchaseAssignment', 'entity_id' => $order->id,
            'before_data' => $before, 'after_data' => [...$a->attributesToArray(), 'origin' => 'order_confirmation', 'order_code' => $order->order_code, 'status_before' => $order->status, 'status_after' => $nextStatus], 'created_at' => now()]);
    }

    public function assignment(Order $order): ?OrderPurchaseAssignment
    {
        return Schema::hasTable('order_purchase_assignments') ? OrderPurchaseAssignment::with('owner')->find($order->id) : null;
    }

    public function describe(Order $order): array
    {
        $a = $this->assignment($order);

        $history = AuditLog::where('entity_type', 'OrderPurchaseAssignment')->where('entity_id', $order->id)->orderBy('id')->get(['id', 'action', 'user_id', 'before_data', 'after_data', 'created_at']);
        $ids = $history->flatMap(fn ($e) => [$e->user_id, $e->before_data['owner_id'] ?? null, $e->after_data['owner_id'] ?? null])->filter()->unique();
        $names = User::whereIn('id', $ids)->pluck('name', 'id');
        $receipt = $a?->accepted_at ? $history->last(fn ($e) => $e->action === 'purchase_owner_accept' && ($e->after_data['owner_id'] ?? null) === $a->owner_id && $e->created_at->gte($a->assigned_at)) : null;
        return ['order_id' => $order->id, 'version' => $a?->version ?? 0, 'state' => ! $a ? 'unassigned' : (! $a->accepted_at ? 'assigned' : ($a->started_at ? 'working' : 'accepted')),
            'owner' => $a?->owner?->only(['id', 'name', 'status']), 'available' => $a ? $this->eligible($a->owner) : false,
            'accepted_by' => $receipt ? ['id' => $receipt->user_id, 'name' => $names->get($receipt->user_id)] : null,
            'confirmed_by' => $order->approver?->only(['id', 'name']), 'confirmed_at' => $order->approved_at?->toISOString(),
            'assigned_at' => $a?->assigned_at?->toISOString(), 'accepted_at' => $a?->accepted_at?->toISOString(), 'started_at' => $a?->started_at?->toISOString(),
            'history' => $history->map(fn ($e) => [...$e->toArray(), 'actor_name' => $names->get($e->user_id), 'from_name' => $names->get($e->before_data['owner_id'] ?? null), 'to_name' => $names->get($e->after_data['owner_id'] ?? null)])];
    }

    public function change(Order $order, array $data, User $actor): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        app(PermissionService::class)->authorize($actor, 'orders.read');
        abort_unless(Schema::hasTable('order_purchase_assignments'), 503, 'Chưa triển khai migration phân công mua hàng.');

        return DB::transaction(function () use ($order, $data, $actor) {
            Customer::lockForUpdate()->findOrFail($order->customer_id);
            $order = Order::lockForUpdate()->findOrFail($order->id);
            abort_if(in_array($order->status, ['cancelled', 'completed', 'delivered'], true), 422, 'Đơn đã kết thúc.');
            $a = OrderPurchaseAssignment::lockForUpdate()->find($order->id);
            $hash = hash('sha256', json_encode(collect($data)->except('version')->all()));
            $prior = AuditLog::where('entity_type', 'OrderPurchaseAssignment')->where('entity_id', $order->id)->where('after_data->idempotency_key', $data['idempotency_key'])->first();
            if ($prior) {
                abort_unless($prior->user_id === $actor->id && $prior->after_data['request_hash'] === $hash, 409, 'Mã thao tác đã dùng cho nội dung khác.');

                return $this->describe($order);
            }
            abort_unless(($a?->version ?? 0) === $data['version'], 409, 'Phân công đã thay đổi, vui lòng tải lại.');
            $before = $a?->attributesToArray();
            if ($data['action'] === 'assign') {
                app(PermissionService::class)->authorize($actor, 'orders.purchase.assign');
                $owner = User::with('role')->findOrFail($data['owner_id']);
                abort_unless($this->eligible($owner), 422, 'Người nhận phải đang hoạt động, thuộc Mua hàng và có quyền xử lý đơn.');
                abort_if($a && $a->owner_id === $owner->id, 422, 'Người này đang phụ trách đơn.');
                abort_unless(trim($data['reason'] ?? '') !== '', 422, 'Cần lý do phân công hoặc chuyển giao.');
                $a = OrderPurchaseAssignment::updateOrCreate(['order_id' => $order->id], ['owner_id' => $owner->id, 'assigned_by' => $actor->id, 'assigned_at' => now(), 'accepted_at' => null, 'started_at' => $a?->started_at, 'version' => ($a?->version ?? 0) + 1]);
            } else {
                abort_unless($a && $a->owner_id === $actor->id && $this->eligible($actor), 403, 'Chỉ người mua đang phụ trách và đủ quyền mới tiếp nhận đơn.');
                abort_if($a->accepted_at, 409, 'Đơn đã được tiếp nhận.');
                $a->update(['accepted_at' => now(), 'started_at' => $a->started_at ?? now(), 'version' => $a->version + 1]);
            }
            AuditLog::create(['user_id' => $actor->id, 'action' => 'purchase_owner_'.$data['action'], 'entity_type' => 'OrderPurchaseAssignment', 'entity_id' => $order->id, 'before_data' => $before, 'after_data' => [...$a->attributesToArray(), 'reason' => $data['reason'] ?? null, 'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash], 'created_at' => now()]);

            return $this->describe($order);
        }, 3);
    }

    /** Invoked inside the existing order lock; never infer ownership from shop creators. */
    public function assertCanPurchase(Order $order, User $actor): void
    {
        app(\App\Services\Support\WalletCancellationWorkflow::class)->assertPurchaseAllowed($order);
        abort_if($order->service_order_kind === 'consignment', 422, 'Không thực hiện mua hàng cho đơn ký gửi.');
        if (! Schema::hasTable('order_purchase_assignments')) {
            return;
        } // Compatibility during additive rollout and isolated legacy-schema tests.
        $a = $this->assignment($order);
        if (! $a) {
            abort_unless(app(PermissionService::class)->allows($actor, 'orders.purchase.assign'), 422, 'Đơn cũ chưa có người mua phụ trách: cần phân công có kiểm tra trước khi mua.');

            return; // A privileged operator may reconcile legacy records; no silent backfill.
        }
        abort_unless(($a->owner_id === $actor->id && $this->eligible($actor)) || app(PermissionService::class)->allows($actor, 'orders.purchase.assign'), 403, 'Đơn do một người mua khác phụ trách; cần chuyển giao có lý do hoặc người điều phối xử lý.');
        abort_unless($a->accepted_at || app(PermissionService::class)->allows($actor, 'orders.purchase.assign'), 422, 'Cần nhận xử lý đơn mua trước khi ghi nhận mua hàng.');
    }
}
