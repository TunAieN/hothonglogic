<?php

namespace App\Services\Reports;

use App\Services\Finance\FinancialSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PurchaseFeeFinancialReporting
{
    /** Keep original charge values; derive the current obligation from posted documents. */
    public function enrich(Builder $query): array
    {
        if(!FinancialSchema::installed())return ['net'=>'f.final_amount_vnd','reduced'=>'0','performed'=>'NULL','allocated'=>'NULL','external'=>'NULL','wallet'=>'NULL','refunded'=>'NULL','remaining'=>'NULL'];
        $credits=DB::table('financial_adjustment_items as i')->join('financial_adjustments as a','a.id','=','i.adjustment_id')
            ->where('a.status','posted')->where('i.component_type','purchase_fee')->whereNotNull('i.service_charge_id')
            ->selectRaw("i.service_charge_id,SUM(CASE WHEN a.adjustment_type='credit' THEN i.amount_vnd ELSE -i.amount_vnd END) amount")->groupBy('i.service_charge_id');
        $paid=DB::table('payment_allocations as p')->leftJoin('payment_transactions as t','t.id','=','p.payment_transaction_id')->whereNotNull('p.service_charge_id')
            ->selectRaw("p.service_charge_id,SUM(p.amount_vnd) amount,
                SUM(CASE WHEN t.payment_method IN ('cash','bank_transfer','sepay') AND NOT ".FinancialReportScope::qaSql('t')." THEN p.amount_vnd ELSE 0 END) external_amount,
                SUM(CASE WHEN p.source_ledger_id IS NOT NULL OR t.payment_method='customer_balance' THEN p.amount_vnd ELSE 0 END) wallet_amount")->groupBy('p.service_charge_id');
        $refunds=DB::table('refund_allocations as r')->join('financial_adjustment_items as i','i.id','=','r.financial_adjustment_item_id')
            ->whereIn('r.status',['executed','reconciled'])->where('i.component_type','purchase_fee')->selectRaw('i.service_charge_id,SUM(r.amount_vnd) amount')->groupBy('i.service_charge_id');
        $executed=DB::table('purchase_execution_items')->selectRaw('order_id,SUM(goods_value_vnd) goods')->groupBy('order_id');
        $query->leftJoinSub($credits,'fee_credit','fee_credit.service_charge_id','=','f.id')->leftJoinSub($paid,'fee_paid','fee_paid.service_charge_id','=','f.id')
            ->leftJoinSub($refunds,'fee_refund','fee_refund.service_charge_id','=','f.id')->leftJoinSub($executed,'fee_execution','fee_execution.order_id','=','o.id');
        $net='GREATEST(0,f.final_amount_vnd-COALESCE(fee_credit.amount,0))';
        $known=fn($sql)=>"CASE WHEN o.financial_policy_version IS NOT NULL THEN $sql ELSE NULL END";
        // Match the locked snapshot using exact DECIMAL arithmetic, one aggregate per charge.
        $earned = "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(f.calculation_snapshot,'$.calculation_method')) = 'progressive_tier'
            THEN (SELECT ROUND(SUM(GREATEST(0, LEAST(COALESCE(fee_execution.goods,0), COALESCE(b.hi,fee_execution.goods,0))
                - GREATEST(0,b.lo-1)) * b.pct) / 100,0)
                FROM JSON_TABLE(f.calculation_snapshot, '$.tiers[*]' COLUMNS (
                    lo DECIMAL(20,0) PATH '$.amount_from_vnd', hi DECIMAL(20,0) PATH '$.amount_to_vnd',
                    pct DECIMAL(8,4) PATH '$.percentage')) AS b)
            ELSE ROUND(COALESCE(fee_execution.goods,0)*f.percentage/100,0) END";
        return ['net'=>$net,'reduced'=>'COALESCE(fee_credit.amount,0)',
            'performed'=>$known("LEAST(f.final_amount_vnd,$earned)"),
            'allocated'=>$known('COALESCE(fee_paid.amount,0)'), 'external'=>$known('COALESCE(fee_paid.external_amount,0)'), 'wallet'=>$known('COALESCE(fee_paid.wallet_amount,0)'),
            'refunded'=>$known('COALESCE(fee_refund.amount,0)'), 'remaining'=>$known('GREATEST(0,'.$net.'-COALESCE(fee_paid.amount,0))')];
    }

    public function totals(Builder $query, array $sql): array
    {
        $parts=['SUM('.$sql['net'].') net_fee_vnd','SUM('.$sql['reduced'].') reductions_vnd',
            "SUM(CASE WHEN f.status='billed' AND f.active_voucher_id IS NOT NULL THEN ".$sql['net']." ELSE 0 END) net_billed_vnd"];
        foreach(['performed','allocated','external','wallet','refunded','remaining'] as $key){
            $parts[]='CASE WHEN COUNT(*)=COUNT('.$sql[$key].') THEN COALESCE(SUM('.$sql[$key].'),0) ELSE NULL END '.$key.'_vnd';
        }
        return (array)(clone $query)->selectRaw(implode(',',$parts))->first();
    }
}
