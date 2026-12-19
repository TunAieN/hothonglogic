<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

final class SalesReporting
{
    public const SERVICE_TYPES = ['shipping_fee', 'weight_fee', 'surcharge', 'purchase_fee', 'vas_fee', 'storage_fee'];

    private function vouchers(FinancialReportScope $s)
    {
        $query=$s->vouchers()->where('v.voucher_type', '!=', 'shipping_deposit');
        if(!\App\Services\Finance\FinancialSchema::installed())return $query;
        // Transferred advances are represented by the final obligation. Their
        // actual receipt remains in CashCollectionReporting on its original date.
        return $query->where(fn($q)=>$q->whereNull('v.financial_version')->orWhere('v.voucher_type','!=','deposit')->orWhereNotExists(
            fn($final)=>$final->selectRaw('1')->from('payment_vouchers as final')->where('final.voucher_type','!=','deposit')
                ->whereNotNull('final.financial_version')->whereNull('final.cancelled_at')->whereColumn('final.customer_id','v.customer_id')
                ->where(fn($orders)=>$orders->whereColumn('final.order_id','v.order_id')->orWhereExists(fn($p)=>$p->selectRaw('1')->from('payment_voucher_packages as p')
                    ->whereColumn('p.payment_voucher_id','final.id')->whereColumn('p.order_id','v.order_id')))));
    }

    public function items(FinancialReportScope $s)
    {
        $original=DB::table('payment_voucher_items as d')->joinSub($this->vouchers($s)->select('v.id'), 'selected', 'selected.id', '=', 'd.payment_voucher_id')
            ->selectRaw('d.id,d.payment_voucher_id,d.item_type,d.amount,d.description,d.reference_type,d.reference_id,d.created_at,0 is_financial_adjustment');
        if(!\App\Services\Finance\FinancialSchema::installed())return DB::query()->fromSub($original,'d');
        $adjustments=DB::table('financial_adjustment_applications as ap')->join('financial_adjustment_items as f','f.id','=','ap.adjustment_item_id')
            ->join('financial_adjustments as a','a.id','=','f.adjustment_id')->where('a.status','posted')
            ->joinSub($this->vouchers($s)->select('v.id'),'selected','selected.id','=','ap.payment_voucher_id')
            ->selectRaw("-f.id id,ap.payment_voucher_id,f.component_type item_type,CASE WHEN a.adjustment_type='credit' THEN -f.amount_vnd ELSE f.amount_vnd END amount,
                f.reason description,'FinancialAdjustment' reference_type,a.id reference_id,a.posted_at created_at,1 is_financial_adjustment");
        return DB::query()->fromSub($original->unionAll($adjustments),'d');
    }

    /** Count each order once per customer across vouchers with service components in the period. */
    public function serviceOrderCounts(FinancialReportScope $scope)
    {
        $selected = $this->items($scope)->whereIn('d.item_type', self::SERVICE_TYPES)
            ->select('d.payment_voucher_id')->distinct();
        $vouchers = DB::table('payment_vouchers as v')
            ->joinSub($selected, 'service_vouchers', 'service_vouchers.payment_voucher_id', '=', 'v.id');
        $orders = (clone $vouchers)->whereNotNull('v.order_id')->select('v.customer_id', 'v.order_id')
            ->union($vouchers->join('payment_voucher_packages as p', 'p.payment_voucher_id', '=', 'v.id')
                ->whereNotNull('p.order_id')->select('v.customer_id', 'p.order_id'));

        return DB::query()->fromSub($orders, 'linked_orders')->join('orders as o', function ($join) {
            $join->on('o.id', '=', 'linked_orders.order_id')->on('o.customer_id', '=', 'linked_orders.customer_id');
        })->selectRaw('linked_orders.customer_id, COUNT(*) AS total')->groupBy('linked_orders.customer_id');
    }

    public function totals(FinancialReportScope $s): array
    {
        $net=\App\Models\PaymentVoucher::netObligationSql('v');
        $v = $this->vouchers($s)->selectRaw('COALESCE(SUM('.$net.'),0) payable, COUNT(*) vouchers')->first();
        $i = $this->items($s)->selectRaw("COALESCE(SUM(CASE WHEN d.amount>0 AND d.is_financial_adjustment=0 THEN d.amount ELSE 0 END),0) positive,
            COALESCE(SUM(CASE WHEN d.amount<0 OR d.is_financial_adjustment=1 THEN d.amount ELSE 0 END),0) adjustments")
            ->selectRaw('COALESCE(SUM(CASE WHEN d.item_type IN ('.implode(',', array_fill(0, count(self::SERVICE_TYPES), '?')).') THEN d.amount ELSE 0 END),0) services', self::SERVICE_TYPES)->first();
        $p = DB::table('payment_voucher_packages as p')->joinSub($s->vouchers()->select('v.id'), 'selected', 'selected.id', '=', 'p.payment_voucher_id');
        $orders = DB::query()->fromSub((clone $p)->whereNotNull('p.order_id')->select('p.order_id')
            ->union($s->vouchers()->whereNotNull('v.order_id')->select('v.order_id')), 'order_ids')->distinct()->count('order_id');
        $incomplete = $this->missingComponents($s);

        return ['sales' => $incomplete ? null : FinancialReportScope::money($i->positive), 'adjustments' => $incomplete ? null : FinancialReportScope::money($i->adjustments),
            'payable' => FinancialReportScope::money($v->payable), 'services' => $incomplete ? null : FinancialReportScope::money($i->services),
            'vouchers' => (int) $v->vouchers, 'orders' => $orders, 'packages' => (clone $p)->distinct()->count('p.vn_package_id')];
    }

    public function missingComponents(FinancialReportScope $s): bool
    {
        return $s->vouchers()->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('payment_voucher_items as missing')->whereColumn('missing.payment_voucher_id', 'v.id'))->exists();
    }

    public function groups(FinancialReportScope $s): array
    {
        $fees = $this->items($s)->selectRaw("'fee' dimension, d.item_type label, SUM(d.amount) amount")->groupBy('d.item_type')->get();
        $net=\App\Models\PaymentVoucher::netObligationSql('v');
        $warehouses = $this->vouchers($s)->leftJoin('vn_warehouses as w', 'w.id', '=', 'v.vn_warehouse_id')
            ->selectRaw("'warehouse' dimension, COALESCE(w.name,'Chưa xác định') label, SUM($net) amount")->groupBy('w.id', 'w.name')->get();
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
        $net=\App\Models\PaymentVoucher::netObligationSql('v');$paid=\App\Models\PaymentVoucher::settledSql('v');$remaining=\App\Models\PaymentVoucher::remainingSql('v');
        $query = $s->vouchers()->leftJoin('payment_collection_authorizations as a', 'a.payment_voucher_id', '=', 'v.id')
            ->selectRaw("v.id, v.id voucherId, v.voucher_code code, v.voucher_code voucherCode, v.voucher_type voucherType, v.created_at date, c.name customer, v.status status, $net amount, $paid paid, GREATEST(0,$remaining) remaining, a.due_at dueAt");
        $search = mb_substr(trim((string) ($s->input['detailSearch'] ?? '')), 0, 150);
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('v.voucher_code', 'like', '%'.$search.'%')->orWhere('c.name', 'like', '%'.$search.'%'));
        }

        return $s->page($query, ['date' => 'v.created_at', 'amount' => 'amount', 'remaining' => 'remaining', 'code' => 'v.voucher_code', 'customer' => 'c.name', 'paid' => 'paid', 'status' => 'v.status']);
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
        return $this->vouchers($s)->selectRaw($s->period('v.created_at').' period, SUM('.\App\Models\PaymentVoucher::netObligationSql('v').') amount')->groupBy('period')->orderBy('period')
            ->pluck('amount', 'period')->map(fn ($v) => FinancialReportScope::money($v))->all();
    }
}
