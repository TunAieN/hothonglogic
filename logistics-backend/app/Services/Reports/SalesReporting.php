<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

final class SalesReporting
{
    public const SERVICE_TYPES = ['shipping_fee', 'weight_fee', 'surcharge'];

    public function items(FinancialReportScope $s)
    {
        return DB::table('payment_voucher_items as d')->joinSub($s->vouchers()->select('v.id'), 'selected', 'selected.id', '=', 'd.payment_voucher_id');
    }

    public function totals(FinancialReportScope $s): array
    {
        $v = $s->vouchers()->selectRaw('COALESCE(SUM(v.total_amount),0) payable, COUNT(*) vouchers')->first();
        $i = $this->items($s)->selectRaw("COALESCE(SUM(CASE WHEN d.amount>0 THEN d.amount ELSE 0 END),0) positive,
            COALESCE(SUM(CASE WHEN d.amount<0 THEN d.amount ELSE 0 END),0) adjustments,
            COALESCE(SUM(CASE WHEN d.item_type IN ('shipping_fee','weight_fee','surcharge') THEN d.amount ELSE 0 END),0) services")->first();
        $p = DB::table('payment_voucher_packages as p')->joinSub($s->vouchers()->select('v.id'), 'selected', 'selected.id', '=', 'p.payment_voucher_id');
        $orders = DB::query()->fromSub((clone $p)->whereNotNull('p.order_id')->select('p.order_id')
            ->union($s->vouchers()->whereNotNull('v.order_id')->select('v.order_id')), 'order_ids')->distinct()->count('order_id');
        $incomplete = $s->vouchers()->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_voucher_items as missing')->whereColumn('missing.payment_voucher_id', 'v.id'))->exists();

        return ['sales' => $incomplete ? null : FinancialReportScope::money($i->positive), 'adjustments' => $incomplete ? null : FinancialReportScope::money($i->adjustments),
            'payable' => FinancialReportScope::money($v->payable), 'services' => $incomplete ? null : FinancialReportScope::money($i->services),
            'vouchers' => (int) $v->vouchers, 'orders' => $orders, 'packages' => (clone $p)->distinct()->count('p.vn_package_id')];
    }

    public function groups(FinancialReportScope $s): array
    {
        $fees = $this->items($s)->selectRaw("'fee' dimension, d.item_type label, SUM(d.amount) amount")->groupBy('d.item_type')->get();
        $warehouses = $s->vouchers()->leftJoin('vn_warehouses as w', 'w.id', '=', 'v.vn_warehouse_id')
            ->selectRaw("'warehouse' dimension, COALESCE(w.name,'Chưa xác định') label, SUM(v.total_amount) amount")->groupBy('w.id', 'w.name')->get();
        // Service split is the package freight snapshot, never the whole voucher merchandise value.
        $services = $s->packages()->joinSub($s->vouchers()->select('v.id'), 'selected', 'selected.id', '=', 'p.payment_voucher_id')
            ->selectRaw("'service' dimension, COALESCE(p.service_name_snapshot,'Chưa phân loại') label, SUM(p.shipping_fee) amount")
            ->groupBy('p.service_code_snapshot', 'p.service_name_snapshot')->get();
        $routes = $s->packages()->joinSub($s->vouchers()->select('v.id'), 'selected', 'selected.id', '=', 'p.payment_voucher_id')
            ->selectRaw("'route' dimension, COALESCE(r.name,'Chưa phân loại') label, SUM(p.shipping_fee) amount")->groupBy('r.id', 'r.name')->get();

        return $fees->concat($warehouses)->concat($services)->concat($routes)->map(fn ($r) => ['dimension' => $r->dimension, 'label' => $r->label, 'amount' => FinancialReportScope::money($r->amount)])->all();
    }

    public function rows(FinancialReportScope $s): array
    {
        $query = $s->vouchers()->leftJoin('payment_collection_authorizations as a', 'a.payment_voucher_id', '=', 'v.id')
            ->selectRaw('v.id, v.id voucherId, v.voucher_code code, v.voucher_code voucherCode, v.voucher_type voucherType, v.created_at date, c.name customer, v.status status, v.total_amount amount, v.paid_amount paid, GREATEST(0,ROUND(v.total_amount)-ROUND(v.paid_amount)) remaining, a.due_at dueAt');
        $search = mb_substr(trim((string) ($s->input['detailSearch'] ?? '')), 0, 150);
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('v.voucher_code', 'like', '%'.$search.'%')->orWhere('c.name', 'like', '%'.$search.'%'));
        }

        return $s->page($query, ['date' => 'v.created_at', 'amount' => 'v.total_amount', 'remaining' => 'remaining', 'code' => 'v.voucher_code', 'customer' => 'c.name', 'paid' => 'v.paid_amount', 'status' => 'v.status']);
    }

    public function components(FinancialReportScope $s): array
    {
        $q = $this->items($s)->join('payment_vouchers as v', 'v.id', '=', 'd.payment_voucher_id')->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')
            ->leftJoin('payment_voucher_packages as p', function ($join) {
                $join->on('p.id', '=', 'd.reference_id')->on('p.payment_voucher_id', '=', 'd.payment_voucher_id')->where('d.reference_type', 'PaymentVoucherPackage');
            })->leftJoin('orders as o', 'o.id', '=', 'p.order_id')
            ->selectRaw('d.id, v.voucher_code code, v.id voucherId, v.voucher_code voucherCode, c.name customer, v.created_at date, v.status status,
                d.item_type category, d.amount amount, d.description reason, o.order_code orderCode')
            ->selectSub(DB::table('invoices as i')->whereColumn('i.payment_voucher_id', 'v.id')->whereIn('i.status', ['issued', 'confirmed'])->select('i.invoice_code')->limit(1), 'invoiceCode');

        return $s->page($q, ['date' => 'v.created_at', 'amount' => 'd.amount']);
    }

    public function timeline(FinancialReportScope $s): array
    {
        return $s->vouchers()->selectRaw($s->period('v.created_at').' period, SUM(v.total_amount) amount')->groupBy('period')->orderBy('period')
            ->pluck('amount', 'period')->map(fn ($v) => FinancialReportScope::money($v))->all();
    }
}
