<?php

namespace App\GraphQL\Resolvers;

use App\Models\VnWarehouse;
use App\Services\Reports\FinancialReconciliationReporting;
use App\Services\Reports\FinancialReportScope;
use App\Services\Reports\FinancialReportService;
use App\Services\Reports\RevenueReportService;
use Illuminate\Support\Facades\DB;

class RevenueReportResolver
{
    public function __construct(
        private readonly RevenueReportService $service,
    ) {}

    public function report($_, array $args): array
    {
        return $this->service->getReport($args['input'] ?? []);
    }

    public function drilldown($_, array $args): array
    {
        return $this->service->drilldown($args['input'] ?? [], (string) ($args['periodKey'] ?? ''));
    }

    public function warehouses()
    {
        return VnWarehouse::query()->orderBy('name')->get();
    }

    public function financial($_, array $args): array
    {
        return app(FinancialReportService::class)->report($args['input']);
    }

    public function trace($_, array $args): array
    {
        return app(FinancialReconciliationReporting::class)->trace(new FinancialReportScope($args['input']), (int) $args['voucherId']);
    }

    public function options(): array
    {
        $db = DB::class;
        $rows = [];
        foreach (['route' => 'cross_border_routes', 'partner' => 'logistics_partners', 'cnWarehouse' => 'cn_warehouses', 'warehouse' => 'vn_warehouses', 'customer' => 'customers'] as $kind => $table) {
            foreach ($db::table($table)->select('id', 'name')->orderBy('name')->limit(2000)->get() as $row) {
                $rows[] = ['kind' => $kind, 'value' => (string) $row->id, 'label' => $row->name];
            }
        }
        foreach ($db::table('customers')->whereNotNull('vip_group')->distinct()->pluck('vip_group') as $group) {
            $rows[] = ['kind' => 'customerGroup', 'value' => $group, 'label' => $group];
        }
        foreach ($db::table('payment_transactions')->distinct()->pluck('payment_method') as $method) {
            $rows[] = ['kind' => 'paymentMethod', 'value' => $method, 'label' => $method];
        }

        return $rows;
    }
}
