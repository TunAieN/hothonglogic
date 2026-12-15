<?php

namespace App\Services\Finance;

use App\Models\{FinancialAdjustment, Order, PaymentVoucher, SupportCase};

final class FinancialReadService
{
    public function preloadVoucherDocuments(iterable $vouchers): void
    {
        $vouchers=collect($vouchers);$ids=$vouchers->whereNotNull('financial_version')->pluck('id')->all();
        if(!FinancialSchema::installed() || $ids===[]){foreach($vouchers as $voucher)$voucher->setRelation('financialAdjustmentDocuments',collect());return;}
        $documents=FinancialAdjustment::with('items.application')->where('status','posted')->whereIn('customer_id',$vouchers->pluck('customer_id')->unique())
            ->where(fn($q)=>$q->whereIn('original_voucher_id',$ids)->orWhereHas('items.application',fn($a)=>$a->whereIn('payment_voucher_id',$ids)))->orderBy('id')->get();
        foreach($vouchers as $voucher){
            $owned=$documents->filter(fn($doc)=>(int)$doc->customer_id===(int)$voucher->customer_id && ((int)$doc->original_voucher_id===(int)$voucher->id
                || $doc->items->contains(fn($line)=>(int)$line->application?->payment_voucher_id===(int)$voucher->id)));
            $voucher->setRelation('financialAdjustmentDocuments',$owned);
        }
    }

    public function voucherDocuments(PaymentVoucher $voucher): array
    {
        if(!$voucher->relationLoaded('financialAdjustmentDocuments'))$this->preloadVoucherDocuments([$voucher]);
        return $voucher->getRelation('financialAdjustmentDocuments')->map(fn($doc)=>$doc->only([
            'id','adjustment_code','adjustment_type','total_amount_vnd','status','posted_at','original_voucher_id','original_invoice_id','reversal_of_id']))->values()->all();
    }

    public function positionSummary(PaymentVoucher $voucher): ?array
    {
        if(!$voucher->financial_version)return null;
        return array_intersect_key($voucher->financial_position??[],array_flip(['version','original_gross_vnd','original_payable_vnd','net_obligation_vnd','adjustments_vnd',
            'net_payable_vnd','net_paid_vnd','remaining_vnd','excess_vnd','settled_vnd','prepaid_vnd','refunded_vnd','transferred_vnd']));
    }

    public function caseDocuments(SupportCase $case, bool $customer = false): array
    {
        if(!FinancialSchema::installed())return [];
        $documents=FinancialAdjustment::with('items')->where('support_case_id',$case->id)->where('customer_id',$case->customer_id)
            ->when($customer,fn($q)=>$q->where('status','posted'))->orderByDesc('id')->get();
        return $documents->map(function($doc) use($customer){
            if(!$customer)return $doc->toArray();
            return $doc->only(['id','adjustment_code','adjustment_type','total_amount_vnd','status','posted_at','original_voucher_id','original_invoice_id','reversal_of_id'])+
                ['items'=>$doc->items->map(fn($line)=>$line->only(['order_id','order_item_id','component_type','affected_quantity','amount_vnd']))->all()];
        })->all();
    }

    public function orderSummary(Order $order): ?array
    {
        if(!$order->financial_policy_version || !FinancialSchema::installed())return null;
        $documents=FinancialAdjustment::with('items')->where('customer_id',$order->customer_id)->where('status','posted')
            ->whereHas('items',fn($q)=>$q->where('order_id',$order->id))->orderBy('id')->get();
        $goods=0;$fee=0;
        foreach($documents as $doc)foreach($doc->items->where('order_id',$order->id) as $line){
            $amount=($doc->adjustment_type==='credit'?1:-1)*$line->amount_vnd;
            if($line->component_type==='order_amount')$goods+=$amount;
            elseif($line->component_type==='purchase_fee')$fee+=$amount;
        }
        $charge=\App\Models\OrderServiceCharge::where('order_id',$order->id)->first();
        return ['original_goods_vnd'=>$order->product_total_vnd,'goods_reduction_vnd'=>$goods,'net_goods_vnd'=>$order->product_total_vnd-$goods,
            'original_fee_vnd'=>$charge?->final_amount_vnd ?? 0,'fee_reduction_vnd'=>$fee,'net_fee_vnd'=>($charge?->final_amount_vnd ?? 0)-$fee,
            'position'=>$this->orderPosition($order),'documents'=>$documents->map(fn($doc)=>$doc->only(['id','adjustment_code','adjustment_type','total_amount_vnd','support_case_id','reversal_of_id']))->all()];
    }

    public function orderPosition(Order $order): array
    {
        if(!FinancialSchema::installed())return ['trusted'=>false];
        $vouchers=PaymentVoucher::where('customer_id',$order->customer_id)->whereNull('cancelled_at')
            ->where(fn($q)=>$q->where('order_id',$order->id)->orWhereHas('packages',fn($p)=>$p->where('order_id',$order->id)))
            ->orderBy('id')->get();
        $finals=$vouchers->reject(fn ($voucher) => $voucher->isDeposit());
        // The deposit's money is represented in the final voucher. Count it once.
        $active=$finals->isNotEmpty() ? $finals : $vouchers;
        if($active->isEmpty() && $order->financial_policy_version && $order->exchange_rate_locked_at){
            $charge=\App\Models\OrderServiceCharge::where('order_id',$order->id)->first();
            if(!$charge)return ['trusted'=>false,'notice'=>'Chưa khóa nghĩa vụ phí.'];
            $changes=(int)\App\Models\FinancialAdjustmentItem::where('order_id',$order->id)->whereHas('adjustment',fn($q)=>$q->where('status','posted'))
                ->with('adjustment')->get()->sum(fn($line)=>($line->adjustment->adjustment_type==='credit'?1:-1)*$line->amount_vnd);
            $net=$order->product_total_vnd+$charge->final_amount_vnd-$changes;
            abort_if($net<0,409,'Nghĩa vụ gốc/điều chỉnh chưa đối chiếu được.');
            return ['trusted'=>true,'stage'=>'unbilled','remaining_vnd'=>0,'excess_vnd'=>0,'settled_vnd'=>0,'net_obligation_vnd'=>$net,
                'unbilled_obligation_vnd'=>$net,'costs_complete'=>false,'vouchers'=>[],
                'notice'=>'Nghĩa vụ hàng/phí đã khóa chưa lập phiếu; chưa phải số được thu ngay. Chi phí logistics sẽ đối chiếu khi quyết toán.'];
        }
        if($active->isEmpty() || $active->contains(fn($v)=>!$v->financial_version))return ['trusted'=>false,'notice'=>'Cần đối soát nguồn lịch sử; không tự tái dựng phân bổ.'];
        $positions=[];$remaining=0;$excess=0;$settled=0;$obligation=0;
        foreach($active as $voucher){
            $position=app(PaymentAllocationService::class)->position($voucher);
            $one=$position['orders'][(string)$order->id] ?? null;
            abort_unless($one,409,'Đơn không khớp snapshot tài chính.');
            $positions[]=['voucher_id'=>$voucher->id,'voucher_code'=>$voucher->voucher_code,'voucher_type'=>$voucher->voucher_type,...$one];
            $remaining+=$one['remaining_vnd'];$excess+=$one['excess_vnd'];$settled+=$one['settled_vnd'];$obligation+=$one['obligation_vnd'];
        }
        return ['trusted'=>true,'stage'=>$finals->isEmpty()?'advance':'settlement','remaining_vnd'=>$remaining,'excess_vnd'=>$excess,
            'settled_vnd'=>$settled,'net_obligation_vnd'=>$obligation,'vouchers'=>$positions];
    }
}
