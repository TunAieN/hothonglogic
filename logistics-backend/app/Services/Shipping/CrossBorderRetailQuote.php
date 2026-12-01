<?php

namespace App\Services\Shipping;

use App\Models\VnPackage;
use Brick\Math\BigDecimal;

final class CrossBorderRetailQuote
{
    public function __construct(private readonly ShippingRateService $rates) {}

    public function forPackage(VnPackage $package, string $date): array
    {
        $china = $package->cnPackage;
        $snapshot = $china?->service_snapshot;
        $service = (int) $china?->cross_border_service_id;
        $route = (int) ($snapshot['route_id'] ?? 0);
        $destination = (int) $package->receipt?->vn_warehouse_id;
        $batch = $package->cnBatch;
        $selection = $china?->order?->crossBorderSelection;
        abort_unless($service && $route && $destination && $china->service_locked_at && $batch
            && $selection?->status === 'confirmed' && (int) $selection->service_id === $service
            && (int) $selection->id === (int) ($snapshot['selection_id'] ?? 0)
            && $selection->version === (int) ($snapshot['selection_version'] ?? 0)
            && (int) $batch->id === (int) $package->receipt?->cn_batch_id
            && (int) $batch->cross_border_service_id === $service && (int) $batch->cross_border_route_id === $route
            && (int) $batch->destination_warehouse_id === $destination && (int) ($snapshot['vn_warehouse_id'] ?? 0) === $destination
            && filled($snapshot['name'] ?? null) && $batch->shipping_type === ($snapshot['code'] ?? null)
            && $batch->packages()->where('cn_packages.id', $china->id)->exists(),
            422, 'Kiện '.$package->tracking_number_snapshot.' chưa khóa đúng dịch vụ, tuyến và kho nhận Trung–Việt.');

        $actual = CrossBorderWeight::kg($package->getRawOriginal('actual_weight'));
        $volume = CrossBorderWeight::volumetric($package->getRawOriginal());
        $weight = BigDecimal::max($actual, $volume);
        abort_if($weight->isGreaterThan('9999999.999'), 422, 'Cân tính phí vượt giới hạn lưu trữ.');

        $group = $china->order?->customer?->vip_group;
        $fee = $this->rates->calculateCrossBorderFee($weight, $service, $route, [
            'date' => $date, 'warehouse_id' => $destination, 'customer_type' => $group,
        ]);
        $fee['rate_snapshot'] += [
            'service_id' => $service, 'service_code' => $snapshot['code'], 'service_name' => $snapshot['name'],
            'route_id' => $route, 'vn_warehouse_id' => $destination, 'customer_type' => $group,
            'selection_version' => $snapshot['selection_version'],
            'actual_weight' => (string) $actual, 'volumetric_weight' => (string) $volume, 'volumetric_divisor' => 6000,
        ];

        return $fee + ['actual_weight' => (string) $actual, 'volumetric_weight' => (string) $volume, 'chargeable_weight' => (string) $weight,
            'service_code_snapshot' => $snapshot['code'], 'service_name_snapshot' => $snapshot['name']];
    }
}
