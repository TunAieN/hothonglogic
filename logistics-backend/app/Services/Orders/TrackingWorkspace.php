<?php

namespace App\Services\Orders;

use App\GraphQL\Resolvers\OrderResolver;
use App\GraphQL\Resolvers\CnPackageResolver;
use App\Models\{AuditLog, OrderTracking, Shipment};
use App\Services\Auth\PermissionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/** Read projection over the existing order and warehouse records. No provider calls. */
final class TrackingWorkspace
{
    public function __construct(private readonly PermissionService $permissions) {}

    private function allowed(string $permission): bool
    {
        return $this->permissions->allows(Auth::user(), $permission);
    }

    private function query(array $filter)
    {
        $vn = ($filter['kind'] ?? 'cn') === 'vn';
        $this->permissions->authorize(Auth::user(), $vn ? 'shipping_tasks.read' : 'orders.read');
        $q = $vn ? Shipment::query() : OrderTracking::query();
        $term = preg_replace('/\s+/u', ' ', trim($filter['search'] ?? ''));
        if ($term !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
            $q->where(function ($w) use ($pattern, $vn, $term) {
                $w->whereRaw("tracking_number LIKE ? ESCAPE '!'", [$pattern]);
                if ($vn) {
                    $w->orWhereRaw("carrier_order_id LIKE ? ESCAPE '!'", [$pattern]);
                    if ($this->allowed('orders.read')) $w->orWhereHas('deliveryRequest.order', fn ($r) => $r->whereRaw("order_code LIKE ? ESCAPE '!'", [$pattern]));
                } else {
                    $w->orWhereHas('order', fn ($r) => $r->whereRaw("order_code LIKE ? ESCAPE '!'", [$pattern]));
                    $w->orWhereHas('taobaoPurchaseOrders', fn ($r) => $r->whereRaw("external_order_code LIKE ? ESCAPE '!'", [$pattern]));
                    if ($this->allowed('customers.read')) $w->orWhereHas('order.customer', fn ($r) => $r->where(fn ($c) => $c->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("code LIKE ? ESCAPE '!'", [$pattern])));
                    if ($this->allowed('cn_packages.read')) $w->orWhereHas('packages', function ($r) use ($term, $pattern) {
                        if (ctype_digit($term)) $r->whereKey($term); else $r->whereRaw("tracking_number LIKE ? ESCAPE '!'", [$pattern]);
                    });
                    if ($this->allowed('cn_batches.read')) $w->orWhereHas('packages.batches', fn ($r) => $this->batchScope($r)->whereRaw("batch_code LIKE ? ESCAPE '!'", [$pattern]));
                }
            });
        }
        foreach (['created_from' => '>=', 'created_to' => '<='] as $key => $op) if (! empty($filter[$key])) $q->where('created_at', $op, $filter[$key].($key === 'created_to' ? ' 23:59:59' : ' 00:00:00'));
        if (! empty($filter['carrier'])) $q->where($vn ? 'carrier_code' : 'carrier', $filter['carrier']);
        if (! empty($filter['status'])) $q->where('status', $filter['status']);
        if (! $vn) {
            if (Schema::hasColumn('orders', 'service_order_kind')) {
                $q->whereHas('order', function ($order) use ($filter) {
                    app(CnPackageResolver::class)->scopeReadableConsignments($order, trackingWorkspace: true);
                    if (isset($filter['order_kind'])) {
                        $order->where(function ($type) use ($filter) {
                            $type->where('service_order_kind', $filter['order_kind']);
                            if ($filter['order_kind'] === 'purchase') $type->orWhereNull('service_order_kind');
                        });
                    }
                });
            } elseif (($filter['order_kind'] ?? null) === 'consignment') {
                $q->whereRaw('1 = 0');
            }
            if (isset($filter['has_issue'])) {
                $this->permissions->authorize(Auth::user(), 'cn_packages.read');
                $this->permissions->authorize(Auth::user(), 'vn_warehouse.read');
                $relation = $filter['has_issue'] ? 'whereHas' : 'whereDoesntHave';
                $q->$relation('packages.vnPackages', fn ($r) => $r->whereIn('inspection_status', ['damaged', 'missing', 'extra', 'mismatched']));
            }
            if (! empty($filter['platform'])) $q->whereHas('taobaoPurchaseOrders', fn ($r) => $r->where('platform', $filter['platform']));
            if (! empty($filter['warehouse_id'])) {
                $this->permissions->authorize(Auth::user(), 'cn_packages.read');
                $q->where(function ($tracking) use ($filter) {
                    $tracking->whereHas('packages', fn ($r) => $r->where('warehouse_id', $filter['warehouse_id']));
                    if (Schema::hasTable('order_consignment_details')) {
                        $tracking->orWhereHas('order.consignmentDetail', fn ($r) => $r->where('cn_warehouse_id', $filter['warehouse_id']));
                    }
                });
            }
            if (! empty($filter['reconciliation'])) {
                $this->permissions->authorize(Auth::user(), 'cn_packages.read');
                $q->whereHas('packages', fn ($r) => $r->where('status', $filter['reconciliation']));
            }
        }
        return $q;
    }

    private function stageQuery($q, string $stage): void
    {
        if ($stage === 'waiting_cn') $q->whereDoesntHave('packages', fn ($p) => $p->whereNotNull('received_at'))
            ->whereDoesntHave('order', fn ($order) => $order->where('order_code', 'like', ConsignmentPilot::PREFIX.'%'));
        if ($stage === 'received_cn') $q->whereHas('packages', fn ($p) => $p->whereNotNull('received_at'));
        if ($stage === 'transit') $q->whereHas('packages.batches', fn ($b) => $this->batchScope($b)->where('cn_batches.status', 'exporting')->whereNotNull('departed_at'));
        if ($stage === 'received_vn') $q->whereHas('packages.vnPackages', fn ($p) => $p->whereNotNull('received_at'));
    }

    public function options(): array
    {
        $this->permissions->authorize(Auth::user(), 'orders.read');
        return ['warehouses' => $this->allowed('cn_packages.read') ? \App\Models\CnWarehouse::orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->all() : []];
    }

    private function batchScope($q)
    {
        $assignments = config('cn_warehouse.batch_warehouse_assignments', []);
        if (array_key_exists(Auth::id(), $assignments)) $q->whereIn('cn_batches.warehouse_id', $assignments[Auth::id()]);
        return $q;
    }

    private function eager(bool $vn, bool $detail = false): array
    {
        if ($vn) {
            $relations = ['deliveryRequest:id,order_id,shipping_task_id', 'deliveryRequest.shippingTask:id,task_code'];
            if ($this->allowed('orders.read')) $relations[] = 'deliveryRequest.order:id,order_code,status';
            if ($detail) $relations[] = 'trackingEvents';
            return $relations;
        }
        $orderFields = 'order:id,order_code,status,customer_id';
        if (Schema::hasColumn('orders', 'service_order_kind')) $orderFields .= ',service_order_kind';
        $relations = [$orderFields, 'taobaoPurchaseOrders:id,order_id,external_order_code,platform,status',
            'packages:id,order_tracking_id,warehouse_id,received_at', 'trackingItems:id,order_tracking_id,order_item_id,quantity'];
        if ($this->allowed('customers.read')) $relations[] = 'order.customer:id,code,name';
        if ($detail) {
            $relations[] = 'trackingItems.orderItem';
            $relations[] = 'taobaoPurchaseOrders.items';
            $relations[] = 'order.purchaseAssignment.owner:id,name';
        }
        if ($this->allowed('cn_packages.read')) {
            if (Schema::hasTable('order_consignment_details')) $relations[] = 'order.consignmentDetail.cnWarehouse:id,name';
            $relations['packages'] = fn ($r) => $r->with('warehouse:id,name');
            if ($detail) $relations[] = 'packages.receiver:id,name';
            if ($this->allowed('cn_batches.read')) $relations['packages.batches'] = fn ($r) => $this->batchScope($r)->select('cn_batches.id', 'batch_code', 'status', 'departed_at', 'arrived_at');
            if ($this->allowed('vn_warehouse.read')) $relations[] = 'packages.vnPackages.receipt.warehouse:id,name';
        }
        return $relations;
    }

    public function listing(array $args): array
    {
        $filter = $args['filter'] ?? [];
        validator($filter, ['kind' => ['in:cn,vn'], 'order_kind' => ['in:purchase,consignment'], 'search' => ['nullable','string','max:120'], 'created_from' => ['nullable','date_format:Y-m-d'], 'created_to' => ['nullable','date_format:Y-m-d']])->validate();
        $page = max(1, min(100000, (int) ($args['page'] ?? 1)));
        $first = max(1, min(100, (int) ($args['first'] ?? 20)));
        $vn = ($filter['kind'] ?? 'cn') === 'vn';
        $query = $this->query($filter);
        $milestones = [];
        if (! $vn && $this->allowed('cn_packages.read')) {
            $stages = ['waiting_cn', 'received_cn'];
            if ($this->allowed('cn_batches.read')) $stages[] = 'transit';
            if ($this->allowed('vn_warehouse.read')) $stages[] = 'received_vn';
            foreach ($stages as $stage) {
                $stageQ = clone $query;
                $this->stageQuery($stageQ, $stage);
                $milestones[] = ['status' => $stage, 'total' => $stageQ->count()];
            }
        }
        $total = (clone $query)->count();
        $stats = (clone $query)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->get()->map(fn ($r) => ['status' => $r->status, 'total' => (int) $r->aggregate])->all();
        $sort = ($args['sort'] ?? '') === 'updated_at' ? 'updated_at' : 'created_at';
        $rows = $query->with($this->eager($vn))->orderByDesc($sort)->orderByDesc('id')->offset(($page - 1) * $first)->limit($first)->get();
        return ['items' => $rows->map(fn ($r) => $this->row($r, $vn))->all(), 'total' => $total, 'page' => $page, 'statistics' => $stats, 'milestones' => $milestones];
    }

    private function row($r, bool $vn): array
    {
        $order = $vn ? ($this->allowed('orders.read') ? $r->deliveryRequest?->order : null) : $r->order;
        $warehouse = ! $vn && $this->allowed('cn_packages.read') ? $r->packages->map(fn ($p) => $p->warehouse?->name)->filter()->unique()->implode(', ') : null;
        $consignment = ! $vn && $order?->service_order_kind === 'consignment';
        if (! $warehouse && $consignment && $order->relationLoaded('consignmentDetail')) {
            $warehouse = $order->consignmentDetail?->cnWarehouse?->name;
        }
        return ['id' => $r->id, 'kind' => $vn ? 'vn' : 'cn', 'code' => $r->tracking_number ?? $r->carrier_order_id ?? (string) $r->id,
            'carrier' => $vn ? $r->carrier_code : $r->carrier, 'status' => $r->status, 'order_id' => $order?->id, 'order_code' => $order?->order_code,
            'order_kind' => ! $vn && $order ? ($consignment ? 'consignment' : 'purchase') : null,
            'receiving_blocked' => $consignment && ConsignmentPilot::archived($order),
            'customer' => ! $vn && $this->allowed('customers.read') ? $order?->customer?->name : null,
            'purchases' => $vn ? [] : $r->taobaoPurchaseOrders->map(fn ($p) => ['id' => $p->id, 'code' => $p->external_order_code, 'platform' => $p->platform])->all(),
            'quantity' => $vn ? null : $r->trackingItems->sum('quantity'), 'warehouse' => $warehouse,
            'capabilities' => $vn ? ['can_edit' => false, 'can_delete' => false, 'edit_reason' => 'Xử lý tại module giao nhận.', 'delete_reason' => 'Không xóa GHN tại đây.'] : app(OrderResolver::class)->trackingCapabilities($r),
            'created_at' => (string) $r->created_at, 'updated_at' => (string) $r->updated_at];
    }

    public function detail(array $args): array
    {
        $vn = ($args['kind'] ?? 'cn') === 'vn';
        abort_unless(in_array($args['kind'] ?? 'cn', ['cn','vn'], true), 422, 'Loại vận đơn không hợp lệ.');
        $r = $this->query(['kind' => $vn ? 'vn' : 'cn'])->with($this->eager($vn, true))->findOrFail($args['id']);
        $data = $this->row($r, $vn);
        $data['revision'] = $vn ? null : app(OrderResolver::class)->trackingRevision($r);
        $data['note'] = $vn ? null : $r->note;
        $data['capabilities'] = $vn ? ['can_edit' => false, 'can_delete' => false, 'edit_reason' => 'Xử lý vận đơn Việt Nam tại module giao nhận.', 'delete_reason' => 'Không xóa hoặc hủy GHN tại đây.'] : app(OrderResolver::class)->trackingCapabilities($r);
        $data['allocations'] = [];
        $data['facts'] = [];
        $data['events'] = [];
        $data['links'] = [];
        $fact = function ($label, $value) use (&$data) { if ($value !== null && $value !== '') $data['facts'][] = ['label' => $label, 'value' => (string) $value]; };
        $event = function ($title, $time, $source, $actor = null) use (&$data) { if ($time) $data['events'][] = ['title' => $title, 'time' => (string) $time, 'source' => $source, 'actor' => $actor]; };
        $link = function ($code, $route) use (&$data) { $data['links'][] = ['code' => (string) $code, 'route' => $route]; };
        $event('Khai báo mã vận đơn', $r->created_at, $vn ? 'shipments' : 'order_trackings');
        if ($data['order_id']) $link($data['order_code'], '/orders/show/'.$data['order_id']);
        if ($vn) {
            foreach ($r->trackingEvents as $e) $event($e->description ?: $e->internal_status ?: $e->carrier_status, $e->occurred_at, $e->source ?: 'shipment_tracking_events');
            if ($r->deliveryRequest?->shipping_task_id) $link('Nhiệm vụ giao hàng', '/shipping/tasks/'.$r->deliveryRequest->shipping_task_id);
        } else {
            $fact('Trạng thái đơn hàng', $r->order?->status);
            $fact('Nhân viên mua hàng', $r->order?->purchaseAssignment?->owner?->name);
            $declaredProducts = $data['order_kind'] === 'consignment'
                ? collect(app(ConsignmentDeclarationItems::class)->trackingProducts($r))->keyBy('id') : collect();
            foreach ($r->trackingItems as $allocation) {
                $item = $allocation->orderItem;
                $declared = $declaredProducts->get($allocation->order_item_id, []);
                $purchases = $r->taobaoPurchaseOrders->filter(fn ($p) => $p->items->contains('order_item_id', $allocation->order_item_id));
                $data['allocations'][] = ['id' => $allocation->id, 'order_item_id' => $allocation->order_item_id, 'name' => $item?->product_name ?? 'Sản phẩm không còn khả dụng', 'image' => $item?->product_image,
                    'sku' => $declared['sku'] ?? $item?->sku, 'variant' => implode(' / ', array_filter([$item?->color, $item?->size])), 'ordered' => $item?->quantity,
                    'purchased' => $purchases->where('status', 'confirmed')->flatMap->items->where('order_item_id', $allocation->order_item_id)->sum('quantity'), 'quantity' => $allocation->quantity,
                    'purchase_codes' => $purchases->pluck('external_order_code')->implode(', ')];
            }
            if ($this->allowed('cn_packages.read')) foreach ($r->packages as $p) {
                $link('Kiện TQ #'.$p->id, '/china-warehouse?package='.$p->id);
                $fact('Kho TQ · kiện #'.$p->id, $p->warehouse?->name);
                $fact('Đối chiếu · kiện #'.$p->id, $p->status);
                $fact('Khối lượng · kiện #'.$p->id, $p->weight === null ? null : $p->weight.' kg');
                $fact('Kích thước · kiện #'.$p->id, implode(' × ', array_filter([$p->actual_length, $p->actual_width, $p->actual_height], fn ($v) => $v !== null)));
                $event('Tiếp nhận kiện #'.$p->id.' tại kho Trung Quốc', $p->received_at, 'cn_packages', $p->receiver?->name);
                if ($this->allowed('cn_batches.read')) foreach ($p->batches as $b) {
                    $link($b->batch_code, '/cn-batches?batch='.$b->id);
                    $event('Xuất kho TQ · '.$b->batch_code, $b->departed_at, 'cn_batches');
                    $event('Lô đến Việt Nam · '.$b->batch_code, $b->arrived_at, 'cn_batches');
                }
                if ($this->allowed('vn_warehouse.read')) foreach ($p->vnPackages as $v) {
                    $link('Kiện VN #'.$v->id, '/vietnam-warehouse?package='.$v->id);
                    $fact('Kho VN · kiện #'.$v->id, $v->receipt?->warehouse?->name);
                    $fact('Kiểm hàng VN · kiện #'.$v->id, $v->inspection_status);
                    $event('Tiếp nhận kiện #'.$v->id.' tại Việt Nam', $v->received_at, 'vn_packages');
                    $event('Phát hiện sự cố kiện #'.$v->id, $v->error_detected_at, 'vn_packages');
                }
            }
            // Do not serialize before/after audit payloads: they can contain hidden business data.
            foreach (AuditLog::where('entity_type', OrderTracking::class)->where('entity_id', $r->id)->with('user:id,name')->orderByDesc('id')->limit(100)->get() as $audit) {
                $event($audit->action, $audit->created_at, 'audit_logs', $audit->user?->name);
            }
        }
        usort($data['events'], fn ($a, $b) => strcmp($b['time'], $a['time']));
        return $data;
    }
}
