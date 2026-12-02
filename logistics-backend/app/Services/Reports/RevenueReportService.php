<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

/** Compatibility adapter. New clients use revenueFinancialReport. */
class RevenueReportService
{
    public function getReport(array $input): array
    {
        $r = app(FinancialReportService::class)->report($input);
        $m = collect($r['metrics'])->keyBy('key');
        $metric = fn ($key) => ['current' => $m[$key]['value'], 'previous' => $m[$key]['previous'], 'changePercent' => $m[$key]['changePercent']];
        $previous = (new FinancialReportScope($input))->previous();
        $rows = array_map(fn ($t) => ['periodKey' => $t['period'], 'label' => $t['period'], 'orderCount' => 0, 'revenue' => $t['sales'], 'paid' => $t['cash'],
            'shippingFee' => null, 'domesticShippingFee' => null, 'surcharge' => null, 'discount' => null, 'cost' => null, 'profit' => null], $r['timeline']);
        // Legacy period counts use only real order IDs, never voucher IDs.
        $s = new FinancialReportScope($input);
        $orderQuery = $s->vouchers()->leftJoin('payment_voucher_packages as p', 'p.payment_voucher_id', '=', 'v.id')
            ->selectRaw($s->period('v.created_at').' period, p.order_id')->whereNotNull('p.order_id')
            ->union($s->vouchers()->selectRaw($s->period('v.created_at').' period, v.order_id')->whereNotNull('v.order_id'));
        $counts = DB::query()->fromSub($orderQuery, 'ids')->selectRaw('period, COUNT(DISTINCT order_id) n')->groupBy('period')->pluck('n', 'period');
        foreach ($rows as &$row) {
            $row['orderCount'] = (int) ($counts[$row['periodKey']] ?? 0);
        }
        unset($row);
        $page = max(1, (int) ($input['detailPage'] ?? 1));
        $size = min(100, max(1, (int) ($input['detailPageSize'] ?? 10)));
        $warehouseGroups = $s->vouchers()->leftJoin('vn_warehouses as w', 'w.id', '=', 'v.vn_warehouse_id')
            ->selectRaw("COALESCE(w.id,0) warehouseId, COALESCE(w.name,'Chưa xác định') warehouseName, SUM(v.total_amount) revenue")
            ->groupBy('w.id', 'w.name')->get()->map(fn ($w) => ['warehouseId' => (string) $w->warehouseId, 'warehouseName' => $w->warehouseName, 'revenue' => FinancialReportScope::money($w->revenue), 'percent' => 0])->all();
        $feeGroups = array_values(array_filter($r['groups'], fn ($g) => $g['dimension'] === 'fee'));

        return [
            'summary' => ['revenue' => $metric('payable'), 'paid' => $metric('cash'), 'cost' => $metric('confirmedCost'),
                'profit' => ['current' => null, 'previous' => null, 'changePercent' => null], 'orders' => $metric('orders'), 'paidRate' => null,
                'dateFrom' => $r['dateFrom'], 'dateTo' => $r['dateTo'], 'previousDateFrom' => $previous->from->copy()->setTimezone($s->timezone)->toDateString(),
                'previousDateTo' => $previous->until->copy()->subSecond()->setTimezone($s->timezone)->toDateString()],
            'timeline' => array_map(fn ($t) => ['periodKey' => $t['period'], 'label' => $t['period'], 'revenue' => $t['sales'], 'previousRevenue' => $t['previousSales'] ?? 0, 'changePercent' => null], $r['timeline']),
            'warehouses' => $warehouseGroups,
            'services' => array_map(fn ($g) => ['serviceType' => $g['label'], 'serviceName' => $g['label'], 'revenue' => $g['amount'], 'percent' => 0], $feeGroups),
            'details' => array_slice($rows, ($page - 1) * $size, $size),
            'detailPagination' => ['currentPage' => $page, 'perPage' => $size, 'total' => count($rows), 'lastPage' => max(1, (int) ceil(count($rows) / $size))],
            'notes' => [...$r['notes'], 'API v1 tương thích: revenue là phải trả theo phiếu, paid là tiền mới nhận theo ngày nhận. Dùng v2 để xem phân loại đầy đủ.'],
        ];
    }

    public function drilldown(array $input, string $periodKey): array
    {
        $s = new FinancialReportScope($input);

        return DB::table('invoices as i')->joinSub($s->vouchers()->select('v.id', 'v.voucher_code', 'c.name'), 'v', 'v.id', '=', 'i.payment_voucher_id')
            ->whereIn('i.status', ['issued', 'confirmed'])->whereRaw($s->period('i.issued_at').' = ?', [$periodKey])
            ->select('i.id', 'i.invoice_code', 'i.issued_at', 'i.total_amount', 'i.paid_amount', 'v.voucher_code', 'v.name')->orderByDesc('i.issued_at')->limit(100)->get()
            ->map(fn ($r) => ['invoiceId' => (string) $r->id, 'invoiceCode' => $r->invoice_code, 'voucherCode' => $r->voucher_code, 'customerName' => $r->name,
                'orderId' => null, 'orderCode' => null, 'issuedAt' => $r->issued_at, 'revenue' => FinancialReportScope::money($r->total_amount), 'paid' => FinancialReportScope::money($r->paid_amount)])->all();
    }
}
