<?php

namespace App\GraphQL\Resolvers;

use App\Models\Customer;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Fresh, permission-scoped aggregates. No financial response is cached. */
class DashboardResolver
{
    public function summary($_, array $args): array
    {
        $actor = Auth::guard('api')->user();
        $permissions = app(PermissionService::class);
        $can = fn (string $name) => $permissions->allows($actor instanceof User ? $actor : null, $name);
        $orders = app(OrderResolver::class)->list(null, ['filter' => [
            'created_from' => $args['from'], 'created_to' => $args['to'],
        ]])->withoutEagerLoads()->reorder()->toBase();
        $result = ['orders' => 0, 'shipments' => 0, 'weight' => 0, 'revenue' => 0, 'receivable' => 0,
            'unpaid' => 0, 'cancelled' => 0, 'delayed' => 0, 'days' => [], 'statuses' => [], 'warehouses' => [], 'customers' => []];

        if ($can('orders.read')) {
            $totals = (clone $orders)->selectRaw("COUNT(*) AS orders, COALESCE(SUM(product_total_vnd),0) AS revenue,
                COALESCE(SUM(deposit_remaining_amount_vnd),0) AS receivable,
                COALESCE(SUM(deposit_remaining_amount_vnd > 0),0) AS unpaid,
                COALESCE(SUM(LOWER(TRIM(status)) IN ('cancelled','rejected')),0) AS cancelled")->first();
            foreach (['orders', 'revenue', 'receivable', 'unpaid', 'cancelled'] as $key) $result[$key] = (float) $totals->$key;
            $result['days'] = (clone $orders)->selectRaw("DATE_FORMAT(created_at, '%d/%m') AS label, SUM(product_total_vnd) AS value")
                ->groupByRaw("DATE_FORMAT(created_at, '%d/%m')")->get()->all();
            // Preserve chart order (latest order first), including ties and merged labels in the UI.
            $ranked = (clone $orders)->select(['status'])->selectRaw('ROW_NUMBER() OVER (ORDER BY created_at DESC, id DESC) AS display_order');
            $result['statuses'] = DB::query()->fromSub($ranked, 'ranked_orders')->selectRaw('status, COUNT(*) AS value')
                ->groupBy('status')->orderByRaw('MIN(display_order)')->get()->all();
        }

        if ($can('cn_packages.read')) {
            $packages = app(CnPackageResolver::class)->list()->withoutEagerLoads()->reorder();
            $totals = (clone $packages)->toBase()->selectRaw('COUNT(*) AS shipments, COALESCE(SUM(COALESCE(chargeable_weight,weight,0)),0) AS weight')->first();
            $result['shipments'] = (float) $totals->shipments;
            $result['weight'] = (float) $totals->weight;
            $ranked = (clone $packages)->select(['id', 'warehouse_id', 'status'])
                ->selectRaw('ROW_NUMBER() OVER (ORDER BY received_at DESC, id DESC) AS display_order')
                ->withExists('currentBatchPackage')->toBase();
            $result['warehouses'] = DB::query()->fromSub($ranked, 'p')
                ->leftJoin('cn_warehouses AS w', 'w.id', '=', 'p.warehouse_id')
                ->selectRaw("COALESCE(CAST(w.id AS CHAR), 'Chưa xác định') AS `key`, COALESCE(w.name,'Chưa xác định') AS warehouse,
                    COUNT(*) AS inbound,
                    SUM(LOWER(TRIM(p.status)) IN ('in_batch','exporting','shipped','arrived_vn','completed') OR p.current_batch_package_exists) AS outbound,
                    SUM(LOWER(TRIM(COALESCE(p.status,''))) NOT IN ('completed','delivered','cancelled')) AS inventory")
                ->groupBy('w.id', 'w.name')->orderByRaw('MIN(p.display_order)')->limit(5)->get()->all();
        }

        if ($can('cn_batches.read')) {
            // Reuse the existing builder: partner/warehouse restrictions must remain identical.
            $result['delayed'] = app(CnBatchResolver::class)->list()->withoutEagerLoads()->reorder()
                ->where('expected_arrival_at', '<', $args['today'].' 00:00:00')
                ->whereRaw("LOWER(TRIM(COALESCE(status,''))) NOT IN ('completed','cancelled')")->count();
        }

        if ($can('customers.read')) {
            $customers = Customer::query()->select(['customers.id AS key', 'customers.name', 'customers.created_at'])
                ->withCount('orders')->toBase();
            if ($can('orders.read')) {
                $spend = (clone $orders)->selectRaw('customer_id, SUM(product_total_vnd) AS revenue')->groupBy('customer_id');
                $customers->leftJoinSub($spend, 'spend', 'spend.customer_id', '=', 'customers.id')->selectRaw('COALESCE(spend.revenue,0) AS revenue');
            } else {
                $customers->selectRaw('0 AS revenue');
            }
            $result['customers'] = DB::query()->fromSub($customers, 'c')
                ->selectRaw('`key`, name, orders_count AS totalOrders, revenue')
                ->where(fn ($q) => $q->where('orders_count', '>', 0)->orWhere('revenue', '>', 0))
                ->orderByDesc('revenue')->orderByDesc('orders_count')->orderByDesc('created_at')->orderByDesc('key')->limit(5)->get()->all();
        } elseif ($can('orders.read')) {
            // Legacy Dashboard counts an order-only customer once. Preserve that formula.
            $ranked = (clone $orders)->select(['customer_id', 'product_total_vnd'])
                ->selectRaw('ROW_NUMBER() OVER (ORDER BY created_at DESC, id DESC) AS display_order');
            $spend = DB::query()->fromSub($ranked, 'ranked_customers')
                ->selectRaw('customer_id, SUM(product_total_vnd) AS revenue, MIN(display_order) AS first_seen')->groupBy('customer_id');
            $result['customers'] = DB::query()->fromSub($spend, 's')->join('customers AS c', 'c.id', '=', 's.customer_id')
                ->selectRaw('CAST(c.id AS CHAR) AS `key`, c.name, 1 AS totalOrders, s.revenue')
                ->orderByDesc('revenue')->orderBy('first_seen')->limit(5)->get()->all();
        }

        return $result;
    }
}
