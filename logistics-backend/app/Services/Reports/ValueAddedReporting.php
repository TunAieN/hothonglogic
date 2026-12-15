<?php

namespace App\Services\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ValueAddedReporting
{
    public function totals(FinancialReportScope $scope): array
    {
        $revenue = $this->items($scope)->sum('d.amount');
        // Include every original fee in the denominator, including legacy fees with no cost source.
        $costs = $this->items($scope)->where('d.is_financial_adjustment', 0)
            ->selectRaw('COUNT(*) line_count, COUNT(line.confirmed_cost_vnd) covered, SUM(line.confirmed_cost_vnd) cost')->first();
        $complete = (int) $costs->line_count > 0 && (int) $costs->line_count === (int) $costs->covered;
        $net = FinancialReportScope::money($revenue);

        return ['vasRevenue' => $net,
            'vasConfirmedCost' => $complete ? FinancialReportScope::money($costs->cost) : null,
            'vasContribution' => $complete ? $net - FinancialReportScope::money($costs->cost) : null,
            'vasCostCoverage' => $costs->line_count ? round($costs->covered / $costs->line_count * 100, 2) : null];
    }

    public function groups(FinancialReportScope $scope): array
    {
        return $this->items($scope)
            ->selectRaw("COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(source_item.metadata, '$.service_code')), 'null'), NULLIF(JSON_UNQUOTE(JSON_EXTRACT(line.calculation_snapshot, '$.price.code')), 'null'), 'Chưa phân loại dịch vụ') label, SUM(d.amount) amount")
            ->groupBy('label')->get()->map(fn ($row) => ['dimension' => 'vasService', 'label' => $row->label, 'amount' => FinancialReportScope::money($row->amount)])->all();
    }

    private function items(FinancialReportScope $scope): Builder
    {
        $query = app(SalesReporting::class)->items($scope)->where('d.item_type', 'vas_fee')
            ->leftJoin('financial_adjustment_items as adjustment_source', function ($join) {
                $join->on('adjustment_source.id', '=', DB::raw('-d.id'))->where('d.is_financial_adjustment', 1);
            })
            ->leftJoin('payment_voucher_items as source_item', 'source_item.id', '=', DB::raw('COALESCE(adjustment_source.payment_voucher_item_id,d.id)'))
            ->leftJoin('order_service_charge_lines as line', function ($join) {
                $join->on('line.id', '=', 'source_item.reference_id')->on('line.active_voucher_item_id', '=', 'source_item.id')->where('source_item.reference_type', 'OrderServiceChargeLine');
            })
            ->leftJoin('order_service_charges as charge', 'charge.id', '=', 'line.service_charge_id')
            ->leftJoin('orders as source_order', 'source_order.id', '=', 'charge.order_id');
        if (! empty($scope->input['vasServiceCode'])) $query->where('source_item.metadata->service_code', $scope->input['vasServiceCode']);
        if (! empty($scope->input['orderKind'])) $query->where('source_order.service_order_kind', $scope->input['orderKind']);
        return $query;
    }
}
