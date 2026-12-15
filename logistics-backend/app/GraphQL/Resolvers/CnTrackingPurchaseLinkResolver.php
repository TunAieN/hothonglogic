<?php

namespace App\GraphQL\Resolvers;

use App\Exceptions\CnPackageInputException;
use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CnPackageItem;
use App\Models\Order;
use App\Models\OrderTracking;
use App\Models\TaobaoPurchaseOrder;
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CnTrackingPurchaseLinkResolver
{
    public function show($_, array $args): array
    {
        $this->authorize();
        $package = app(CnPackageResolver::class)->show(null, ['id' => $args['package_id']]);
        $tracking = $this->requireReceivedTracking($package, $package->orderTracking);
        $order = Order::query()->findOrFail($tracking->order_id);

        return [
            'tracking_number' => $tracking->tracking_number,
            'tracking_status' => $tracking->status,
            'order_code' => $order->order_code,
            'purchase_ids' => $this->linkedIds($tracking),
            'purchases' => $order->taobaoPurchaseOrders()->with(['items.orderItem', 'trackings'])->orderBy('id')->get()->map(fn ($purchase) => [
                'id' => $purchase->id,
                'code' => $purchase->external_order_code,
                'shop' => $purchase->shop_name,
                'tracking_numbers' => $purchase->trackings->pluck('tracking_number')->all(),
                'items' => $purchase->items->map(fn ($item) => [
                    'name' => $item->orderItem?->product_name,
                    'variant' => $this->variant($item->orderItem),
                    'quantity' => $item->quantity,
                ])->all(),
            ])->all(),
            'inspected_items' => $package->packageItems()->with('orderItem')->get()->map(fn ($item) => [
                'name' => $item->orderItem?->product_name,
                'variant' => $this->variant($item->orderItem),
                'quantity' => $item->quantity,
            ])->all(),
        ];
    }

    public function update($_, array $args): array
    {
        $this->authorize();
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $input = $args['input'];
        $reason = trim($input['reason']);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new CnPackageInputException('Nhập căn cứ xác minh, tối đa 1000 ký tự.', 'reason');
        }
        $selected = app(\App\Services\Orders\DomesticTrackingPurchase::class)->single($input['purchase_ids']);
        if (count($selected) !== 1) {
            throw new CnPackageInputException('Chọn một đơn mua đã xác nhận cho mã vận đơn.', 'purchase_ids');
        }
        $expected = $this->ids($input['expected_purchase_ids']);
        $orderId = CnPackage::query()->findOrFail($input['package_id'])->order_id;

        return DB::transaction(function () use ($input, $orderId, $reason, $selected, $expected) {
            $order = $orderId ? Order::query()->lockForUpdate()->find($orderId) : null;
            $package = CnPackage::query()->lockForUpdate()->findOrFail($input['package_id']);
            app(CnPackageResolver::class)->show(null, ['id' => $package->id]);
            $tracking = $this->requireReceivedTracking($package, $package->orderTracking()->lockForUpdate()->first());
            if (! $order || (string) $tracking->order_id !== (string) $order->id || (string) $tracking->id !== (string) $input['tracking_id']) {
                throw new CnPackageInputException('Kiện hoặc tracking đã thay đổi. Hãy mở lại cửa sổ xác minh.');
            }

            $before = $this->linkedIds($tracking);
            if ($before !== $expected) {
                throw new CnPackageInputException('Liên kết đã được người khác cập nhật. Hãy mở lại cửa sổ xác minh.');
            }
            app(\App\Services\Orders\DomesticTrackingPurchase::class)->validateLink($tracking, $selected);
            $added = array_values(array_diff($selected, $before));
            $removed = array_values(array_diff($before, $selected));
            if ($input['add_only'] ?? false) {
                if ($removed !== []) {
                    throw new CnPackageInputException('Phải giữ các đơn mua Taobao đang liên kết khi bổ sung nguồn mua.');
                }
                if ($added === []) {
                    return ['purchase_ids' => $before];
                }
            }
            if ($added === [] && $removed === []) return ['purchase_ids' => $before];
            if ($removed !== []) {
                $tracking->taobaoPurchaseOrders()->detach($removed);
            }
            if ($added !== []) {
                $tracking->taobaoPurchaseOrders()->attach($added, ['linked_by' => Auth::id()]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'taobao_purchase_tracking_links_verified',
                'entity_type' => OrderTracking::class,
                'entity_id' => $tracking->id,
                'before_data' => ['taobao_purchase_order_ids' => $before],
                'after_data' => [
                    'taobao_purchase_order_ids' => $selected,
                    'added' => $added, 'removed' => $removed, 'reason' => $reason, 'cn_package_id' => $package->id,
                ],
                'created_at' => now(),
            ]);

            return ['purchase_ids' => $selected];
        }, 3);
    }

    public function inspectionReview($_, array $args): array
    {
        $permissions = app(PermissionService::class);
        $actor = Auth::user();
        $permissions->authorize($actor, 'cn_packages.read');
        $canVerify = $permissions->allows($actor, 'orders.read') && $permissions->allows($actor, 'orders.update');
        if (! $canVerify) {
            $permissions->authorize($actor, 'cn_packages.inspect');
        }

        $package = app(CnPackageResolver::class)->show(null, ['id' => $args['package_id']]);
        $tracking = $this->requireReceivedTracking($package, $package->orderTracking);
        $order = Order::query()->findOrFail($tracking->order_id);
        $orderItems = $order->items()->get(['id', 'quantity'])->keyBy('id');
        $items = $args['items'] ?? $package->packageItems()->whereIn('order_item_id', $orderItems->keys())
            ->get(['order_item_id', 'quantity'])->toArray();
        $selected = collect($items)->keyBy('order_item_id');
        if ($selected->count() !== count($items) || $selected->keys()->diff($orderItems->keys())->isNotEmpty()
            || $selected->contains(fn (array $item) => $item['quantity'] < 1)) {
            throw new CnPackageInputException('Các dòng đối chiếu phải có số lượng hợp lệ và thuộc đúng đơn VietTrung.');
        }

        $context = app(\App\Services\Orders\DomesticTrackingPurchase::class)->inspection($tracking, $package);
        $quantities = $context['quantities'];
        $linkedIds = $this->linkedIds($tracking);
        $purchases = $order->taobaoPurchaseOrders()->where('status', 'confirmed')->with('items')->orderBy('id')->get();
        $linked = $purchases->where('id', $context['purchase']?->id);
        $candidates = $linkedIds === [] ? $purchases : $purchases->take(0);
        $linkedTotals = $linked->flatMap->items->groupBy('order_item_id')->map(fn ($rows) => $rows->sum('quantity'));
        $conflict = ($linkedIds !== [] && $linked->isEmpty()) || $selected->contains(
            fn (array $line) => $linkedIds !== [] && $linkedTotals->get($line['order_item_id'], 0) < $line['quantity']
        );
        $ambiguous = count($linkedIds) > 1;
        $status = match (true) {
            $conflict => 'conflict',
            $linked->isNotEmpty() => 'linked',
            $candidates->isNotEmpty() => 'candidates',
            $context['legacy'] => 'no_purchase_data',
            default => 'unknown',
        };
        return [
            'quantities' => $quantities, 'status' => $status, 'ambiguous' => $ambiguous,
            'purchase_ids' => $canVerify ? $linkedIds : [],
            'candidates' => $canVerify ? $candidates->load('items.orderItem')->map(fn ($purchase) => $this->reviewPurchase($purchase, $selected))->values()->all() : [],
            'linked_purchases' => $canVerify ? $linked->load('items.orderItem')->map(fn ($purchase) => $this->reviewPurchase($purchase, $selected))->values()->all() : [],
        ];
    }

    private function reviewPurchase(TaobaoPurchaseOrder $purchase, Collection $selected): array
    {
        return [
            'id' => $purchase->id, 'code' => $purchase->external_order_code, 'shop' => $purchase->shop_name,
            'tracking_numbers' => [],
            'items' => $purchase->items
                ->map(fn ($item) => [
                    'order_item_id' => $item->order_item_id, 'name' => $item->orderItem?->product_name,
                    'variant' => $this->variant($item->orderItem), 'quantity' => $item->quantity,
                ])->values()->all(),
        ];
    }

    private function authorize(): void
    {
        $permissions = app(PermissionService::class);
        foreach (['cn_packages.read', 'orders.read', 'orders.update'] as $permission) {
            $permissions->authorize(Auth::user(), $permission);
        }
    }

    private function requireReceivedTracking(CnPackage $package, ?OrderTracking $tracking): OrderTracking
    {
        if ($package->order?->service_order_kind === 'consignment') {
            throw new CnPackageInputException('Đơn ký gửi xác minh sản phẩm tại Ký gửi & dịch vụ kho; không liên kết nguồn mua hộ.', null, 'CN_PACKAGE_CONSIGNMENT_USE_RECEIPT');
        }
        if (! $package->received_at || $package->status !== 'matched' || ! $tracking
            || (string) $package->order_id !== (string) $tracking->order_id
            || strtoupper(trim((string) $package->tracking_number)) !== strtoupper(trim($tracking->tracking_number))) {
            throw new CnPackageInputException('Chỉ xác minh nguồn mua cho kiện đã nhận và khớp vận đơn.');
        }

        return $tracking;
    }

    private function linkedIds(OrderTracking $tracking): array
    {
        return $this->ids($tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->all());
    }

    private function ids(array $ids): array
    {
        return collect($ids)->map(fn ($id) => (string) $id)->unique()->sort(SORT_STRING)->values()->all();
    }

    private function variant($item): string
    {
        return implode(' / ', array_filter([$item?->color, $item?->size]));
    }
}
