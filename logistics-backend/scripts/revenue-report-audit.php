<?php

use App\Services\Reports\FinancialReportService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DB::statement('SET TRANSACTION READ ONLY');
DB::beginTransaction();
try {
    if (in_array('--report', $argv, true)) {
        $options = getopt('', ['report', 'demo', 'from:', 'to:']);
        $report = app(FinancialReportService::class)->report(['dateFrom' => $options['from'] ?? '2026-01-01', 'dateTo' => $options['to'] ?? now('Asia/Bangkok')->toDateString(), 'groupBy' => 'MONTH', 'detailPageSize' => 200, 'includeDemo' => in_array('--demo', $argv, true)]);
        echo json_encode(['metrics' => $report['metrics'], 'groups' => $report['groups'],
            'quality' => array_map(fn ($r) => array_intersect_key($r, array_flip(['code', 'voucherCode', 'category', 'expected', 'actual', 'difference'])), $report['quality']['rows']),
            'pagination' => array_map(fn ($key) => [$key, $report[$key]['pagination']], ['sales', 'cash', 'receivables', 'freight', 'quality']),
            'classifiedFreight' => array_values(array_filter(array_map(fn ($r) => array_intersect_key($r, array_flip(['code', 'service', 'amount', 'weight', 'confirmedCost', 'contribution', 'demo', 'customerRateId', 'partnerRateId', 'costStatus', 'status'])), $report['freight']['rows']), fn ($r) => $r['service'] !== 'Chưa phân loại'))], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        return;
    }
    $out = ['auditedAt' => now('Asia/Bangkok')->toIso8601String(), 'database' => DB::getDatabaseName(), 'timezone' => config('app.timezone'), 'businessTimezone' => config('app.business_timezone')];
    foreach (['payment_vouchers', 'payment_voucher_packages', 'payment_voucher_items', 'payment_transactions', 'invoices', 'invoice_items', 'customers', 'cn_packages', 'cn_batches', 'vn_packages', 'customer_balance_ledgers', 'customer_payment_intents', 'sepay_webhook_events'] as $table) {
        $out['schema'][$table] = array_column(DB::select('SHOW COLUMNS FROM '.$table), 'Field');
    }
    foreach (['orders', 'payment_vouchers', 'invoices', 'ghn_cod_qa_settlements'] as $table) {
        $out['counts'][$table] = DB::table($table)->count();
    }
    $out['transactions'] = DB::table('payment_transactions')->selectRaw('status, payment_method, provider, COUNT(*) n, SUM(amount) amount')->groupBy('status', 'payment_method', 'provider')->get();
    $out['invoiceTotals'] = DB::table('invoices')->join('payment_vouchers as v', 'v.id', '=', 'invoices.payment_voucher_id')->selectRaw('v.voucher_type, COUNT(*) n, SUM(invoices.total_amount) total')->groupBy('v.voucher_type')->get();
    $out['mismatches'] = DB::table('invoices as i')->leftJoin('invoice_items as d', 'd.invoice_id', '=', 'i.id')->selectRaw('i.invoice_code, i.total_amount, SUM(d.amount) detail, SUM(d.amount)-i.total_amount difference')->groupBy('i.id', 'i.invoice_code', 'i.total_amount')->havingRaw('difference <> 0')->get();
    $out['latestInvoice'] = DB::table('invoices')->orderByDesc('id')->value('invoice_code');
    $out['waiting'] = DB::table('payment_vouchers')->where('status', 'waiting_payment')->selectRaw('voucher_type, COUNT(*) n, SUM(total_amount) total')->groupBy('voucher_type')->get();
    $out['missingDepositInvoices'] = DB::table('payment_vouchers as v')->where('voucher_type', 'deposit')->where('status', 'paid')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('invoices as i')->whereColumn('i.payment_voucher_id', 'v.id'))->selectRaw('COUNT(*) n, SUM(v.total_amount) total')->first();
    $out['costs'] = DB::table('partner_batch_costs')->selectRaw('status,currency,COUNT(*) n,SUM(confirmed_total) confirmed')->groupBy('status', 'currency')->get();
    $out['collections'] = DB::table('payment_collection_authorizations')->selectRaw('method,status,COUNT(*) n,SUM(approved_vnd) total')->groupBy('method', 'status')->get();
    $out['migrations'] = DB::table('migrations')->where('migration', 'regexp', '0000(49|6[0-9]|7[01])_')->pluck('migration');
    $old = DB::table('invoice_items as d')->join('invoices as i', 'i.id', '=', 'd.invoice_id')->join('payment_vouchers as v', 'v.id', '=', 'i.payment_voucher_id')
        ->leftJoin('payment_voucher_packages as p', 'p.id', '=', 'd.payment_voucher_package_id')->whereIn('i.status', ['issued', 'confirmed'])->where('v.voucher_type', '<>', 'deposit');
    $out['oldReport'] = (clone $old)->selectRaw('SUM(d.amount) revenue, COUNT(DISTINCT COALESCE(p.order_id,v.id)) mixedOrderCount')->first();
    $out['hd11OldOrderCount'] = (clone $old)->where('i.invoice_code', 'HD000011')->distinct()->count(DB::raw('COALESCE(p.order_id,v.id)'));
    $out['hd11RealOrders'] = DB::table('payment_voucher_packages as p')->join('invoices as i', 'i.payment_voucher_id', '=', 'p.payment_voucher_id')->where('i.invoice_code', 'HD000011')->distinct()->count('p.order_id');
    $out['costScope'] = DB::table('partner_batch_costs as bc')->join('cn_batches as b', 'b.id', '=', 'bc.cn_batch_id')
        ->leftJoin('partner_batch_cost_allocations as a', 'a.partner_batch_cost_id', '=', 'bc.id')->leftJoin('vn_packages as vp', 'vp.cn_package_id', '=', 'a.cn_package_id')
        ->leftJoin('payment_voucher_packages as p', 'p.vn_package_id', '=', 'vp.id')->selectRaw('bc.id, b.batch_code, bc.confirmed_total, COUNT(DISTINCT p.payment_voucher_id) vouchers')->groupBy('bc.id','b.batch_code','bc.confirmed_total')->get();
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
} finally {
    DB::rollBack();
}
