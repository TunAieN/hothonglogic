<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\Order;
use App\Models\OrderTracking;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ConsignmentTracking
{
    public function register(Order $order, array $trackings, ?int $accountId, ?int $actorId, bool $pilot, bool $reuseArchived = false): void
    {
        $this->save($order, ['trackings' => $trackings, 'reason' => 'Khai báo vận đơn khi tạo đơn'], $accountId, $actorId,
            $pilot ? 'cancelled' : 'pending', reuseArchived: $reuseArchived);
    }

    public function replace(Order $order, array $input, ?int $accountId, ?int $actorId): array
    {
        return $this->save($order, $input, $accountId, $actorId);
    }

    public function editable(Order $order): bool
    {
        return $order->service_order_kind === 'consignment' && $order->status === 'waiting_cn_warehouse'
            && ! ConsignmentPilot::archived($order) && ! $order->cnPackages()->exists()
            && ! CnPackage::whereExists(fn ($query) => $query->selectRaw('1')->from('order_trackings')
                ->where('order_trackings.order_id', $order->id)
                ->whereRaw('UPPER(TRIM(order_trackings.tracking_number)) = UPPER(TRIM(cn_packages.tracking_number))'))->exists()
            && ! $order->paymentVouchers()->exists()
            && empty($order->consignmentDetail?->confirmed_scope_hash);
    }

    public function revision(Order $order): string
    {
        return hash('sha256', $order->orderTrackings()->orderBy('id')
            ->with(['trackingItems' => fn ($items) => $items->orderBy('id')])->get()->toJson());
    }

    public function replaceByStaff(int $orderId, array $input, int $actorId): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        return DB::transaction(function () use ($orderId, $input, $actorId) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            abort_unless($order->consignmentDetail, 404);
            ConsignmentAccess::staff($actorId, 'orders.update', (int) $order->consignmentDetail->cn_warehouse_id);
            abort_unless($this->editable($order), 409, 'Vận đơn đã khóa theo trạng thái tiếp nhận hoặc tài chính.');
            abort_unless(hash_equals($this->revision($order), $input['revision']), 409, 'Phân bổ đã thay đổi. Hãy tải lại trước khi lưu.');
            return $this->save($order, $input, null, $actorId, requireFullAllocation: true);
        }, 3);
    }

    private function save(Order $order, array $input, ?int $accountId, ?int $actorId, ?string $initialStatus = null,
        bool $requireFullAllocation = false, bool $reuseArchived = false): array
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make($input, ['trackings' => 'present|array|max:100', 'trackings.*.id' => 'nullable|integer|distinct',
            'trackings.*.tracking_number' => 'required|string|max:100|distinct', 'trackings.*.carrier' => 'nullable|string|max:100',
            'trackings.*.items' => 'required|array|min:1', 'trackings.*.items.*.order_item_id' => 'required|integer',
            'trackings.*.items.*.quantity' => 'required|integer|min:1|max:100000', 'reason' => 'required|string|min:5|max:2000'])->validate();
        return DB::transaction(function () use ($order, $data, $accountId, $actorId, $initialStatus, $requireFullAllocation, $reuseArchived) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            abort_unless($order->service_order_kind === 'consignment', 422);
            $scopedUpdate = $initialStatus === null && ConsignmentPilot::financeHeld($order);
            if ($scopedUpdate) abort_unless($this->editable($order), 409, 'Vận đơn đã khóa theo trạng thái tiếp nhận hoặc tài chính.');
            ConsignmentScope::assertUnfunded($order->id);
            if ($accountId) abort_unless(DB::table('customer_accounts')->where('id', $accountId)->where('customer_id', $order->customer_id)->exists(), 404);
            else ConsignmentAccess::staff((int) $actorId, 'orders.update');
            $existing = $order->orderTrackings()->with('trackingItems')->lockForUpdate()->get()->keyBy('id');
            $before = $existing->values()->toArray();
            $declared = $order->items()->pluck('quantity', 'id')->all();
            $used = [];
            $retained = [];
            $codes = [];
            foreach ($data['trackings'] as $row) {
                $code = strtoupper(trim($row['tracking_number']));
                abort_if($code === '', 422, 'Mã vận đơn trống.');
                abort_if(isset($codes[$code]), 422, 'Không lặp mã vận đơn.');
                $codes[$code] = true;
                $tracking = isset($row['id']) ? $existing->get($row['id']) : $existing->firstWhere('tracking_number', $code);
                abort_if(isset($row['id']) && ! $tracking, 422, 'Vận đơn không thuộc đơn ký gửi.');
                $owner = OrderTracking::where('tracking_number', $code)->lockForUpdate()->first();
                if ($reuseArchived && ! $tracking && $owner && (int) $owner->order_id !== (int) $order->id) {
                    $this->releaseArchivedTracking($owner, $order, (int) $accountId);
                    $owner = null;
                }
                $otherTracking = OrderTracking::whereRaw('UPPER(TRIM(tracking_number)) = ?', [$code])
                    ->when($tracking, fn ($query) => $query->whereKeyNot($tracking->id))->exists();
                abort_if(($owner && (int) $owner->id !== (int) $tracking?->id) || $otherTracking, 409,
                    'Mã vận đơn đã có trong hệ thống. Vui lòng liên hệ hỗ trợ để đối chiếu.');
                if (! $tracking || strtoupper(trim($tracking->tracking_number)) !== $code) {
                    $existingPackage = CnPackage::where('tracking_number', $code)->lockForUpdate()->first();
                    abort_if($existingPackage || CnPackage::whereRaw('UPPER(TRIM(tracking_number)) = ?', [$code])->exists(), 409,
                        'Mã vận đơn đã thuộc một kiện đã ghi nhận. Vui lòng liên hệ hỗ trợ để đối chiếu.');
                }
                $rowItems = [];
                foreach ($row['items'] as $item) {
                    $id = $item['order_item_id'];
                    abort_unless(isset($declared[$id]), 422, 'Sản phẩm không thuộc đơn.');
                    abort_if(isset($rowItems[$id]), 422, 'Không lặp sản phẩm trong cùng vận đơn.');
                    $rowItems[$id] = (int) $item['quantity'];
                    $used[$id] = ($used[$id] ?? 0) + $item['quantity'];
                    abort_if($used[$id] > $declared[$id], 422, 'Phân bổ vận đơn vượt số lượng sản phẩm khai báo.');
                }
                if ($tracking && $tracking->packages()->whereNotNull('received_at')->exists()) {
                    $priorItems = $tracking->trackingItems->mapWithKeys(fn ($item) => [(int) $item->order_item_id => (int) $item->quantity])->all();
                    ksort($priorItems); ksort($rowItems);
                    abort_unless($rowItems === $priorItems && $code === strtoupper(trim($tracking->tracking_number))
                        && trim((string) ($row['carrier'] ?? '')) === trim((string) $tracking->carrier), 409, 'Vận đơn đã được kho tiếp nhận; sửa qua hỗ trợ.');
                    $retained[] = $tracking->id;
                    continue;
                }
                $tracking ??= new OrderTracking(['order_id' => $order->id]);
                $tracking->fill(['tracking_number' => $code, 'carrier' => $row['carrier'] ?? null]);
                if ($initialStatus !== null) $tracking->status = $initialStatus;
                try {
                    $tracking->save();
                } catch (UniqueConstraintViolationException) {
                    abort(409, 'Mã vận đơn đã có trong hệ thống. Vui lòng liên hệ hỗ trợ để đối chiếu.');
                }
                $tracking->trackingItems()->delete();
                foreach ($row['items'] as $item) $tracking->trackingItems()->create($item);
                $retained[] = $tracking->id;
            }
            if ($initialStatus !== null || $requireFullAllocation || $scopedUpdate) {
                foreach ($declared as $itemId => $quantity) {
                    abort_unless(($used[$itemId] ?? 0) === (int) $quantity, 422, 'Phân bổ vận đơn phải đủ số lượng sản phẩm khai báo.');
                }
            }
            foreach ($existing as $tracking) {
                if (in_array($tracking->id, $retained, true)) continue;
                abort_if($tracking->packages()->exists() || $tracking->taobaoPurchaseOrders()->exists(), 409, 'Không xóa vận đơn đã liên kết kiện/đơn mua.');
                $tracking->trackingItems()->delete();
                $tracking->delete();
            }
            $after = $order->orderTrackings()->with('trackingItems')->get()->toArray();
            AuditLog::create(['user_id' => $actorId, 'action' => 'consignment_trackings_replaced', 'entity_type' => 'Order', 'entity_id' => $order->id,
                'before_data' => $before, 'after_data' => ['trackings' => $after, 'reason' => $data['reason'], 'customer_account_id' => $accountId], 'created_at' => now()]);
            return $after;
        }, 3);
    }

    private function releaseArchivedTracking(OrderTracking $tracking, Order $replacement, int $accountId): void
    {
        $previous = Order::lockForUpdate()->findOrFail($tracking->order_id);
        $detail = $previous->consignmentDetail;
        abort_unless($detail && ConsignmentPilot::archived($previous) && $previous->status === 'cancelled'
            && $tracking->status === 'cancelled' && (int) $previous->customer_id === (int) $replacement->customer_id
            && (int) $detail->accepted_by_account_id === $accountId && $accountId > 0
            && (int) $detail->cn_warehouse_id === (int) $replacement->consignmentDetail?->cn_warehouse_id
            && ! $previous->cnPackages()->exists() && ! $tracking->packages()->exists() && ! $tracking->taobaoPurchaseOrders()->exists()
            && ! $previous->paymentVouchers()->exists() && ! $detail->confirmed_scope_hash && ! $detail->shipping_deposit_voucher_id
            && ! DB::table('order_service_charges')->where('order_id', $previous->id)->exists()
            && ! DB::table('support_cases')->where('order_id', $previous->id)
                ->whereNotIn('status', ['closed', 'resolved', 'rejected'])->exists()
            && ! \App\Models\OrderServiceRequest::where('order_id', $previous->id)->whereHas('tasks')->exists(),
            409, 'Mã vận đơn đã có trong hệ thống. Vui lòng liên hệ hỗ trợ để đối chiếu.');

        $tracking->load('trackingItems');
        foreach ($tracking->trackingItems as $item) {
            $declaration = DB::table('consignment_item_declarations')->where('order_id', $previous->id)
                ->where('order_item_id', $item->order_item_id);
            $row = $declaration->first(['attributes']);
            abort_unless($row, 409, 'Thiếu bản khai gốc để lưu lịch sử vận đơn.');
            $attributes = json_decode($row->attributes ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $attributes['declared_trackings'][] = ['code' => $tracking->tracking_number, 'quantity' => $item->quantity];
            $declaration->update(['attributes' => json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        }
        AuditLog::create(['action' => 'consignment_archived_tracking_released', 'entity_type' => 'Order',
            'entity_id' => $previous->id, 'before_data' => $tracking->toArray(),
            'after_data' => ['replacement_order_id' => $replacement->id, 'customer_account_id' => $accountId], 'created_at' => now()]);
        $tracking->trackingItems()->delete();
        $tracking->delete();
    }
}
