<?php

namespace App\Services\Shipping;

use App\Models\{AuditLog, ShippingTask, User, VnPackage};
use App\Services\Auth\PermissionService;
use App\Services\Payments\CustomerNotificationService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\{Auth, Crypt, DB};
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PickupPass
{
    // Append-only stream. The shipping task is always locked before reading the latest event.
    private function state(ShippingTask $task): array
    {
        $event = AuditLog::where('entity_type', 'PickupPass')->where('entity_id', $task->id)
            ->latest('id')->lockForUpdate()->first();
        if (!$event) return [];
        $state = json_decode(Crypt::decryptString($event->after_data['sealed']), true, flags: JSON_THROW_ON_ERROR);
        abort_unless($state['task'] === $task->id, 409);
        return $state;
    }

    private function record(ShippingTask $task, array $state, string $action, ?int $actor = null): void
    {
        AuditLog::create(['entity_type'=>'PickupPass', 'entity_id'=>$task->id, 'user_id'=>$actor,
            'action'=>'pickup_'.$action, 'created_at'=>now(), 'after_data'=>[
                'warehouse_id'=>$task->vn_warehouse_id, 'customer_id'=>$state['customer'],
                'sealed'=>Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR)),
            ]]);
    }

    public function cancel(ShippingTask $task): void
    {
        $state = $this->state($task);
        if ($state) $this->record($task, ['task'=>$task->id,'customer'=>$state['customer'],'cancelled'=>true], 'invalidated', Auth::id());
    }

    private function issue(ShippingTask $task, array $creation, array $state, $vouchers): array
    {
        $first = !$state;
        if ($first) {
            $state = ['task'=>$task->id, 'customer'=>(int)$creation['customer_id'], 'warehouse'=>(int)$task->vn_warehouse_id,
                'failures'=>0, 'locked'=>0, 'used'=>[]];
            foreach ($vouchers as $voucher) {
                $case = $voucher->collectionAuthorization;
                if ($case && $case->getRawOriginal('pickup_code') !== null) $case->update(['pickup_code'=>null]);
            }
            app(CustomerNotificationService::class)->create([
                'idempotency_key'=>'pickup-ready-'.$task->id, 'customer_id'=>$state['customer'],
                'order_id'=>$task->orders()->firstOrFail()->id, 'type'=>'pickup_ready',
                'title'=>'Hàng đã sẵn sàng nhận tại kho',
                'body'=>'Nhiệm vụ '.$task->task_code.' đã chuẩn bị xong. Mở chi tiết đơn hàng để xem mã nhận hàng.',
                'metadata'=>['task_id'=>$task->id],
            ]);
        }
        do {
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $tag = hash_hmac('sha256', $task->id.':'.$code, config('app.key'));
        } while (in_array($tag, $state['used'], true));
        $state['used'][] = $tag;
        $state['code'] = $code;
        $state['issued'] = now()->timestamp;
        $state['expires'] = $state['issued'] + 86400;
        unset($state['proof']);
        $this->record($task, $state, $first ? 'issued' : 'reissued');
        return $state;
    }

    // Called inside the ready transition, or explicitly for a pre-existing ready task.
    public function seed(int $id): void
    {
        DB::transaction(function () use ($id) {
            [$task,$creation,$vouchers,$state] = $this->context($id);
            if (!$state) $this->issue($task,$creation,[],$vouchers);
        });
    }

    private function context(int $id, ?int $owner = null, ?int $order = null): array
    {
        $task = ShippingTask::whereKey($id)->lockForUpdate()->firstOrFail();
        $creation = app(ShippingTaskService::class)->taskCreationRecord($task);
        if ($owner !== null) {
            abort_unless($owner > 0 && (int)($creation['customer_id'] ?? 0) === $owner
                && $task->orders()->where('orders.id',$order)->where('orders.customer_id',$owner)->exists(),403);
        }
        $vouchers = app(PickupDispatch::class)->lockedVouchers($task,$creation,PickupDispatch::READY);
        $state = $this->state($task);
        abort_if($state && (!empty($state['cancelled']) || $state['customer'] !== (int)$creation['customer_id']
            || $state['warehouse'] !== (int)$task->vn_warehouse_id),409);
        return [$task,$creation,$vouchers,$state];
    }

    public function customer(int $owner, int $order, ?int $renew = null): array
    {
        $ids = ShippingTask::where('status',PickupDispatch::READY)->where('delivery_method',PickupDispatch::METHOD)
            ->whereHas('orders',fn($q)=>$q->where('orders.id',$order)->where('orders.customer_id',$owner))->pluck('id');
        abort_if($renew !== null && !$ids->containsStrict($renew),403);
        $cards = [];
        foreach ($ids as $id) {
            try {
                $cards[] = DB::transaction(function () use ($id,$owner,$order,$renew) {
                    [$task,$creation,$vouchers,$state] = $this->context($id,$owner,$order);
                    $now = now()->timestamp;
                    $expires = $state['proof']['until'] ?? $state['expires'] ?? 0;
                    if ($renew === $id && $expires <= $now) {
                        abort_if($now < ($state['issued'] ?? 0)+300,429);
                        $state = $this->issue($task,$creation,$state,$vouchers);
                        $expires = $state['expires'];
                    }
                    return ['id'=>$id, 'warehouse'=>$task->warehouse->name,'address'=>$task->warehouse->address,
                        'packages'=>VnPackage::whereKey($creation['vn_package_ids'])->pluck('tracking_number_snapshot'),
                        'remaining'=>(int)$vouchers->sum('remaining_amount'), 'expires'=>$expires,
                        'consumed'=>isset($state['proof']), 'now'=>$now,
                        'code'=>$expires > $now ? ($state['code'] ?? null) : null];
                });
            } catch (HttpException $e) {
                if ($id === $renew || $e->getStatusCode() !== 409) throw $e;
            }
        }
        return $cards;
    }

    public function verify($_, array $args): array
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $code = $args['code'] ?? null;
        abort_if($code !== null && !preg_match('/^[0-9]{6}$/D',$code),422);
        return DB::transaction(function () use ($code,$args) {
            $task = ShippingTask::whereKey((int)$args['task'])->lockForUpdate()->firstOrFail();
            $actor = User::with('role')->whereKey(Auth::id())->lockForUpdate()->first();
            abort_unless($actor && $actor->status === 'active' && (int)$task->delivery_staff_id === $actor->id
                && (int)$task->vn_warehouse_id === (int)$args['warehouse'],403);
            foreach (['shipping_tasks.read','shipping_tasks.update'] as $permission)
                app(PermissionService::class)->authorize($actor,$permission);
            // A polling tab may still be open when the handover commits.
            if ($task->delivery_method===PickupDispatch::METHOD && $task->status==='completed' && $code===null)
                return ['status'=>'used','seconds'=>0];
            [$task,,$vouchers,$state] = $this->context($task->id);
            $now = now()->timestamp;
            $result = fn($status,$until=0)=>['status'=>$status,'seconds'=>max(0,$until-$now)];
            if (!$state) return $result('missing');
            $paid = $vouchers->every(fn($v)=>$v->status === 'paid' && (int)$v->remaining_amount === 0
                && !app(ShippingTaskService::class)->bankReview($v));
            $fingerprint = hash('sha256',json_encode([$task->getAttributes(),$task->exportSlip->getAttributes(),
                $task->taskOrders()->orderBy('id')->get(),$task->deliveryRequests()->orderBy('id')->get(),
                VnPackage::whereKey($task->exportSlip->items->pluck('vn_package_id'))->orderBy('id')->get()->map->getAttributes(),
                $vouchers->map(fn($v)=>[$v->getAttributes(),$v->collectionAuthorization?->getAttributes(),
                    $v->transactions()->orderBy('id')->get()->map->getAttributes()])],JSON_THROW_ON_ERROR));
            if (isset($state['proof'])) {
                $proof = $state['proof'];
                if (!$paid || $proof['fingerprint'] !== $fingerprint) {
                    if ($proof['until'] > $now) {
                        $state['proof']['until'] = $now;
                        $this->record($task,$state,'invalidated',$actor->id);
                    }
                    return $result('expired');
                }
                if ($proof['until'] <= $now) return $result('expired');
                return $result($code === null && $proof['actor'] === $actor->id ? 'verified' : 'used',$proof['until']);
            }
            if (!$paid) return $result('unpaid');
            if ($state['locked'] > $now) return $result('locked',$state['locked']);
            if ($state['expires'] <= $now) return $result('expired');
            if ($code === null) return $result('ready',$state['expires']);
            if (!hash_equals($state['code'],$code)) {
                $locked = ++$state['failures'] >= 5;
                if ($locked) {
                    $state['locked'] = $now + 900;
                    $state['failures'] = 0;
                }
                $this->record($task,$state,$locked ? 'locked' : 'failed',$actor->id);
                return $result($locked ? 'locked' : 'wrong',$state['locked']);
            }
            unset($state['code']);
            $state['proof'] = ['actor'=>$actor->id,'until'=>$now+1800,'fingerprint'=>$fingerprint];
            $this->record($task,$state,'verified',$actor->id);
            return $result('verified',$now+1800);
        },3);
    }
}
