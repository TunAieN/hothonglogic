<?php

namespace App\Services\Orders;

use App\Exceptions\CnPackageInputException;
use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CrossBorderRoute;
use App\Models\Order;
use App\Models\OrderCrossBorderService;
use App\Models\PartnerServiceOffering;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CrossBorderShipping
{
    public function enabled(): bool
    {
        return (bool) config('cross_border.enabled');
    }

    public function offerings(): Builder
    {
        return PartnerServiceOffering::query()->where('is_active', true)
            ->whereHas('partner', fn ($query) => $query->where('status', 'active'))
            ->whereHas('service', fn ($query) => $query->where('is_active', true))
            ->whereHas('route', fn ($query) => $query->where('status', 'active')
                ->whereHas('cnWarehouse', fn ($warehouse) => $warehouse->where('status', 'active'))
                ->whereHas('vnWarehouse', fn ($warehouse) => $warehouse->where('status', 'active')));
    }

    public function customerOptions(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return $this->offerings()->with(['service', 'route.vnWarehouse'])->get()
            ->filter(fn ($offering) => app(\App\Services\Shipping\ShippingRateService::class)->findExactCrossBorderRate((int) $offering->service_id, (int) $offering->route_id, ['warehouse_id' => $offering->route->vn_warehouse_id]) !== null)
            ->unique(fn ($offering) => $offering->route_id.':'.$offering->service_id)
            ->sortBy([['service.sort_order', 'asc'], ['route.code', 'asc']])->values()
            ->map(fn ($offering) => $offering->service->only(['id', 'code', 'name', 'description', 'eta_min_days', 'eta_max_days']) + [
                'route_id' => $offering->route_id, 'route_name' => $offering->route->name,
                'vn_warehouse_id' => $offering->route->vn_warehouse_id,
                'destination' => $offering->route->vnWarehouse->name,
            ])->all();
    }

    public function managedOrders(Collection $orderIds): Collection
    {
        $ids = $orderIds->filter()->unique()->values();

        return $ids->isNotEmpty() && Schema::hasTable('order_cross_border_services')
            ? OrderCrossBorderService::query()->whereIn('order_id', $ids)->pluck('order_id')
            : collect();
    }

    public function requestSelection(Order $order, ?int $accountId, array $input, ?int $staffId = null): void
    {
        if (! $this->enabled()) {
            abort_if(isset($input['cross_border_service_id']) || isset($input['cross_border_route_id']), 422, 'Lựa chọn dịch vụ Trung–Việt chưa được mở.');

            return;
        }

        $offering = $this->available((int) ($input['cross_border_service_id'] ?? 0), (int) ($input['cross_border_route_id'] ?? 0));
        abort_if(($input['delivery_method'] ?? null) === 'pickup_at_warehouse'
            && (int) ($input['vn_warehouse_id'] ?? 0) !== (int) $offering->route->vn_warehouse_id, 422, 'Dịch vụ không hỗ trợ kho nhận đã chọn.');

        $selection = new OrderCrossBorderService;
        $selection->forceFill([
            'order_id' => $order->id, 'service_id' => $offering->service_id,
            'status' => 'confirmed', 'selected_at' => now(), 'confirmed_at' => now(), 'confirmed_by' => $staffId, 'version' => 1,
        ])->save();
        $this->record($selection, 'cross_border_requested', null, $this->routeContext($offering), $staffId, $accountId);
    }

    public function staffUpdate(Order $order, int $actor, array $input): void
    {
        if ($input['action'] === 'confirm' && $order->crossBorderSelection?->status === 'confirmed' && $order->crossBorderSelection->version === (int) $input['version']) {
            return;
        }
        $this->transition($order, (int) $input['version'], function ($selection, $state, $order) use ($actor, $input) {
            if ($input['action'] === 'propose') {
                abort_unless(in_array($selection->status, ['requested', 'change_requested', 'confirmed'], true), 409, 'Lựa chọn này đã đóng.');
                $offering = $this->available((int) ($input['service_id'] ?? 0), (int) ($input['route_id'] ?? 0));
                $this->assertPickupDestination($order, $offering);
                abort_if($offering->service_id == $selection->service_id && $offering->route_id == $state['route_id'], 422, 'Hãy chọn dịch vụ hoặc tuyến thay thế.');
                $selection->forceFill(['status' => 'change_requested', 'note' => $input['reason'], 'confirmed_at' => null, 'confirmed_by' => null]);
                $this->record($selection, 'cross_border_change_proposed', $state, [
                    'route_id' => $state['route_id'], 'route_name' => $state['route_name'] ?? null,
                    'proposal' => $this->routeContext($offering) + ['service_id' => $offering->service_id, 'service_name' => $offering->service->name],
                ], $actor);

                return;
            }

            abort_unless($selection->status === 'requested', 409, 'Chỉ xác nhận lựa chọn đã được khách gửi. Khách cần đồng ý nếu có đề xuất thay thế.');
            $offering = $this->available((int) $selection->service_id, (int) $state['route_id']);
            $this->assertPickupDestination($order, $offering);
            $selection->forceFill(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $actor]);
            $this->record($selection, 'cross_border_confirmed', $state, $this->routeContext($offering), $actor);
        });
    }

    public function acceptProposal(Order $order, int $accountId, int $version): void
    {
        $this->transition($order, $version, function ($selection, $state, $order) use ($accountId) {
            abort_unless($selection->status === 'change_requested' && isset($state['proposal']), 409, 'Đề xuất thay thế đã thay đổi hoặc không còn hiệu lực.');
            $proposal = $state['proposal'];
            $offering = $this->available((int) $proposal['service_id'], (int) $proposal['route_id']);
            $this->assertPickupDestination($order, $offering);
            $selection->forceFill(['service_id' => $proposal['service_id'], 'status' => 'confirmed', 'selected_at' => now(), 'confirmed_at' => now(), 'confirmed_by' => null, 'note' => null]);
            $this->record($selection, 'cross_border_change_accepted', $state, $this->routeContext($offering), null, $accountId);
        });
    }

    public function present(Order $order, bool $staff = false): ?array
    {
        if (! $this->enabled() || ! ($selection = $order->crossBorderSelection()->with(['service', 'confirmer'])->first())) {
            return null;
        }

        $state = $this->state($selection);
        $options = $state['proposal'] ?? null;
        $present = [
            'id' => $selection->id,
            'service' => $selection->service?->only(['id', 'code', 'name', 'eta_min_days', 'eta_max_days']),
            'route_id' => $state['route_id'],
            'route_name' => CrossBorderRoute::query()->whereKey($state['route_id'])->value('name'),
            'status' => $selection->status, 'version' => $selection->version,
            'selected_at' => $selection->selected_at?->toISOString(), 'confirmed_at' => $selection->confirmed_at?->toISOString(),
            'reason' => $selection->note,
            'proposal' => $options ? collect($this->customerOptions())->first(fn ($option) => $option['id'] == $options['service_id'] && $option['route_id'] == $options['route_id']) : null,
        ];

        return $staff ? $present + [
            'confirmed_by' => $selection->confirmer?->name,
            'history' => $this->history($selection)->with('user:id,name')->get()->map(fn ($entry) => [
                'id' => $entry->id, 'action' => $entry->action, 'actor' => $entry->user?->name,
                'at' => $entry->created_at?->toISOString(), 'before' => $entry->before_data, 'after' => $entry->after_data,
            ]),
        ] : $present;
    }

    public function inherit(CnPackage $package): void
    {
        if (! $package->order_id || $package->service_locked_at
            || (! $this->enabled() && ! Schema::hasTable('order_cross_border_services'))) {
            return;
        }

        $selection = OrderCrossBorderService::query()->where('order_id', $package->order_id)->lockForUpdate()->first();
        if ($selection?->status !== 'confirmed') {
            if ($package->cross_border_service_id) {
                $package->forceFill(['cross_border_service_id' => null, 'service_snapshot' => null])->save();
            }

            return;
        }

        $this->classify($package, $selection, $this->state($selection, true));
    }

    private function transition(Order $order, int $version, callable $change): void
    {
        abort_unless($this->enabled(), 404);
        DB::transaction(function () use ($order, $version, $change) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            ConsignmentScope::assertUnfunded((int) $order->id);
            abort_if(in_array($order->status, ['cancelled', 'shipped', 'delivered', 'completed', 'refunded', 'returned'], true), 409, 'Đơn không còn ở trạng thái có thể sửa dịch vụ.');
            $selection = $order->crossBorderSelection()->lockForUpdate()->firstOrFail();
            abort_unless($selection->version === $version, 409, 'Lựa chọn đã thay đổi. Vui lòng tải lại đơn.');

            $packages = CnPackage::query()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->get();
            $ids = $packages->modelKeys();
            abort_if($packages->contains(fn ($package) => $package->service_locked_at)
                || ($ids !== [] && (DB::table('cn_batch_packages')->whereIn('cn_package_id', $ids)->lockForUpdate()->first()
                    || DB::table('vn_packages')->whereIn('cn_package_id', $ids)->lockForUpdate()->first())),
                409, 'Có kiện đã thuộc lô hoặc đã xuất. Cần xử lý lô trước khi thay đổi lựa chọn.');

            $state = $this->state($selection, true);
            $selection->version++;
            $change($selection, $state, $order);
            $next = $this->state($selection, true);
            foreach ($packages as $package) {
                if ($selection->status === 'confirmed' && $package->status === 'matched' && $package->received_at) {
                    $this->classify($package, $selection, $next);
                } elseif ($package->cross_border_service_id) {
                    $package->forceFill(['cross_border_service_id' => null, 'service_snapshot' => null])->save();
                }
            }
        }, 3);
    }

    private function classify(CnPackage $package, OrderCrossBorderService $selection, array $state): void
    {
        $service = $selection->service;
        $offering = $this->offerings()->where('service_id', $selection->service_id)->where('route_id', $state['route_id'])->with('route')->first();
        if (! $offering || (int) $offering->route->cn_warehouse_id !== (int) $package->warehouse_id) {
            throw new CnPackageInputException('Kho Trung Quốc của kiện không phù hợp với tuyến dịch vụ đã xác nhận.');
        }

        $package->forceFill(['cross_border_service_id' => $service->id, 'service_snapshot' => [
            'code' => $service->code, 'name' => $service->name,
            'selection_id' => $selection->id, 'selection_version' => $selection->version,
            'route_id' => $offering->route_id, 'vn_warehouse_id' => $offering->route->vn_warehouse_id,
        ]])->save();
    }

    private function available(int $service, int $route): PartnerServiceOffering
    {
        $offering = $this->offerings()->where('service_id', $service)->where('route_id', $route)->with(['route', 'service'])->first();
        abort_unless($offering, 422, 'Dịch vụ đã chọn không khả dụng trên tuyến này. Vui lòng xác nhận lựa chọn khác.');

        $rate = app(\App\Services\Shipping\ShippingRateService::class)->findExactCrossBorderRate($service, $route, ['warehouse_id' => $offering->route->vn_warehouse_id]);
        abort_unless($rate, 422, 'Chưa có bảng giá bán khả dụng cho dịch vụ và tuyến đã chọn.');

        return $offering;
    }

    private function routeContext(PartnerServiceOffering $offering): array
    {
        return ['route_id' => $offering->route_id, 'route_name' => $offering->route->name];
    }

    private function assertPickupDestination(Order $order, PartnerServiceOffering $offering): void
    {
        $checkout = $order->deliveryRequest;
        $warehouse = $checkout?->checkout_selection['warehouse']['id'] ?? null;
        abort_if($warehouse && (int) $warehouse !== (int) $offering->route->vn_warehouse_id, 422,
            'Tuyến dịch vụ không đến kho nhận đã chọn. Hãy xác nhận lại kho nhận với khách.');
    }

    private function history(OrderCrossBorderService $selection): Builder
    {
        return AuditLog::query()->where('entity_type', OrderCrossBorderService::class)->where('entity_id', $selection->id)->orderByDesc('id');
    }

    private function state(OrderCrossBorderService $selection, bool $lock = false): array
    {
        // The versioned audit entry carries route and proposal context without duplicating the current service row.
        $state = $this->history($selection)->where('after_data->version', $selection->version)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first()?->after_data;
        abort_unless(isset($state['route_id']), 409, 'Thiếu thông tin tuyến của lựa chọn. Vui lòng tải lại đơn hoặc liên hệ hỗ trợ.');

        return $state;
    }

    private function record(OrderCrossBorderService $selection, string $action, ?array $before, array $context, ?int $actor, ?int $account = null): void
    {
        $selection->save();
        $serviceName = $selection->service()->value('name');
        AuditLog::query()->create([
            'entity_type' => OrderCrossBorderService::class, 'entity_id' => $selection->id,
            'user_id' => $actor, 'action' => $action, 'created_at' => now(), 'before_data' => $before,
            'after_data' => $selection->only(['service_id', 'status', 'version', 'note', 'confirmed_by']) + $context
                + ['service_name' => $serviceName, 'customer_account_id' => $account, 'acceptance_source' => $account ? 'customer' : 'staff'],
        ]);
    }
}
