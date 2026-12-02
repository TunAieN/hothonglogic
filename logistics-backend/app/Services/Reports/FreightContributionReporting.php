<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

final class FreightContributionReporting
{
    public function query(FinancialReportScope $s)
    {
        // Reject ambiguous package reuse rather than charging an allocation twice.
        $uses = DB::table('payment_voucher_packages as px')->join('payment_vouchers as vx', 'vx.id', '=', 'px.payment_voucher_id')
            ->join('vn_packages as vpx', 'vpx.id', '=', 'px.vn_package_id')->whereIn('vx.status', ['waiting_payment', 'partial_paid', 'paid'])
            ->selectRaw('vpx.cn_package_id, COUNT(*) uses')->groupBy('vpx.cn_package_id');
        $allocationTotals = DB::table('partner_batch_cost_allocations')->selectRaw('partner_batch_cost_id, SUM(allocated_amount) allocated_total')->groupBy('partner_batch_cost_id');
        $q = $s->packages()->joinSub($s->vouchers()->select('v.id', 'v.voucher_code', 'v.status', 'v.created_at'), 'v', 'v.id', '=', 'p.payment_voucher_id')
            ->leftJoin('partner_batch_cost_allocations as ca', function ($join) {
                $join->on('ca.partner_batch_cost_id', '=', 'bc.id')->on('ca.cn_package_id', '=', 'vp.cn_package_id');
            })
            ->leftJoinSub($uses, 'package_uses', 'package_uses.cn_package_id', '=', 'vp.cn_package_id')
            ->leftJoinSub($allocationTotals, 'allocation_totals', 'allocation_totals.partner_batch_cost_id', '=', 'bc.id')
            ->leftJoin('cn_warehouses as cw', 'cw.id', '=', 'cp.warehouse_id')
            ->leftJoin('vn_warehouses as vw', 'vw.id', '=', 'b.destination_warehouse_id');
        // No CNY conversion until an explicit, immutable exchange snapshot contract exists.
        $valid = "bc.status='confirmed' AND bc.currency='VND' AND ca.id IS NOT NULL AND package_uses.uses=1 AND allocation_totals.allocated_total=bc.confirmed_total";
        $q->selectRaw("p.id, v.voucher_code code, p.payment_voucher_id voucherId, v.voucher_code voucherCode, v.created_at date, v.status status,
            vp.tracking_number_snapshot packageCode, b.batch_code batchCode, r.name route, lp.name partner,
            cw.name cnWarehouse, vw.name vnWarehouse, p.shipping_rate_id customerRateId, bc.rate_card_id partnerRateId,
            COALESCE(p.service_name_snapshot,'Chưa phân loại') service, p.chargeable_weight weight, p.shipping_fee amount,
            bc.estimated_total batchEstimated, bc.currency currency,
            CASE WHEN $valid THEN ca.allocated_amount ELSE NULL END confirmedCost,
            CASE WHEN $valid THEN p.shipping_fee-ca.allocated_amount ELSE NULL END contribution,
            CASE WHEN $valid AND p.shipping_fee>0 THEN ROUND((p.shipping_fee-ca.allocated_amount)/p.shipping_fee*100,2) ELSE NULL END margin,
            CASE WHEN package_uses.uses>1 THEN 'ambiguous_package' WHEN bc.currency <> 'VND' THEN 'missing_fx_snapshot'
                WHEN bc.status='confirmed' AND allocation_totals.allocated_total <> bc.confirmed_total THEN 'allocation_mismatch'
                WHEN $valid THEN 'confirmed' WHEN bc.status='estimated' THEN 'estimated' ELSE 'missing' END costStatus,
            CASE WHEN ".FinancialReportScope::demoSql().' THEN 1 ELSE 0 END demo');

        return DB::query()->fromSub($q, 'freight');
    }

    public function totals(FinancialReportScope $s): array
    {
        $r = $this->query($s)->selectRaw('COUNT(*) packages, COUNT(confirmedCost) covered, SUM(confirmedCost) confirmed, SUM(contribution) contribution')->first();

        return ['confirmedCost' => $r->covered ? FinancialReportScope::money($r->confirmed) : null,
            'contribution' => $r->covered ? FinancialReportScope::money($r->contribution) : null,
            'coverage' => $r->packages ? round($r->covered / $r->packages * 100, 2) : null,
            'costPackages' => (int) $r->packages, 'costCoveredPackages' => (int) $r->covered];
    }

    public function rows(FinancialReportScope $s): array
    {
        $query = $this->query($s);
        if ($s->input['freightMissingOnly'] ?? false) {
            $query->whereNull('confirmedCost');
        }

        return $s->page($query, ['date' => 'date', 'amount' => 'amount', 'contribution' => 'contribution']);
    }

    public function groups(FinancialReportScope $s): array
    {
        $rows = $this->query($s)->selectRaw('service, SUM(amount) freight, SUM(confirmedCost) confirmed, COUNT(*) packages, COUNT(confirmedCost) covered')->groupBy('service')->get();
        $result = [];
        foreach ($rows as $r) {
            $result[] = ['dimension' => 'freightCustomer', 'label' => $r->service, 'amount' => FinancialReportScope::money($r->freight)];
            if ($r->covered) {
                $result[] = ['dimension' => 'freightCost', 'label' => $r->service, 'amount' => FinancialReportScope::money($r->confirmed)];
            }
        }

        return $result;
    }
}
