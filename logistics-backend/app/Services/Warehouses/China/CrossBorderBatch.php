<?php

namespace App\Services\Warehouses\China;

use App\Exceptions\CnPackageInputException;
use App\Models\CnBatch;
use App\Models\OrderCrossBorderService;
use App\Models\PartnerServiceOffering;
use App\Services\Orders\CrossBorderShipping;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CrossBorderBatch
{
    public function __construct(private readonly CrossBorderShipping $shipping) {}

    public function partnerActor(): bool
    {
        return Auth::user()?->role?->key === 'china_warehouse_partner';
    }

    public function assignments()
    {
        return DB::table('partner_user_warehouses')->where('user_id', Auth::id());
    }

    public function partnerOfferings(): Builder
    {
        return $this->shipping->offerings()->whereExists(
            $this->assignments()->selectRaw('1')->join('cross_border_routes as assigned_route', 'assigned_route.cn_warehouse_id', '=', 'partner_user_warehouses.cn_warehouse_id')
                ->whereColumn('partner_user_warehouses.partner_id', 'partner_service_offerings.partner_id')
                ->whereColumn('assigned_route.id', 'partner_service_offerings.route_id')
        );
    }

    public function partnerBatches(): Builder
    {
        return CnBatch::query()->whereNotNull('cross_border_service_id')->whereExists(
            $this->assignments()->selectRaw('1')->whereColumn('partner_id', 'cn_batches.logistics_partner_id')
                ->whereColumn('cn_warehouse_id', 'cn_batches.warehouse_id')
        );
    }

    public function assertScope(int $warehouse, int $partner): void
    {
        if (! $this->shipping->enabled() || ! $this->partnerActor() || ! $this->assignments()
            ->where('partner_id', $partner)->where('cn_warehouse_id', $warehouse)->lockForUpdate()->first()) {
            throw new CnPackageInputException('Bạn không có quyền thao tác với lô của đối tác hoặc kho này.', null, 'CN_BATCH_FORBIDDEN', 403);
        }
    }

    public function offering(int $warehouse, int $id): PartnerServiceOffering
    {
        if (! $this->shipping->enabled()) {
            throw new CnPackageInputException('Luồng gom lô theo dịch vụ đang tắt.');
        }

        $offering = $this->shipping->offerings()->with(['service', 'route'])
            ->whereHas('route', fn ($route) => $route->where('cn_warehouse_id', $warehouse))->lockForUpdate()->find($id);
        if (! $offering) {
            throw new CnPackageInputException('Đối tác, tuyến hoặc dịch vụ không khả dụng tại kho Trung Quốc này.');
        }

        return $offering;
    }

    public function hasPackageSelection(Collection $packages): bool
    {
        return $packages->contains(fn ($package) => $package->cross_border_service_id)
            || $this->shipping->managedOrders($packages->pluck('order_id'))->isNotEmpty();
    }

    public function assertPackages(CnBatch $batch, Collection $packages): void
    {
        app(ConsignmentDispatch::class)->assertBatchScope($batch, $packages);
        if (! $batch->cross_border_service_id) {
            if ($this->hasPackageSelection($packages)) {
                throw new CnPackageInputException('Kiện có lựa chọn Trung–Việt phải được gom vào lô theo dịch vụ. Hãy tách khỏi các kiện cũ.');
            }

            return;
        }

        $offering = $this->shipping->offerings()->with('service')
            ->where('partner_id', $batch->logistics_partner_id)->where('route_id', $batch->cross_border_route_id)
            ->where('service_id', $batch->cross_border_service_id)
            ->whereHas('route', fn ($route) => $route->where('cn_warehouse_id', $batch->warehouse_id)->where('vn_warehouse_id', $batch->destination_warehouse_id))
            ->first();
        if (! $offering || $offering->service->code !== $batch->shipping_type) {
            throw new CnPackageInputException('Tuyến, kho đích, đối tác hoặc loại dịch vụ của lô không còn khả dụng.');
        }

        $selections = OrderCrossBorderService::query()->whereIn('order_id', $packages->pluck('order_id')->filter()->unique())
            ->get()->keyBy('order_id');
        foreach ($packages as $package) {
            $label = $package->tracking_number ?: '#'.$package->id;
            $selection = $selections->get($package->order_id);
            if (! $package->cross_border_service_id || ! $package->service_snapshot
                || $selection?->status !== 'confirmed'
                || (int) $selection->id !== (int) ($package->service_snapshot['selection_id'] ?? 0)
                || $selection->version !== (int) ($package->service_snapshot['selection_version'] ?? 0)) {
                throw new CnPackageInputException("Kiện {$label} chưa có dịch vụ đã xác nhận. Hãy tách kiện này ra khỏi lô.");
            }
            if ((int) $package->cross_border_service_id !== (int) $selection->service_id
                || (int) $package->cross_border_service_id !== (int) $batch->cross_border_service_id
                || (int) ($package->service_snapshot['route_id'] ?? 0) !== (int) $batch->cross_border_route_id
                || (int) ($package->service_snapshot['vn_warehouse_id'] ?? 0) !== (int) $batch->destination_warehouse_id) {
                throw new CnPackageInputException("Kiện {$label} khác dịch vụ, tuyến hoặc kho đích. Hãy lọc và tách kiện thành lô phù hợp.");
            }
        }
    }

    public function assertDispatchFields(CnBatch $batch, array $fields): void
    {
        if ($batch->cross_border_service_id && (
            (isset($fields['destination_warehouse_id']) && (int) $fields['destination_warehouse_id'] !== (int) $batch->destination_warehouse_id)
            || (isset($fields['shipping_type']) && $fields['shipping_type'] !== $batch->shipping_type)
        )) {
            throw new CnPackageInputException('Kho đích và dịch vụ phải khớp với tuyến đã chốt của lô.');
        }
    }

    public function assertNoManualFreight(CnBatch $batch, array $fields): void
    {
        if ($batch->cross_border_service_id && array_key_exists('freight_cost', $fields) && $fields['freight_cost'] !== null) {
            throw new CnPackageInputException('Lô Trung–Việt sử dụng giá vốn theo bảng giá đối tác; không được nhập chi phí vận chuyển thủ công.', 'freight_cost');
        }
    }
}
