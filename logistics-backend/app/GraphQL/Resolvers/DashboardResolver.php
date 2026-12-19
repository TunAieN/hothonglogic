<?php

namespace App\GraphQL\Resolvers;

use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Reports\DashboardWarehouseReporting;
use App\Services\Reports\FinancialReportScope;
use App\Services\Reports\ReceivablesReporting;
use App\Services\Reports\SalesReporting;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Read-only dashboard for one Vietnamese calendar period. */
class DashboardResolver
{
    public function summary($_, array $args): array
    {
        $actor = Auth::guard('api')->user();
        $permissions = app(PermissionService::class);
        $can = fn (string $name) => $permissions->allows($actor instanceof User ? $actor : null, $name);
        $input = ['dateFrom' => $args['from'], 'dateTo' => $args['to']];
        $period = new FinancialReportScope($input);
        if ($period->from->diffInDays($period->until) > 62) {
            $period = new FinancialReportScope($input + ['groupBy' => 'MONTH']);
        }
        $now = now('UTC');
        $asOf = $now->lt($period->until) ? $now : $period->until;
        $current = $now->gte($period->from) && $now->lt($period->until);
        $result = ['orders' => 0, 'purchaseOrders' => 0, 'consignmentOrders' => 0, 'shipments' => 0,
            'weight' => null, 'revenue' => null, 'receivable' => null, 'cancelled' => 0,
            'days' => [], 'statuses' => [], 'warehouses' => [], 'customers' => [], 'alerts' => [], 'notes' => []];

        $orders = $period->dates(app(OrderResolver::class)->list(null, [])->withoutEagerLoads()->reorder()->toBase(), 'orders.created_at')
            ->where(fn (Builder $q) => $q->whereNull('service_order_kind')->orWhereIn('service_order_kind', ['purchase', 'consignment']));

        $period->filterOperationalRows($orders, 'orders');
        if ($can('orders.read')) {
            $result['statuses'] = (clone $orders)->selectRaw('status, COUNT(*) AS value')->groupBy('status')->orderByDesc('value')->get()->all();
            $counts = (clone $orders)->selectRaw("COALESCE(service_order_kind,'purchase') AS kind, COUNT(*) AS total,
                SUM(status IN ('cancelled','rejected')) AS cancelled")->groupBy('kind')->get()->keyBy('kind');
            $result['purchaseOrders'] = (int) ($counts->get('purchase')->total ?? 0);
            $result['consignmentOrders'] = (int) ($counts->get('consignment')->total ?? 0);
            $result['orders'] = $result['purchaseOrders'] + $result['consignmentOrders'];
            $result['cancelled'] = (int) $counts->sum('cancelled');
        }

        $warehouse = app(DashboardWarehouseReporting::class);
        if ($can('cn_packages.read')) {
            $packages = $this->chinaPackages();
            $period->filterOperationalRows($packages, 'cn_packages');
            $inbound = $period->dates(clone $packages, 'cn_packages.received_at')
                ->selectRaw('COUNT(*) total, COUNT(weight) weighed, SUM(weight) weight')->first();
            $result['shipments'] = (int) $inbound->total;
            $result['weight'] = (int) $inbound->total === (int) $inbound->weighed ? (float) $inbound->weight : null;
            $result['notes'][] = 'Cân thực tế theo số đo đang lưu. Kiện cũ có thể đã được sửa cân và thiếu số đo ban đầu.';
            $result['warehouses'] = $warehouse->china($packages, $period);
            if ($current && ($overdue = $warehouse->overdueChina($packages, $now))) {
                $result['alerts'][] = ['key' => 'storage_cn', 'value' => $overdue];
            }
        }
        if ($can('vn_warehouse.read')) {
            $packages = app(VietnamWarehouseResolver::class)->packages(null, [])->withoutEagerLoads()->reorder()->toBase();
            $period->filterOperationalRows($packages, 'vn_packages');
            $result['warehouses'] = [...$result['warehouses'], ...$warehouse->vietnam($packages, $period)];
            if ($current && ($overdue = $warehouse->overdueVietnam($packages, $now))) {
                $result['alerts'][] = ['key' => 'storage_vn', 'value' => $overdue];
            }
        }
        if ($result['warehouses']) {
            $result['notes'][] = 'Tồn theo chứng từ còn lưu. Lịch sử xóa kiện, đổi kho hoặc điều chỉnh cũ có thể chưa đủ. Dấu — chỉ phần thiếu mốc có ảnh hưởng đến kỳ.';
        }

        if ($can('revenue_report.read')) {
            $this->serviceRevenue($result, $period, $can('orders.read') && $can('customers.read') );
        }

        if ($can('revenue_report.read') || $can('payment_vouchers.read')) {
            // A current projection cannot be rewound from paid_amount or today's authorization.
            $emptyAtCutoff = ! $current && ! DB::table('payment_vouchers')->where('created_at', '<', $period->until)->exists();
            if ($current || $emptyAtCutoff) {
                $balances = $current ? app(ReceivablesReporting::class)->query($period, includeOpening: true) : null;
                $result['receivable'] = $balances ? FinancialReportScope::money((clone $balances)->sum('remaining')) : 0;
                if ($balances) {
                    $this->describeCod($result, $balances);
                }
                $overdue = $balances ? (clone $balances)->where('category', 'postpaid_overdue')->count() : 0;
                if ($overdue) {
                    $result['alerts'][] = ['key' => 'overdue', 'value' => $overdue];
                }
            } else {
                $result['notes'][] = 'Chưa đủ lịch sử trạng thái phiếu, phân bổ và điều chỉnh để xác định công nợ cuối kỳ này.';
            }
        }

        if ($current) {
            $result['alerts'] = [...$result['alerts'], ...$this->operationalAlerts($can, $asOf)];
        } else {
            $result['notes'][] = 'Cảnh báo vận hành chỉ có dữ liệu cho kỳ chứa ngày hiện tại.';
        }

        return $result;
    }

    private function chinaPackages(): Builder
    {
        $packages = app(CnPackageResolver::class)->list()->withoutEagerLoads()->reorder()->toBase();
        $assigned = config('cn_warehouse.batch_warehouse_assignments', [])[Auth::guard('api')->id()] ?? null;
        return $assigned === null ? $packages : $packages->whereIn('cn_packages.warehouse_id', $assigned);
    }

    private function describeCod(array &$result, Builder $balances): void
    {
        $cod = (clone $balances)->whereIn('category', ['cod_approved_not_delivered', 'cod_waiting_collection', 'cod_waiting_transfer'])
            ->selectRaw('category, COUNT(*) AS vouchers')->groupBy('category')->pluck('vouchers', 'category');
        if ($cod->isEmpty()) {
            return;
        }
        $collected = (clone $balances)->where('category', 'cod_waiting_transfer')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('ghn_staging_dispatches as g')
                ->join('payment_collection_authorizations as a', 'a.shipping_task_id', '=', 'g.shipping_task_id')
                ->whereColumn('g.payment_voucher_id', 'receivables.id')->whereColumn('a.payment_voucher_id', 'receivables.id')
                ->where('g.carrier_status', 'delivered')->whereIn('g.carrier_cod_state', ['collected', 'transferred'])
                ->whereNotNull('g.cod_collected_at'))
            ->count();
        $result['notes'][] = sprintf('COD còn phải thu gồm %d phiếu chờ thu từ khách, %d phiếu có xác nhận hãng đã thu nhưng còn số dư và %d phiếu đã giao chưa xác minh được tiền thu.',
            $cod->get('cod_approved_not_delivered', 0) + $cod->get('cod_waiting_collection', 0),
            $collected, $cod->get('cod_waiting_transfer', 0) - $collected);
    }

    private function serviceRevenue(array &$result, FinancialReportScope $period, bool $canReadCustomers): void
    {
        $sales = app(SalesReporting::class);
        if ($sales->missingComponents($period)) {
            $result['notes'][] = 'Có phiếu thiếu cấu phần nên chưa thể xác định doanh thu dịch vụ, theo Báo cáo doanh thu.';
            return;
        }
        $lines = $sales->items($period)->whereIn('d.item_type', SalesReporting::SERVICE_TYPES)
            ->join('payment_vouchers as v', 'v.id', '=', 'd.payment_voucher_id');
        $amounts = (clone $lines)->selectRaw($period->period('v.created_at').' period, SUM(d.amount) amount')
            ->groupBy('period')->pluck('amount', 'period');
        // Round the cumulative total with the same VND convention as the report.
        $cumulative = \Brick\Math\BigDecimal::zero();
        $rounded = 0;
        foreach ($period->periodKeys() as $key) {
            $cumulative = $cumulative->plus($amounts->get($key) ?? 0);
            $next = FinancialReportScope::money($cumulative);
            $result['days'][] = ['label' => $key, 'value' => $next - $rounded];
            $rounded = $next;
        }
        $result['revenue'] = $rounded;

        if ($canReadCustomers) {
            $customers = $lines->selectRaw('v.customer_id, SUM(d.amount) AS revenue')
                ->groupBy('v.customer_id')->havingRaw('SUM(d.amount) > 0');
            $orderCounts = $sales->serviceOrderCounts($period);
            $result['customers'] = DB::query()->fromSub($customers, 'income')
                ->join('customers as c', 'c.id', '=', 'income.customer_id')
                ->leftJoinSub($orderCounts, 'activity', 'activity.customer_id', '=', 'c.id')
                ->selectRaw('c.id AS `key`, c.name, COALESCE(activity.total,0) AS totalOrders, ROUND(income.revenue) AS revenue')
                ->orderByDesc('income.revenue')->orderByDesc('totalOrders')->orderBy('c.id')->limit(5)->get()->all();
        }
    }

    private function operationalAlerts(callable $can, \DateTimeInterface $asOf): array
    {
        $counts = [];
        if ($can('cn_batches.read')) {
            $batches = app(CnBatchResolver::class)->list()->withoutEagerLoads()->reorder();
            $counts['delayed'] = (clone $batches)->whereNotNull('handed_over_at')
                ->where('expected_arrival_at', '<', $asOf)->where('status', 'exporting')->count();
            if ($can('cn_batches.tax_read')) {
                $counts['tax'] = $batches->where('status', 'exporting')->where('tax_confirmation_required', true)
                    ->where('journey_status', 'import_customs_processing')->count();
            }
        }
        if ($can('purchase_fees.read') && $can('cn_packages.read')) {
            $counts['services'] = DB::table('order_service_tasks')->whereIn('cn_package_id', $this->chinaPackages()->select('cn_packages.id'))
                ->whereIn('status', ['waiting', 'incident'])->distinct()->count('cn_package_id');
        }
        if ($can('shipping_tasks.read')) {
            $counts['shipping'] = DB::table('shipping_tasks')->whereIn('status', ['delivery_failed', 'returning'])->count();
        }

        return collect($counts)->filter()->map(fn ($value, $key) => ['key' => $key, 'value' => $value])->values()->all();
    }
}
