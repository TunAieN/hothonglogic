<?php

namespace App\Services\Orders;

use App\Exceptions\CnPackageInputException;
use App\Models\CnPackage;
use App\Models\CnPackageItem;
use App\Models\OrderTracking;
use App\Models\Order;
use App\Models\TaobaoPurchaseOrder;
use Illuminate\Support\Facades\Schema;

final class DomesticTrackingPurchase
{
    public function single(array $ids): array
    {
        if (count($ids) > 1) {
            throw new CnPackageInputException('Một vận đơn nội địa chỉ được liên kết tối đa một đơn mua đã xác nhận.');
        }
        return array_map('strval', $ids);
    }

    // Every writer must hold the parent order lock before calling this method.
    public function validateLink(OrderTracking $tracking, array $selected, bool $batchQuotaChecked = false): void
    {
        $selected = $this->single($selected);
        $before = $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->map(fn ($id) => (string) $id)->all();
        if (count($before) > 1) {
            throw new CnPackageInputException('Vận đơn lịch sử đang liên kết nhiều đơn mua. Cần xử lý có audit riêng.');
        }
        if ($before !== $selected && $tracking->packages()->where(fn ($q) => $q
            ->whereHas('packageItems')->orWhereHas('batchPackages'))->exists()) {
            throw new CnPackageInputException('Không thể đổi đơn mua của vận đơn đã kiểm item hoặc đã vào lô.');
        }
        if ($selected === []) return;
        $purchase = TaobaoPurchaseOrder::query()->where('order_id', $tracking->order_id)
            ->where('status', 'confirmed')->with('items')->find($selected[0]);
        if (! $purchase) {
            throw new CnPackageInputException('Đơn mua phải đã xác nhận và thuộc đúng đơn VietTrung của vận đơn.');
        }
        if (! $batchQuotaChecked && $before !== $selected) {
            $quota = $this->quota($purchase);
            $count = $purchase->trackings()->where('order_trackings.id', '<>', $tracking->id)->count() + 1;
            $this->assertQuota($quota['sku_count'], $count);
        }
        $lines = $purchase->items->keyBy('order_item_id');
        $allocated = $purchase->trackings()->where('order_trackings.id', '<>', $tracking->id)
            ->with('trackingItems')->get()->flatMap->trackingItems->groupBy('order_item_id')
            ->map(fn ($rows) => $rows->sum('quantity'));
        foreach ($tracking->trackingItems()->get() as $line) {
            if (! $lines->has($line->order_item_id)
                || $line->quantity + (int) $allocated->get($line->order_item_id, 0) > $lines[$line->order_item_id]->quantity) {
                throw new CnPackageInputException('Item đã phân bổ cho vận đơn không thuộc phạm vi đơn mua được chọn.');
            }
        }
        if ($before !== $selected) {
            $received = $this->receivedForPurchase($purchase->id);
            if (! $purchase->items->contains(fn ($line) => $line->quantity > max(
                (int) $received->get($line->order_item_id, 0), (int) $allocated->get($line->order_item_id, 0)
            ))) {
                throw new CnPackageInputException('Đơn mua đã được phân bổ hoặc nhận đủ. Không còn số lượng để liên kết vận đơn mới.');
            }
        }
    }

    public function quota(TaobaoPurchaseOrder $purchase): array
    {
        // Count purchase lines, never units, metadata or evidence joins.
        $skuCount = $purchase->status === 'confirmed' ? $purchase->items()->where('quantity', '>', 0)
            ->whereHas('orderItem', fn ($q) => $q->where('order_id', $purchase->order_id))->count() : 0;
        // There is currently no audited cancellation workflow for OrderTracking.
        // Count every persisted link, including received/processed tracking.
        $count = $purchase->trackings()->count();
        return ['sku_count' => $skuCount, 'tracking_count' => $count,
            'remaining' => max(0, $skuCount - $count), 'over_limit' => $count > $skuCount];
    }

    private function assertQuota(int $limit, int $count): void
    {
        if ($count > $limit) {
            throw new CnPackageInputException("Đơn mua này có {$limit} sản phẩm và đã khai báo đủ {$limit} mã vận đơn. Không thể thêm mã vận đơn mới.", 'taobao_purchase_order_ids');
        }
    }

    // The parent order must be locked for the complete bulk update, including omitted rows.
    public function validateBatch(Order $order, $payloads, $existing): void
    {
        $seen = [];
        $effective = $existing->mapWithKeys(fn ($tracking) => [(string) $tracking->id =>
            $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->map(fn ($id) => (string) $id)->all()])->all();
        $beforeCounts = [];
        foreach ($effective as $ids) foreach ($ids as $id) $beforeCounts[$id] = ($beforeCounts[$id] ?? 0) + 1;
        $newLinks = [];
        foreach ($payloads as $index => $payload) {
            $id = $payload['id'];
            if ($id !== null && (! $existing->has($id) || isset($seen[$id]))) {
                throw new CnPackageInputException('Tracking không thuộc đơn hoặc bị lặp trong request.');
            }
            if ($id !== null) $seen[$id] = true;
            $key = $id ?? 'new-'.$index;
            $before = $id !== null ? $effective[$id] : [];
            $ids = $payload['taobao_purchase_order_ids'] === null ? $before : $this->single($payload['taobao_purchase_order_ids']);
            if ($id === null && count($ids) !== 1) {
                throw new CnPackageInputException('Chọn một đơn mua đã xác nhận cho mã vận đơn.', 'taobao_purchase_order_ids');
            }
            if ($id !== null && $payload['taobao_purchase_order_ids'] !== null && count($ids) !== 1) {
                throw new CnPackageInputException('Chọn một đơn mua đã xác nhận cho mã vận đơn.', 'taobao_purchase_order_ids');
            }
            foreach ($ids as $purchaseId) {
                if (! in_array($purchaseId, $before, true)) $newLinks[$purchaseId] = true;
            }
            $effective[$key] = $ids;
        }
        $counts = [];
        foreach ($effective as $ids) foreach ($ids as $id) $counts[$id] = ($counts[$id] ?? 0) + 1;
        foreach ($counts as $id => $count) {
            $purchase = $order->taobaoPurchaseOrders()->find($id);
            if (! $purchase || $purchase->status !== 'confirmed') {
                // Preserve unreadjusted historical links; reject all new/explicit invalid links below.
                if (isset($newLinks[$id])) throw new CnPackageInputException('Đơn mua phải đã xác nhận và thuộc đúng đơn VietTrung của vận đơn.');
                continue;
            }
            $quota = $this->quota($purchase);
            // Historical over-limit rows stay readable; do not permit any increase or replacement.
            if ($count > $quota['sku_count'] && ($count > ($beforeCounts[$id] ?? 0) || isset($newLinks[$id]))) {
                $this->assertQuota($quota['sku_count'], $count);
            }
            if (isset($newLinks[$id]) && $this->remainingToReceive($purchase) === 0) {
                throw new CnPackageInputException('Đơn mua đã nhận đủ hàng. Không thể khai thêm mã vận đơn mới.');
            }
        }
    }

    private function receivedForPurchase(int $purchaseId, ?int $exceptPackage = null)
    {
        return CnPackageItem::query()->when($exceptPackage, fn ($q) => $q->where('cn_package_id', '<>', $exceptPackage))
            ->whereHas('package.orderTracking.taobaoPurchaseOrders', fn ($q) => $q->where('taobao_purchase_orders.id', $purchaseId))
            ->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) AS quantity')->pluck('quantity', 'order_item_id');
    }

    public function remainingToReceive(TaobaoPurchaseOrder $purchase): ?int
    {
        if (! Schema::hasTable('cn_package_items') || ! Schema::hasTable('cn_packages')) return null;
        foreach ($purchase->trackings()->get() as $tracking) {
            if ($tracking->taobaoPurchaseOrders()->count() > 1) return null;
        }
        $received = $this->receivedForPurchase($purchase->id);
        $lines = $purchase->items()->with('orderItem')->get();
        $allReceived = CnPackageItem::query()->whereIn('order_item_id', $lines->pluck('order_item_id'))
            ->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) AS quantity')->pluck('quantity', 'order_item_id');
        return $lines->sum(fn ($line) => max(0, min(
            (int) $line->quantity - (int) $received->get($line->order_item_id, 0),
            (int) ($line->orderItem?->quantity ?? 0) - (int) $allReceived->get($line->order_item_id, 0)
        )));
    }

    public function inspection(OrderTracking $tracking, CnPackage $package): array
    {
        $order = $tracking->order;
        $items = $order->items()->get();
        $purchases = Schema::hasTable('taobao_purchase_orders') ? $order->taobaoPurchaseOrders()->with('items')->get() : collect();
        $linked = $purchases->whereIn('id', $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id'));
        $linkCount = $tracking->taobaoPurchaseOrders()->count();
        $purchase = $linkCount === 1 && $linked->count() === 1 && $linked->first()->status === 'confirmed' ? $linked->first() : null;
        $legacy = $purchases->isEmpty() && $linkCount === 0;
        $allBought = $purchases->where('status', 'confirmed')->flatMap->items->groupBy('order_item_id')->map(fn ($rows) => $rows->sum('quantity'));
        $lines = $purchase?->items->keyBy('order_item_id') ?? collect();
        $elsewhere = CnPackageItem::query()->whereIn('order_item_id', $items->pluck('id'))->where('cn_package_id', '<>', $package->id)
            ->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) AS quantity')->pluck('quantity', 'order_item_id');
        $purchaseElsewhere = $purchase ? $this->receivedForPurchase($purchase->id, $package->id) : collect();
        return ['purchase' => $purchase, 'link_count' => $linkCount, 'legacy' => $legacy, 'quantities' => $items->map(function ($item) use ($legacy, $lines, $elsewhere, $allBought, $purchaseElsewhere) {
            $bought = $legacy ? (int) $item->quantity : (int) ($lines->get($item->id)?->quantity ?? 0);
            $global = $legacy ? (int) $item->quantity : min((int) $item->quantity, (int) $allBought->get($item->id, 0));
            return ['order_item_id' => $item->id, 'purchased_quantity' => $bought,
                'checked_elsewhere' => (int) $elsewhere->get($item->id, 0),
                'eligible' => $legacy || $lines->has($item->id),
                'remaining' => max(0, min($global - (int) $elsewhere->get($item->id, 0), $bought - (int) $purchaseElsewhere->get($item->id, 0)))];
        })->all()];
    }
}
