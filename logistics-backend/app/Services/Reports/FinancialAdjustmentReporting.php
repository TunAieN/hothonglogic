<?php

namespace App\Services\Reports;

use App\Services\Finance\FinancialSchema;
use Illuminate\Support\Facades\DB;

final class FinancialAdjustmentReporting
{
    public function groups(FinancialReportScope $scope): array
    {
        if(!FinancialSchema::installed())return [];
        return DB::table('payment_allocations as p')->whereIn('p.payment_voucher_id',$scope->vouchers()->select('v.id'))
            ->selectRaw("'payment_allocation' dimension,CONCAT(p.component_type,' / ',JSON_UNQUOTE(JSON_EXTRACT(p.allocation_snapshot,'$.source_role'))) label,SUM(p.amount_vnd) amount")
            ->groupBy('label')
            ->get()->map(fn($row)=>['dimension'=>$row->dimension,'label'=>$row->label,'amount'=>FinancialReportScope::money($row->amount)])->all();
    }

    public function totals(FinancialReportScope $scope): array
    {
        $result=['goods_reductions'=>0,'purchase_fee_reductions'=>0,'adjustment_reversals'=>0,'refund_external'=>0,'refund_wallet'=>0];
        if(!FinancialSchema::installed())return $result;
        $vouchers=$scope->vouchers(false,true)->select('v.id');
        $adjustments=DB::table('financial_adjustments as a')->where('a.status','posted')->where(function($q)use($vouchers){
            $q->whereIn('a.original_voucher_id',clone $vouchers)->orWhereExists(fn($p)=>$p->selectRaw('1')->from('financial_adjustment_applications as ap')
                ->join('financial_adjustment_items as ai','ai.id','=','ap.adjustment_item_id')->whereColumn('ai.adjustment_id','a.id')->whereIn('ap.payment_voucher_id',clone $vouchers));
        });
        $scope->dates($adjustments,'a.posted_at');
        $lines=(clone $adjustments)->join('financial_adjustment_items as d','d.adjustment_id','=','a.id')->selectRaw("d.component_type,
            SUM(CASE WHEN a.adjustment_type='credit' THEN d.amount_vnd ELSE -d.amount_vnd END) reduction")->groupBy('d.component_type')->pluck('reduction','d.component_type');
        $result['goods_reductions']=FinancialReportScope::money($lines['order_amount']??0);
        $result['purchase_fee_reductions']=FinancialReportScope::money($lines['purchase_fee']??0);
        $result['adjustment_reversals']=FinancialReportScope::money((clone $adjustments)->where('a.adjustment_type','debit')->sum('a.total_amount_vnd'));
        $refunds=DB::table('refund_requests as r')->whereNotNull('r.financial_adjustment_id')->whereIn('r.status',['executed','reconciled'])
            ->whereNull('r.reversal_ledger_id')->whereExists(fn($a)=>$a->selectRaw('1')->from('refund_allocations as ra')->join('payment_allocations as pa','pa.id','=','ra.payment_allocation_id')
                ->whereColumn('ra.refund_request_id','r.id')->whereIn('ra.status',['executed','reconciled'])->whereIn('pa.payment_voucher_id',clone $vouchers));
        $scope->dates($refunds,'r.executed_at');
        $result['refund_external']=FinancialReportScope::money((clone $refunds)->where('r.settlement_method','manual')->sum('r.amount_vnd'));
        $result['refund_wallet']=FinancialReportScope::money((clone $refunds)->where('r.settlement_method','wallet')->sum('r.amount_vnd'));
        return $result;
    }
}
