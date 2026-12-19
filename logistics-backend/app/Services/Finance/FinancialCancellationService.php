<?php

namespace App\Services\Finance;

use App\Models\{CaseResolution, FinancialAdjustmentItem, Order, OrderServiceCharge, PaymentVoucher, RefundAllocation, SupportCase, User};
use App\Services\Fees\PurchaseFeeService;
use App\Services\Payments\PaymentVoucherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FinancialCancellationService
{
    public function inspect(Order $order): array
    {
        $fail=fn($reason)=>['can_request'=>true,'can_cancel'=>false,'reason'=>$reason];
        if(!FinancialSchema::installed())return $fail('Thiếu cấu trúc quyết toán tài chính.');
        $case=SupportCase::where('order_id',$order->id)->where('customer_id',$order->customer_id)->where('type','cancel')->whereNotIn('status',['closed','rejected','resolved'])
            ->whereHas('resolution',fn($q)=>$q->where('plan','cancel')->whereNotNull('approved_by')->whereNotNull('approved_at'))->latest('id')->first();
        if(!$case)return $fail('Cần hồ sơ hủy và phương án được phê duyệt.');
        $goods=FinancialAdjustmentItem::where('order_id',$order->id)->where('component_type','order_amount')->whereHas('adjustment',fn($q)=>$q->where('status','posted'))->with('adjustment')->get();
        $reduced=(int)$goods->sum(fn($line)=>($line->adjustment->adjustment_type==='credit'?1:-1)*$line->amount_vnd);
        if($reduced!==$order->product_total_vnd)return $fail('Cần chứng từ giảm toàn bộ tiền hàng theo kết quả shop được duyệt trước khi hủy nguồn.');
        if(!$goods->contains(fn($line)=>(int)$line->adjustment->support_case_id===(int)$case->id))return $fail('Cần căn cứ quyết toán thuộc hồ sơ hủy hiện tại.');
        try{$feeProblem=$this->unperformedFeeProblem($order);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $error){return $fail($error->getMessage());}
        if($feeProblem)return $fail($feeProblem);
        if($order->orderTrackings()->exists() || $order->cnPackages()->exists())return $fail('Còn vận đơn/kiện thực tế; cần xử lý nguồn logistics trước khi hủy.');
        if(FinancialAdjustmentItem::where('order_id',$order->id)->whereHas('adjustment',fn($q)=>$q->whereIn('status',['draft','pending_approval','approved']))->exists())return $fail('Còn chứng từ tài chính chờ xử lý.');
        if(RefundAllocation::whereHas('adjustmentItem',fn($q)=>$q->where('order_id',$order->id))->whereIn('status',['reserved','executed'])->exists())return $fail('Cần thực hiện và đối soát các khoản hoàn đang xử lý.');
        $position=app(FinancialReadService::class)->orderPosition($order);
        if(!$position['trusted'])return $fail('Chưa có phiếu quyết toán/phân bổ đủ tin cậy.');
        if($position['excess_vnd']>0)return $fail('Còn tiền thừa thực tế cần hoàn và đối soát trước khi hủy nguồn.');
        $vouchers=$order->paymentVouchers()->whereNull('cancelled_at')->get();
        foreach($vouchers as $voucher){
            if(!$voucher->financial_version || !in_array($voucher->voucher_type,['deposit','financial_settlement'],true)
                || $voucher->packages()->exists() || $voucher->deliveryRequest()->exists() || $voucher->collectionAuthorization()->exists()
                || $voucher->paymentIntents()->where('status','pending')->exists()
                || $voucher->paymentIntents()->whereHas('webhookEvents',fn($q)=>$q->whereIn('status',['received','processing','retryable_failed','reconciliation_needed']))->exists())
                return $fail('Còn chứng từ, giao nhận hoặc thanh toán chưa xử lý an toàn.');
        }
        return ['can_request'=>true,'can_cancel'=>true,'reason'=>'Đã giảm tiền hàng và đối soát tiền thừa; công mua còn giữ được theo dõi ở phiếu quyết toán riêng.',
            'retained_debt_vnd'=>$position['remaining_vnd'],'case_id'=>$case->id];
    }

    /** No physical shipment is invented. This bills only existing locked components. */
    public function ensureSettlement(SupportCase $case, User $actor): ?PaymentVoucher
    {
        if($case->type!=='cancel' || !$case->order_id)return null;
        abort_unless(DB::transactionLevel(),409,'Quyết toán hủy cần transaction tài chính.');
        $order=Order::lockForUpdate()->findOrFail($case->order_id);
        if ($order->service_order_kind === 'consignment') return null;
        if(!$order->financial_policy_version)return null;
        $goods=FinancialAdjustmentItem::with('adjustment')->where('order_id',$order->id)->where('component_type','order_amount')->whereHas('adjustment',fn($q)=>$q->where('status','posted'))->get();
        if((int)$goods->sum(fn($r)=>($r->adjustment->adjustment_type==='credit'?1:-1)*$r->amount_vnd)!==$order->product_total_vnd)return null;
        $resolution=CaseResolution::where('support_case_id',$case->id)->where('plan','cancel')->whereNotNull('approved_by')->first();
        abort_unless($resolution && $resolution->approved_at && !$order->orderTrackings()->exists() && !$order->cnPackages()->exists(),409,'Quyết toán hủy cần phương án duyệt và chưa có logistics chưa xử lý.');
        $feeProblem=$this->unperformedFeeProblem($order);abort_if($feeProblem,409,$feeProblem ?? '');
        $existing=PaymentVoucher::where('order_id',$order->id)->where('voucher_type','!=','deposit')->whereNull('cancelled_at')->lockForUpdate()->first();
        if($existing){abort_unless($existing->financial_version,409,'Phiếu cũ chưa phân bổ tin cậy.');return $existing;}
        $charges=OrderServiceCharge::where('order_id',$order->id)->lockForUpdate()->get();
        abort_unless($charges->every(fn($c)=>$c->status==='confirmed' && !$c->active_voucher_id),409,'Khoản phí đã lập nguồn khác; cần đối soát trước.');
        $engine=app(PaymentAllocationService::class);$prepaid=0;
        foreach($order->paymentVouchers()->where('voucher_type','deposit')->whereNull('cancelled_at')->lockForUpdate()->get() as $source){
            abort_unless($source->financial_version,409,'Cọc lịch sử chưa phân bổ.');
            foreach($engine->availableRows($source) as $entry)$prepaid+=$entry['available_vnd'];
        }
        $gross=$order->product_total_vnd+(int)$charges->sum('final_amount_vnd');
        abort_if($prepaid>$gross,409,'Cọc còn áp dụng vượt nghĩa vụ gốc.');
        $voucher=PaymentVoucher::create(['voucher_code'=>'QT-'.Str::ulid(),'request_uuid'=>(string)Str::uuid(),'voucher_type'=>'financial_settlement',
            'order_id'=>$order->id,'customer_id'=>$order->customer_id,'created_by'=>$actor->id,'status'=>'waiting_payment',
            'subtotal'=>$gross,'discount_amount'=>$prepaid,'total_amount'=>$gross-$prepaid,'paid_amount'=>0,
            'note'=>'Quyết toán hủy theo '.$case->code.'; giữ nguyên giá gốc và chứng từ điều chỉnh. Không phải phiếu vận chuyển.']);
        $voucher->items()->create(['item_type'=>'order_amount','description'=>'Tiền hàng gốc đơn '.$order->order_code,'quantity'=>1,'unit_price'=>$order->product_total_vnd,'amount'=>$order->product_total_vnd,
            'metadata'=>['settlement_support_case_id'=>$case->id,'order_id'=>$order->id]]);
        if($prepaid)$voucher->items()->create(['item_type'=>'deposit_applied','description'=>'Cọc còn áp dụng có nguồn phân bổ','quantity'=>1,'unit_price'=>-$prepaid,'amount'=>-$prepaid]);
        app(PurchaseFeeService::class)->bill($voucher,$charges->toArray());
        $engine->initialize($voucher);$engine->rebalance($voucher,'settlement-'.$voucher->id);$position=$engine->refresh($voucher);
        $voucher->update(['status'=>$position['remaining_vnd']===0?'paid':($position['settled_vnd']>0?'partial_paid':'waiting_payment')]);
        if($voucher->status==='paid')app(PaymentVoucherService::class)->issueInvoice($voucher->id,enforcePermission:false);
        return $voucher;
    }

    public function withApprovedCancellation(Order $order, SupportCase $case, callable $write): mixed
    {
        $state=$this->inspect($order);abort_unless($state['can_cancel'] && (int)$state['case_id']===(int)$case->id,422,$state['reason']);
        $key='purchase-finance.cancellation.'.$order->id;
        abort_if(app()->bound($key),409,'Hủy đơn đang được xử lý.');
        app()->instance($key,['case_id'=>$case->id]);
        try{return $write();}finally{app()->forgetInstance($key);}
    }

    public function assertCancellationContext(Order $order): void
    {
        abort_unless(DB::transactionLevel() && app()->bound('purchase-finance.cancellation.'.$order->id),409,
            'Đơn có chính sách tài chính cần quyết toán/hủy qua Support Center đã duyệt.');
    }

    private function unperformedFeeProblem(Order $order): ?string
    {
        $charge=OrderServiceCharge::where('order_id',$order->id)->first();
        if(!$charge)return 'Chưa có căn cứ phí gốc để quyết toán hủy.';
        $executed=app(PurchaseExecutionService::class)->inspect($order);
        $performed=array_sum(array_column($executed,'goods_value_vnd'));
        $earned = ($charge->calculation_snapshot['calculation_method'] ?? '') === 'progressive_tier'
            ? app(\App\Services\Fees\PurchaseFeeCalculator::class)->lockedProgressive($performed, $charge->calculation_snapshot)
            : \Brick\Math\BigDecimal::of($performed)->multipliedBy($charge->percentage)->dividedBy(100,0,\Brick\Math\RoundingMode::HALF_UP)->toInt();
        $reductions=(int)FinancialAdjustmentItem::with('adjustment')->where('service_charge_id',$charge->id)->whereHas('adjustment',fn($q)=>$q->where('status','posted'))->get()
            ->sum(fn($line)=>($line->adjustment->adjustment_type==='credit'?1:-1)*$line->amount_vnd);
        return $charge->final_amount_vnd-$reductions>min($earned,$charge->final_amount_vnd)
            ? 'Còn tính phí cho phần chưa thực hiện công mua; cần phương án giảm đúng phần này trước khi quyết toán hủy.' : null;
    }

    public static function isApprovedSettlement(PaymentVoucher $voucher): bool
    {
        if(!$voucher->financial_version || $voucher->voucher_type!=='financial_settlement')return false;
        $caseId=$voucher->financial_snapshot['settlement_support_case_id'] ?? null;
        return $caseId && SupportCase::whereKey($caseId)->where('order_id',$voucher->order_id)->where('customer_id',$voucher->customer_id)->where('type','cancel')
            ->whereHas('resolution',fn($q)=>$q->where('plan','cancel')->whereNotNull('approved_by')->whereNotNull('approved_at'))->exists();
    }
}
