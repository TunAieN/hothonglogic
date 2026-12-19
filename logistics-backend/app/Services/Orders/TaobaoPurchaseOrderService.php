<?php

namespace App\Services\Orders;

use App\Exceptions\TaobaoPurchaseValidationException;
use App\Models\AuditLog;
use App\Models\CaseResolution;
use App\Models\Order;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class TaobaoPurchaseOrderService
{
    public function __construct(private readonly TaobaoPurchaseAllocationPolicy $allocationPolicy) {}

    public function cancelForSupport(Order $order, CaseResolution $resolution, User $user): void
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        app(PermissionService::class)->authorize($user, 'orders.update');
        abort_unless($resolution->approved_by && $resolution->plan === 'cancel' && $resolution->root_cause === 'shop_cancel_accepted', 422, 'Cần xác nhận shop đồng ý hủy và phương án được duyệt.');
        abort_if($order->orderTrackings()->exists() || $order->cnPackages()->exists(), 422, 'Đã có vận đơn hoặc nhập kho; cần quy trình trả hàng.');
        foreach ($order->taobaoPurchaseOrders()->orderBy('id')->lockForUpdate()->get() as $purchase) {
            abort_if($purchase->trackings()->exists(), 422, 'Đơn mua đã liên kết vận đơn.');
            if ($purchase->status === 'cancelled') {
                continue;
            }
            abort_unless(in_array($purchase->status, ['draft', 'confirmed'], true), 422, 'Trạng thái đơn mua cần xác minh riêng.');
            $before = $purchase->toArray();
            $purchase->update(['status' => 'cancelled', 'updated_by' => $user->id]);
            $this->audit($user->id, 'taobao_purchase_support_cancelled', $purchase, $before);
        }
    }

    public function progress(int $orderId): array
    {
        $order = Order::query()->with(['items', 'taobaoPurchaseOrders.items.orderItem', 'taobaoPurchaseOrders.trackings'])->findOrFail($orderId);

        return $this->buildProgress($order, ChinaPurchaseShipping::available());
    }

    public function save(int $orderId, array $input, int $userId, bool $confirm = false, ?callable $saveExtras = null): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($orderId, $input, $userId, $confirm, $saveExtras) {
            $customerId = Order::whereKey($orderId)->value('customer_id');
            \App\Models\Customer::lockForUpdate()->findOrFail($customerId);
            $order = Order::query()->lockForUpdate()->with('items')->findOrFail($orderId);
            abort_unless((int) $order->customer_id === (int) $customerId, 409, 'Khách hàng của đơn đã thay đổi.');
            app(PurchaseOwnershipService::class)->assertCanPurchase($order, User::findOrFail($userId));
            if ((string) $order->status !== 'purchasing' && ! $confirm) {
                throw new TaobaoPurchaseValidationException('Chỉ có thể ghi nhận mua hàng khi đơn đang ở trạng thái Đang đặt hàng.', 'ORDER_NOT_PURCHASING');
            }

            TaobaoPurchaseOrder::query()->where('order_id', $order->id)->lockForUpdate()->get();
            $existing = TaobaoPurchaseOrder::query()->where('order_id', $order->id)->with('items')->withCount('trackings')->get()->keyBy(fn ($row) => (string) $row->id);
            $purchases = $this->validatePayload($order, $input['purchases'] ?? [], $existing);
            $existingByCode = $existing->keyBy(fn ($row) => mb_strtolower((string) $row->external_order_code));
            if ((string) $order->status !== 'purchasing') {
                if ($confirm && count($purchases) === $existing->count()
                    && (! isset($input['confirm_purchase_code']) || $existing->contains(fn ($row) => $row->external_order_code === $input['confirm_purchase_code']))
                    && collect($purchases)->every(fn ($row) => isset($row['id']) && $existing->get((string) $row['id'])?->status === 'confirmed')) {
                    return $this->buildProgress($order->load(['taobaoPurchaseOrders.items.orderItem', 'taobaoPurchaseOrders.trackings']), ChinaPurchaseShipping::available());
                }
                throw new TaobaoPurchaseValidationException('Chỉ có thể ghi nhận mua hàng khi đơn đang ở trạng thái Đang đặt hàng.', 'ORDER_NOT_PURCHASING');
            }
            $keptIds = [];
            $shippingAvailable = ChinaPurchaseShipping::available();

            foreach ($purchases as $index => $purchase) {
                $model = isset($purchase['id'])
                    ? $existing->get((string) $purchase['id'])
                    : $existingByCode->get(mb_strtolower($purchase['external_order_code']));
                if (isset($purchase['id']) && ! $model) {
                    throw new TaobaoPurchaseValidationException('Đơn mua Taobao không thuộc đơn VietTrung này.');
                }
                $codeOwner = $existingByCode->get(mb_strtolower($purchase['external_order_code']));
                if ($model && $codeOwner && (string) $model->id !== (string) $codeOwner->id) {
                    throw new TaobaoPurchaseValidationException('Mã đơn Taobao đã thuộc một bản ghi mua khác trong đơn này.', 'DUPLICATE_PURCHASE_CODE');
                }
                if ($model && ((int) $model->trackings_count > 0 || $model->status === 'confirmed')) {
                    $immutableChanged = $model->external_order_code !== $purchase['external_order_code'];
                    if ($immutableChanged) {
                        throw new TaobaoPurchaseValidationException('Không thể đổi mã đơn Taobao đã xác nhận hoặc đã liên kết vận đơn.');
                    }
                    $keptIds[] = (string) $model->id;
                    if ($saveExtras !== null) {
                        $saveExtras($model, $index);
                    }

                    continue;
                }

                $before = $model?->toArray();
                $model ??= new TaobaoPurchaseOrder(['order_id' => $order->id, 'created_by' => $userId]);
                if ($shippingAvailable && ! $model->exists) {
                    $model->china_shipping_status = 'pending';
                }
                $model->fill([
                    'platform' => $model->status === 'confirmed' || (int) $model->trackings_count > 0 ? $model->platform : ($purchase['platform'] ?? $model->platform ?? 'taobao'),
                    'external_order_code' => $purchase['external_order_code'],
                    'shop_id' => $purchase['shop_id'], 'shop_name' => $purchase['shop_name'],
                    'purchased_at' => $purchase['purchased_at'], 'note' => $purchase['note'],
                    'shop_exception_reason' => $purchase['shop_exception_reason'], 'updated_by' => $userId,
                ]);
                $model->save();
                $model->items()->delete();
                foreach ($purchase['items'] as $item) {
                    $model->items()->create(['order_item_id' => $item['order_item_id'], 'quantity' => $item['quantity']]);
                }
                $keptIds[] = (string) $model->id;
                $this->audit($userId, $before ? 'taobao_purchase_updated' : 'taobao_purchase_created', $model, $before);
                if ($saveExtras !== null) {
                    $saveExtras($model, $index);
                }
            }

            foreach ($existing as $id => $model) {
                if (in_array((string) $id, $keptIds, true)) {
                    continue;
                }
                if ((int) $model->trackings_count > 0 || $model->status === 'confirmed') {
                    throw new TaobaoPurchaseValidationException('Không thể xóa đơn mua đã xác nhận hoặc đã liên kết vận đơn.');
                }
                if ($shippingAvailable && $model->evidence()->exists()) {
                    throw new TaobaoPurchaseValidationException('Không thể xóa đơn mua đã có ảnh minh chứng.');
                }
                $before = $model->toArray();
                $model->delete();
                $this->audit($userId, 'taobao_purchase_deleted', $model, $before);
            }

            $order->load(['items', 'taobaoPurchaseOrders.items.orderItem', 'taobaoPurchaseOrders.trackings']);
            $progress = $this->buildProgress($order, $shippingAvailable);
            if ($confirm) {
                $targetCode = $input['confirm_purchase_code'] ?? null;
                $targets = $order->taobaoPurchaseOrders->filter(fn ($purchase) => $targetCode === null || $purchase->external_order_code === $targetCode);
                if ($targets->isEmpty()) {
                    throw new TaobaoPurchaseValidationException('Không tìm thấy đơn mua cần xác nhận.');
                }
                foreach ($targets as $target) {
                    if ($target->status !== 'confirmed') {
                        PurchaseShopIdentity::validate($target->items->pluck('orderItem')->all(), $target->platform, $target->shop_id, $target->shop_exception_reason);
                    }
                }
                if ($targetCode === null && ($progress['purchase_order_count'] < 1 || $progress['allocated_quantity'] !== $progress['ordered_quantity'])) {
                    throw new TaobaoPurchaseValidationException("Đã ghi nhận mua {$progress['purchased_quantity']}/{$progress['ordered_quantity']} sản phẩm. Còn {$progress['remaining_quantity']} sản phẩm chưa được đặt.", 'PURCHASE_INCOMPLETE');
                }
                if ($shippingAvailable && $order->taobaoPurchaseOrders()->whereIn('id', $targets->modelKeys())->where('status', '<>', 'confirmed')->whereNotNull('china_shipping_status')->whereDoesntHave('evidence')->exists()) {
                    throw new TaobaoPurchaseValidationException('Hãy tải ít nhất một ảnh minh chứng cho mỗi đơn mua mới trước khi xác nhận.', 'PURCHASE_EVIDENCE_REQUIRED');
                }
                foreach ($targets as $target) {
                    if ($target->status === 'confirmed') {
                        continue;
                    }
                    $before = $target->toArray();
                    $target->update(['status' => 'confirmed', 'confirmed_by' => $userId, 'confirmed_at' => now(), 'updated_by' => $userId]);
                    app(\App\Services\Finance\PurchaseExecutionService::class)->capture($target);
                    $this->audit($userId, 'taobao_purchase_confirmed', $target, $before);
                }
                $order->refresh()->load(['items', 'taobaoPurchaseOrders.items.orderItem', 'taobaoPurchaseOrders.trackings']);
                $progress = $this->buildProgress($order, $shippingAvailable);
                if ($progress['is_complete']) {
                    $order->update(['status' => 'awaiting_tracking']);
                    $this->audit($userId, 'taobao_purchase_completed', $order, ['status' => 'purchasing']);
                    $progress = $this->buildProgress($order, $shippingAvailable);
                }
            }

            return $progress;
        }, $saveExtras === null ? 3 : 1);
    }

    private function validatePayload(Order $order, array $purchases, $existing): array
    {
        $orderItems = $order->items->keyBy(fn ($item) => (string) $item->id);
        $this->allocationPolicy->evaluate(
            $orderItems->mapWithKeys(fn ($item) => [(string) $item->id => (int) $item->quantity])->all(),
            $purchases,
        );
        $totals = [];
        $codes = [];
        $purchaseIds = [];
        $normalized = [];
        foreach ($purchases as $purchase) {
            if (isset($purchase['id'])) {
                $purchaseId = (string) $purchase['id'];
                if (isset($purchaseIds[$purchaseId])) {
                    throw new TaobaoPurchaseValidationException('Một đơn mua đã lưu bị gửi lặp trong cùng yêu cầu.');
                }
                $purchaseIds[$purchaseId] = true;
            }
            $code = trim((string) ($purchase['external_order_code'] ?? ''));
            if ($code === '' || mb_strlen($code) > 191) {
                throw new TaobaoPurchaseValidationException('Mỗi đơn mua phải có mã Taobao hợp lệ (tối đa 191 ký tự).');
            }
            $codeKey = mb_strtolower($code);
            if (isset($codes[$codeKey])) {
                throw new TaobaoPurchaseValidationException("Mã đơn Taobao {$code} bị lặp trong cùng đơn.", 'DUPLICATE_PURCHASE_CODE');
            }
            $codes[$codeKey] = true;
            // The indexed range lock also serializes concurrent declarations of a
            // previously unseen code without forcing an unverified global unique key.
            $conflict = TaobaoPurchaseOrder::query()
                ->where('external_order_code', $code)
                ->where('order_id', '<>', $order->id)
                ->lockForUpdate()
                ->first();
            if ($conflict) {
                throw new TaobaoPurchaseValidationException("Mã đơn Taobao {$code} đã được khai báo ở đơn VietTrung khác; cần xác minh.", 'CROSS_ORDER_CODE_CONFLICT');
            }
            $lines = $purchase['items'] ?? [];
            if (! is_array($lines) || count($lines) === 0) {
                throw new TaobaoPurchaseValidationException("Đơn Taobao {$code} phải có ít nhất một sản phẩm.");
            }
            $lineIds = [];
            $shopId = isset($purchase['shop_id']) ? trim((string) $purchase['shop_id']) : null;
            $shopName = isset($purchase['shop_name']) ? trim((string) $purchase['shop_name']) : null;
            $shopException = isset($purchase['shop_exception_reason']) ? trim((string) $purchase['shop_exception_reason']) : null;
            $saved = isset($purchase['id']) ? $existing->get((string) $purchase['id']) : $existing->first(fn ($row) => mb_strtolower($row->external_order_code) === $codeKey);
            $locked = $saved && ($saved->status === 'confirmed' || $saved->trackings_count > 0);
            if (empty($purchase['purchased_at']) && ! ($locked && $saved->purchased_at === null)) {
                throw new TaobaoPurchaseValidationException("Đơn Taobao {$code} cần có thời điểm đặt mua thực tế.");
            }
            try {
                $purchasedAt = empty($purchase['purchased_at']) ? null : Carbon::parse((string) $purchase['purchased_at']);
            } catch (\Throwable) {
                throw new TaobaoPurchaseValidationException("Thời điểm đặt mua của đơn Taobao {$code} không hợp lệ.");
            }
            $normalizedLines = [];
            $sources = [];
            foreach ($lines as $line) {
                $itemId = (string) ($line['order_item_id'] ?? '');
                $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);
                if (! $orderItems->has($itemId)) {
                    throw new TaobaoPurchaseValidationException('Sản phẩm mua không thuộc đơn VietTrung này.');
                }
                if ($quantity === false || $quantity <= 0) {
                    throw new TaobaoPurchaseValidationException('Số lượng mua phải là số nguyên dương.');
                }
                if (isset($lineIds[$itemId])) {
                    throw new TaobaoPurchaseValidationException('Một sản phẩm bị khai báo hai lần trong cùng đơn Taobao.');
                }
                $lineIds[$itemId] = true;
                $source = $orderItems->get($itemId);
                $sources[] = $source;
                $totals[$itemId] = ($totals[$itemId] ?? 0) + $quantity;
                if ($totals[$itemId] > (int) $source->quantity) {
                    throw new TaobaoPurchaseValidationException("Số lượng mua của {$source->product_name} vượt số lượng khách đặt.", 'PURCHASE_QUANTITY_EXCEEDED');
                }
                $normalizedLines[] = ['order_item_id' => (int) $itemId, 'quantity' => $quantity];
            }
            $platform = $purchase['platform'] ?? null;
            if ($platform !== null && ! in_array($platform, ['taobao', '1688'], true)) {
                throw new TaobaoPurchaseValidationException('Nền tảng mua hàng phải là Taobao hoặc 1688.');
            }
            if ($locked) {
                $savedLines = $saved->items->mapWithKeys(fn ($line) => [(int) $line->order_item_id => (int) $line->quantity])->sortKeys()->all();
                $newLines = collect($normalizedLines)->mapWithKeys(fn ($line) => [$line['order_item_id'] => $line['quantity']])->sortKeys()->all();
                if ($saved->external_order_code !== $code || $saved->platform !== ($platform ?? $saved->platform)
                    || ($saved->shop_id ?: null) !== ($shopId ?: null) || ($saved->shop_name ?: null) !== ($shopName ?: null)
                    || ($saved->purchased_at?->toDateTimeString() !== $purchasedAt?->toDateTimeString()) || ($saved->note ?: null) !== (trim((string) ($purchase['note'] ?? '')) ?: null)
                    || ($saved->shop_exception_reason ?: null) !== ($shopException ?: null) || $savedLines !== $newLines) {
                    throw new TaobaoPurchaseValidationException('Đơn mua đã xác nhận hoặc liên kết tracking được giữ nguyên. Vui lòng dùng quy trình điều chỉnh có audit.', 'PURCHASE_LOCKED');
                }
            } else {
                PurchaseShopIdentity::validate($sources, $platform, $shopId, $shopException);
            }
            $normalized[] = ['id' => isset($purchase['id']) ? (int) $purchase['id'] : $saved?->id, 'platform' => $platform, 'external_order_code' => $code, 'shop_id' => $shopId ?: null, 'shop_name' => $shopName ?: null, 'purchased_at' => $purchasedAt, 'note' => isset($purchase['note']) ? trim((string) $purchase['note']) ?: null : null, 'shop_exception_reason' => $shopException ?: null, 'items' => $normalizedLines];
        }

        return $normalized;
    }

    private function buildProgress(Order $order, bool $shippingAvailable): array
    {
        if ($shippingAvailable) {
            $order->taobaoPurchaseOrders->loadCount('evidence');
        }
        $purchased = [];
        $allocated = 0;
        foreach ($order->taobaoPurchaseOrders as $purchase) {
            foreach ($purchase->items as $line) {
                $allocated += (int) $line->quantity;
                if ($purchase->status !== 'confirmed') {
                    continue;
                }
                $purchased[(string) $line->order_item_id] = ($purchased[(string) $line->order_item_id] ?? 0) + (int) $line->quantity;
            }
        }
        $ordered = $order->items->sum(fn ($item) => (int) $item->quantity);
        $bought = array_sum($purchased);

        return ['order_id' => (string) $order->id, 'order_status' => (string) $order->status, 'ordered_quantity' => $ordered, 'allocated_quantity' => $allocated, 'purchased_quantity' => $bought, 'remaining_quantity' => max(0, $ordered - $bought), 'purchase_order_count' => $order->taobaoPurchaseOrders->count(), 'is_complete' => $ordered > 0 && $ordered === $bought, 'china_purchase_shipping_available' => $shippingAvailable, 'china_purchase_upload_limit' => (int) ini_get('max_file_uploads') ?: null, 'purchases' => $order->taobaoPurchaseOrders->values()->all()];
    }

    private function audit(int $userId, string $action, $entity, ?array $before): void
    {
        $after = $entity->exists
            ? ($entity instanceof TaobaoPurchaseOrder ? $entity->load('items')->toArray() : $entity->toArray())
            : null;
        AuditLog::create(['user_id' => $userId, 'action' => $action, 'entity_type' => $entity::class, 'entity_id' => (string) $entity->getKey(), 'before_data' => $before, 'after_data' => $after, 'ip' => request()?->ip(), 'user_agent' => request()?->userAgent(), 'created_at' => now()]);
    }
}
