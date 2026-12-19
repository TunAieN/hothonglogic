<?php

namespace App\Services\Customer;

use App\Models\{CnBatch, CnPackage};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class CustomerCustomsJourney
{
    public const LABELS = [
        'export_customs_processing' => 'Đang làm thủ tục xuất khẩu',
        'export_customs_cleared' => 'Đã thông quan xuất khẩu',
        'international_in_transit' => 'Đang vận chuyển quốc tế',
        'import_customs_processing' => 'Đang làm thủ tục nhập khẩu',
        'import_customs_cleared' => 'Đã thông quan nhập khẩu',
        'vn_warehouse_in_transit' => 'Đang vận chuyển về kho Việt Nam',
    ];

    public static function relation(string $batch): array
    {
        if (! Schema::hasColumn('partner_transport_events', 'request_key')) return [];

        return [$batch.'.partnerTransportEvents' => fn ($query) => $query
            ->select('id', 'cn_batch_id', 'event_code', 'occurred_at', 'created_at', 'updated_at')
            ->whereNotNull('request_key')->whereNotNull('occurred_at')->whereIn('event_code', array_keys(self::LABELS))
            ->orderBy('occurred_at')->orderBy('id')];
    }

    public static function events(?CnBatch $batch): Collection
    {
        if (! $batch?->relationLoaded('partnerTransportEvents')) return collect();

        return $batch->partnerTransportEvents->filter(fn ($event) => $event->occurred_at
            && ! $event->occurred_at->isFuture() && isset(self::LABELS[$event->event_code]));
    }

    public function package(CnPackage $package): array
    {
        $batch = $package->currentBatchPackage?->batch;
        $events = self::events($batch);
        $latest = $batch?->journey_status
            ? $events->last(fn ($event) => $event->event_code === $batch->journey_status)
            : $events->last();
        $received = $package->vnPackages->filter(fn ($entry) => $entry->received_at && ! $entry->received_at->isFuture()
            && (! $batch || ! $entry->cn_batch_id || (int) $entry->cn_batch_id === (int) $batch->id))
            ->sortByDesc('received_at')->first();
        if ($received) {
            $status = ['key' => 'vn_received', 'label' => 'Kho Việt Nam đã nhận kiện', 'occurred_at' => $received->received_at->toISOString()];
        } elseif ($latest) {
            $status = ['key' => $latest->event_code, 'label' => self::LABELS[$latest->event_code], 'occurred_at' => $latest->occurred_at->toISOString()];
        } elseif ($batch?->departed_at) {
            $status = ['key' => 'batch_departed', 'label' => 'Đã xuất kho Trung Quốc', 'occurred_at' => $batch->departed_at->toISOString()];
        } else {
            $status = ['key' => 'recorded', 'label' => 'Đã ghi nhận kiện', 'occurred_at' => null];
        }

        return $status + ['package_id' => (int) $package->id,
            'tracking_number' => $package->tracking_number ?: ($package->relationLoaded('orderTracking') ? $package->orderTracking?->tracking_number : null),
            'batch_code' => $batch?->batch_code, 'received_vn' => $received !== null,
            'import_cleared' => $events->contains('event_code', 'import_customs_cleared')];
    }

    public function forOrders(Collection $orders, int $customerId, bool $detailed = false): array
    {
        $ids = $orders->filter(fn ($order) => (int) $order->customer_id === $customerId)->pluck('id')->all();
        if ($ids === []) return [];

        $ordersById = array_fill_keys($ids, []);
        $packages = app(CustomerLogisticsService::class)->ownedPackagesQuery($customerId)
            ->where(fn (Builder $query) => $query->whereIn('order_id', $ids)
                ->orWhereHas('orderTracking', fn (Builder $tracking) => $tracking->whereIn('order_id', $ids))
                ->orWhereHas('packageItems.orderItem', fn (Builder $item) => $item->whereIn('order_id', $ids)))
            ->with(['orderTracking:id,order_id,tracking_number', 'packageItems.orderItem:id,order_id', 'vnPackages',
                'currentBatchPackage.batch', ...self::relation('currentBatchPackage.batch')])->get();

        foreach ($packages as $package) {
            $linkedOrders = $package->packageItems->pluck('orderItem.order_id')
                ->push($package->order_id, $package->orderTracking?->order_id)->filter()->unique()->intersect($ids);
            $stage = $this->package($package);
            if ($detailed) {
                $stage['events'] = self::events($package->currentBatchPackage?->batch)->map(fn ($event) => [
                    'key' => $event->event_code, 'label' => self::LABELS[$event->event_code],
                    'occurred_at' => $event->occurred_at->toISOString(),
                ])->values()->all();
            }
            foreach ($linkedOrders as $id) $ordersById[$id][] = $stage;
        }

        return array_map(static fn (array $rows) => [
            'packages' => $rows, 'package_count' => count($rows),
            'received_vn_count' => count(array_filter($rows, fn ($row) => $row['received_vn'])),
            'import_cleared_count' => count(array_filter($rows, fn ($row) => $row['import_cleared'])),
        ], $ordersById);
    }
}
