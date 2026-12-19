<?php

namespace App\Services\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Warehouse movements from dated receipts and confirmations, independent of payment eligibility. */
final class DashboardWarehouseReporting
{
    public function china(Builder $packages, FinancialReportScope $period): array
    {
        $departures = DB::table('cn_batch_packages as link')->join('cn_batches as b', 'b.id', '=', 'link.cn_batch_id')
            ->whereIn('b.status', ['exporting', 'arrived_vn', 'completed'])
            ->groupBy('link.cn_package_id')->selectRaw('link.cn_package_id, MIN(b.handed_over_at) confirmed_at,
                MIN(CASE WHEN b.status IN (\'arrived_vn\',\'completed\') THEN b.arrived_at END) known_away_at');
        $receivedInVietnam = DB::table('vn_packages')->whereNotNull('cn_package_id')->whereNotNull('received_at')
            ->selectRaw('cn_package_id, MIN(received_at) AS arrived')->groupBy('cn_package_id');

        // A dated VN receipt proves the CN exit occurred by that time but does
        // not establish its date or which side of a prior cutoff it belongs to.
        $members = (clone $packages)->whereNotNull('cn_packages.received_at')->where('cn_packages.received_at', '<', $period->until)
            ->leftJoinSub($departures, 'dispatch', 'dispatch.cn_package_id', '=', 'cn_packages.id')
            ->leftJoinSub($receivedInVietnam, 'arrival', 'arrival.cn_package_id', '=', 'cn_packages.id')
            ->selectRaw('cn_packages.warehouse_id, cn_packages.received_at,
                dispatch.confirmed_at, COALESCE(arrival.arrived, dispatch.known_away_at) known_away_at,
                (dispatch.cn_package_id IS NOT NULL OR arrival.cn_package_id IS NOT NULL) AS exit_evidence');
        $rows = DB::query()->fromSub($members, 'p')->leftJoin('cn_warehouses as w', 'w.id', '=', 'p.warehouse_id')
            ->groupBy('p.warehouse_id', 'w.name', 'w.address')->selectRaw('p.warehouse_id, w.name, w.address,
                SUM(p.received_at >= ?) AS inbound,
                SUM(p.received_at < ? AND NOT (COALESCE(p.confirmed_at, p.known_away_at, ?) < ?)) AS opening,
                SUM(NOT (COALESCE(p.confirmed_at, p.known_away_at, ?) < ?)) AS inventory,
                SUM(p.received_at < ? AND p.exit_evidence AND p.confirmed_at IS NULL
                    AND (p.known_away_at IS NULL OR p.known_away_at >= ?)) AS opening_unknown,
                SUM(p.exit_evidence AND p.confirmed_at IS NULL
                    AND (p.known_away_at IS NULL OR p.known_away_at >= ?)) AS inventory_unknown',
                [$period->from, $period->from, $period->until, $period->from, $period->until, $period->until,
                    $period->from, $period->from, $period->until])->orderBy('w.name')->get();

        return $this->rows($rows, 'CN');
    }

    public function vietnam(Builder $packages, FinancialReportScope $period): array
    {
        $members = (clone $packages)->leftJoin('vn_batch_receipts as r', 'r.id', '=', 'vn_packages.vn_batch_receipt_id')
            ->whereNotNull('vn_packages.received_at')->where('vn_packages.received_at', '<', $period->until)
            ->selectRaw('vn_packages.id, r.vn_warehouse_id AS warehouse_id, vn_packages.received_at');

        $attempts = DB::table('export_items')->selectRaw('export_id, vn_package_id, created_at AS reserved_at, NULL AS released_at')
            ->unionAll(DB::table('collection_released_exports')->select('export_id', 'vn_package_id', 'reserved_at', 'released_at'));
        $manual = DB::table('audit_logs as event')->join('shipping_tasks as task', 'task.id', '=', 'event.entity_id')
            ->whereIn('event.entity_type', ['ShippingTask', \App\Models\ShippingTask::class])
            ->whereIn('event.after_data->from', ['created', 'preparing'])
            ->where(fn (Builder $q) => $q->where(fn (Builder $handover) => $handover
                ->where('event.action', 'update_shipping_task_status')->where('event.after_data->to', 'in_transit')
                ->where('task.delivery_method', '!=', 'warehouse_pickup'))
                ->orWhereIn('event.after_data->carrier_status', ['picked', 'storing', 'transporting', 'sorting', 'delivering', 'delivered']))
            ->selectRaw('event.entity_id AS task_id, event.created_at AS left_at');
        $carrier = DB::table('ghn_staging_dispatches as g')->join('shipment_tracking_events as event', 'event.shipment_id', '=', 'g.shipment_id')
            ->whereIn('event.source', ['ghn_staging_lookup', 'ghn_staging_webhook'])
            ->whereIn('event.carrier_status', ['picked', 'storing', 'transporting', 'sorting', 'delivering', 'delivered'])
            ->selectRaw('g.shipping_task_id AS task_id, event.occurred_at AS left_at');
        $handover = DB::table('payment_collection_authorizations')->whereNotNull('shipping_task_id')->whereNotNull('handed_over_at')
            ->selectRaw('shipping_task_id AS task_id, handed_over_at AS left_at')
            ->unionAll($manual)->unionAll($carrier)
            ->unionAll(DB::table('audit_logs')->where('entity_type','ShippingTask')->where('action','pickup_handover_completed')
                ->selectRaw('entity_id AS task_id, created_at AS left_at'));
        $confirmed = DB::query()->fromSub($handover, 'h')->groupBy('task_id')->selectRaw('task_id, MIN(left_at) AS left_at');

        $exports = DB::query()->fromSub($attempts, 'a')
            ->join('exports as e', 'e.id', '=', 'a.export_id')->leftJoin('shipping_tasks as t', 't.id', '=', 'e.shipping_task_id')
            ->leftJoinSub($confirmed, 'h', 'h.task_id', '=', 't.id')
            ->selectRaw('a.vn_package_id, a.reserved_at, a.released_at, h.left_at,
                (e.status IN (\'in_transit\',\'delivered\',\'returned\',\'returning\',\'delivery_failed\',\'partially_delivered\')
                    AND COALESCE(t.status, \'\') != \'cancelled\') AS exit_evidence');
        $movement = DB::query()->fromSub($exports, 'x')->groupBy('x.vn_package_id')
            ->selectRaw('x.vn_package_id,
                SUM(CASE WHEN left_at < ? THEN 1 - (released_at IS NOT NULL AND released_at < ?) ELSE 0 END) AS out_opening,
                SUM(CASE WHEN left_at < ? THEN 1 - (released_at IS NOT NULL AND released_at < ?) ELSE 0 END) AS out_closing,
                SUM(left_at IS NOT NULL AND released_at >= ? AND released_at < ? AND released_at >= left_at) AS returned,
                SUM(left_at IS NULL AND exit_evidence AND (reserved_at < ? OR reserved_at IS NULL)) AS opening_unknown,
                SUM(left_at IS NULL AND exit_evidence AND (reserved_at < ? OR reserved_at IS NULL)) AS inventory_unknown',
                [$period->from, $period->from, $period->until, $period->until, $period->from, $period->until, $period->from, $period->until]);
        $rows = DB::query()->fromSub($members, 'p')->leftJoinSub($movement, 'm', 'm.vn_package_id', '=', 'p.id')
            ->leftJoin('vn_warehouses as w', 'w.id', '=', 'p.warehouse_id')->groupBy('p.warehouse_id', 'w.name')
            ->selectRaw('p.warehouse_id, w.name, SUM((p.received_at >= ?) + COALESCE(m.returned,0)) AS inbound,
                SUM((p.received_at < ?) - COALESCE(m.out_opening,0)) AS opening,
                SUM(1 - COALESCE(m.out_closing,0)) AS inventory,
                SUM(COALESCE(m.opening_unknown,0)) AS opening_unknown,
                SUM(COALESCE(m.inventory_unknown,0)) AS inventory_unknown', [$period->from, $period->from])
            ->orderBy('w.name')->get();

        return $this->rows($rows, 'VN');
    }

    public function overdueChina(Builder $packages, \DateTimeInterface $now): int
    {
        return $this->overdueStorage(
            (clone $packages)->join('order_consignment_details as detail', 'detail.order_id', '=', 'cn_packages.order_id')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('cn_batch_packages as link')
                    ->join('cn_batches as batch', 'batch.id', '=', 'link.cn_batch_id')
                    ->whereColumn('link.cn_package_id', 'cn_packages.id')->whereIn('batch.status', ['exporting', 'arrived_vn', 'completed']))
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('vn_packages as received')
                    ->whereColumn('received.cn_package_id', 'cn_packages.id')->whereNotNull('received.received_at')),
            'cn', 'cn_packages', $now,
        );
    }

    public function overdueVietnam(Builder $packages, \DateTimeInterface $now): int
    {
        return $this->overdueStorage(
            (clone $packages)->join('cn_packages as cn', 'cn.id', '=', 'vn_packages.cn_package_id')
                ->join('order_consignment_details as detail', 'detail.order_id', '=', 'cn.order_id')
                ->whereNotIn('vn_packages.delivery_status', ['in_delivery', 'delivered', 'handed_over', 'completed', 'delivery_failed', 'returning', 'returned'])
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('export_items as exported')->join('exports as slip', 'slip.id', '=', 'exported.export_id')
                    ->whereColumn('exported.vn_package_id', 'vn_packages.id')->whereNotIn('slip.status', ['pending', 'cancelled'])),
            'vn', 'vn_packages', $now,
        );
    }

    private function overdueStorage(Builder $packages, string $site, string $table, \DateTimeInterface $now): int
    {
        // Only a versioned storage policy on the order can establish a deadline.
        $version = "JSON_UNQUOTE(JSON_EXTRACT(detail.warehouse_snapshot, '$.storage_policies.$site.version'))";
        $days = "JSON_UNQUOTE(JSON_EXTRACT(detail.warehouse_snapshot, '$.storage_policies.$site.free_days'))";
        return $packages->whereNotNull("$table.received_at")->whereRaw("$version NOT IN ('', 'null')")
            ->whereRaw("$days REGEXP '^[0-9]+$'")
            ->whereRaw("DATEDIFF(CONVERT_TZ(?, '+00:00', '+07:00'), CONVERT_TZ($table.received_at, '+00:00', '+07:00')) > CAST($days AS UNSIGNED)", [$now])
            ->distinct()->count("$table.id");
    }

    private function rows(iterable $rows, string $country): array
    {
        $result = [];
        foreach ($rows as $row) {
            $opening = $row->opening_unknown || $row->opening < 0 ? null : (int) $row->opening;
            $inventory = $row->inventory_unknown || $row->inventory < 0 ? null : (int) $row->inventory;
            $outbound = $opening === null || $inventory === null ? null : $opening + (int) $row->inbound - $inventory;
            $name = $row->name ?? 'Chưa xác định';
            if ($country === 'CN' && $name === 'Kho Quang Chau' && preg_match('/\bGuangzhou\b/i', $row->address ?? '')) {
                $name = 'Kho Quảng Châu';
            }
            $result[] = ['key' => $country.'-'.($row->warehouse_id ?? 'unknown'), 'country' => $country,
                'warehouse' => $name, 'opening' => $opening, 'inbound' => (int) $row->inbound,
                'outbound' => $outbound !== null && $outbound >= 0 ? $outbound : null, 'inventory' => $inventory];
        }

        return $result;
    }
}
