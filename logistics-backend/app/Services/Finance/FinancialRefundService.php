<?php

namespace App\Services\Finance;

use App\Models\{CustomerBalanceLedger, FinancialAdjustment, FinancialAdjustmentItem, Order, PaymentAllocation, PaymentTransaction, PaymentVoucher, RefundAllocation, RefundRequest, SupportCase};
use Illuminate\Support\Facades\DB;

/** Extends Support Center settlement; this service never sends money itself. */
final class FinancialRefundService
{
    /** Read-only upper bound; proposal still checks its approved document and costs. */
    public function sourceCapacity(PaymentTransaction|CustomerBalanceLedger $source, ?int $orderId = null): int
    {
        $engine=app(PaymentAllocationService::class);$field=$source instanceof PaymentTransaction?'payment_transaction_id':'source_ledger_id';
        $rows=$this->sourceRows($source,$orderId ? [$orderId] : PaymentAllocation::where($field,$source->id)->pluck('order_id')->unique()->all());
        $capacity=0;
        foreach($rows->pluck('voucher')->unique('id') as $voucher){
            $available=collect($engine->availableRows($voucher))->filter(fn($entry)=>$rows->contains('id',$entry['allocation']->id))
                ->groupBy(fn($entry)=>$entry['allocation']->order_id);
            $position=$engine->position($voucher);
            foreach($available as $oid=>$entries){
                $reserved=(int)RefundAllocation::where('status','reserved')->whereHas('paymentAllocation',fn($q)=>$q->where('payment_voucher_id',$voucher->id)->where('order_id',$oid))->sum('amount_vnd');
                $capacity+=min((int)$entries->sum('available_vnd'),max(0,($position['orders'][(string)$oid]['excess_vnd']??0)-$reserved));
            }
        }
        return $capacity;
    }

    public function funding(SupportCase $case, int $adjustmentId, PaymentTransaction|CustomerBalanceLedger $source): FinancialAdjustment
    {
        abort_unless(FinancialSchema::installed() && DB::transactionLevel(), 409, 'Cần cấu trúc và khóa tài chính trước khi xét nguồn hoàn.');
        $document=FinancialAdjustment::with('items')->lockForUpdate()->findOrFail($adjustmentId);
        abort_unless((int)$document->support_case_id === (int)$case->id && (int)$document->customer_id === (int)$case->customer_id
            && $document->status === 'posted' && $document->adjustment_type === 'credit', 422, 'Cần chứng từ giảm đã ghi sổ thuộc đúng khách/hồ sơ.');
        $orderIds=$document->items->pluck('order_id')->unique()->all();
        abort_unless(count($orderIds) === 1 && (!$case->order_id || (int)$case->order_id === (int)$orderIds[0]), 422, 'Cần nguồn hoàn tách theo đúng đơn.');
        $rows=$this->sourceRows($source, $orderIds);
        abort_unless($rows->isNotEmpty() && $rows->every(fn($r)=>(bool)$r->voucher->financial_version && (int)$r->voucher->customer_id === (int)$case->customer_id), 409,
            'Nguồn chưa có phân bổ tin cậy thuộc đúng đơn; không bỏ guard cho dữ liệu lịch sử.');
        return $document;
    }

    public function reserve(RefundRequest $refund, SupportCase $case, PaymentTransaction|CustomerBalanceLedger $source): void
    {
        $document=$this->funding($case,(int)$refund->financial_adjustment_id,$source);
        abort_if(FinancialAdjustment::where('reversal_of_id',$document->id)->whereIn('status',['draft','pending_approval','approved','posted'])->exists(), 409, 'Chứng từ giảm đang/đã đảo; không giữ thêm hạn mức hoàn.');
        abort_unless($refund->deduction_vnd === 0 && $refund->source_type !== 'compensation', 422, 'Hoàn theo chứng từ giảm không tạo khấu trừ/bồi thường hay nghĩa vụ mới.');
        $orderId=(int)$document->items->first()->order_id;
        Order::lockForUpdate()->findOrFail($orderId);
        $engine=app(PaymentAllocationService::class);
        $sourceRows=$this->sourceRows($source,[$orderId]);
        $vouchers=$sourceRows->pluck('voucher')->unique('id')->sortBy('id');
        $capacity=[];$available=[];
        foreach ($vouchers as $voucher) {
            $voucher=PaymentVoucher::lockForUpdate()->findOrFail($voucher->id);
            $entries=array_values(array_filter($engine->availableRows($voucher),fn($entry)=>$sourceRows->contains('id',$entry['allocation']->id)));
            if($entries===[])continue;
            $this->assertCostsCovered($voucher,$orderId,$document);
            $position=$engine->position($voucher)['orders'][(string)$orderId];
            $otherReserved=(int)RefundAllocation::where('status','reserved')->whereHas('paymentAllocation', fn($q)=>$q->where('payment_voucher_id',$voucher->id)->where('order_id',$orderId))->sum('amount_vnd');
            $capacity[$voucher->id]=max(0,$position['excess_vnd']-$otherReserved);
            foreach($entries as $entry) $available[]=$entry;
        }
        $prior=RefundAllocation::whereIn('financial_adjustment_item_id',$document->items->modelKeys())
            ->whereIn('status',['reserved','executed','reconciled'])->get()->groupBy('financial_adjustment_item_id');
        $itemCapacity=[];
        foreach($document->items as $item) $itemCapacity[$item->id]=max(0,$item->amount_vnd-(int)($prior[$item->id] ?? collect())->sum('amount_vnd'));
        abort_if($refund->amount_vnd > array_sum($capacity) || $refund->amount_vnd > array_sum($itemCapacity), 422, 'Chỉ hoàn tiền thừa thực tế sau giảm công nợ, trong hạn mức chứng từ còn lại.');
        $left=$refund->amount_vnd;
        foreach($available as $entry) {
            $row=$entry['allocation'];$room=min($entry['available_vnd'],$capacity[$row->payment_voucher_id],$left);
            foreach($itemCapacity as $itemId=>&$itemRoom) {
                $take=min($room,$itemRoom);if($take<=0)continue;
                RefundAllocation::create(['refund_request_id'=>$refund->id,'financial_adjustment_item_id'=>$itemId,'payment_allocation_id'=>$row->id,
                    'amount_vnd'=>$take,'settlement_method'=>$refund->settlement_method,'status'=>'reserved',
                    'idempotency_key'=>'refund:'.$refund->id.':item:'.$itemId.':source:'.$row->id,'reservation_at'=>now(),
                    'settlement_snapshot'=>['customer_id'=>$case->customer_id,'order_id'=>$orderId,'adjustment_id'=>$document->id,'source_amount_vnd'=>$row->amount_vnd]]);
                $itemRoom-=$take;$room-=$take;$left-=$take;$capacity[$row->payment_voucher_id]-=$take;
            }
            unset($itemRoom);
        }
        abort_unless($left===0,422,'Nguồn thu thực tế còn khả dụng không đủ; không hoàn từ khoản đã chuyển hoặc hoàn trước.');
    }

    public function transition(RefundRequest $refund, string $action): void
    {
        if(!$refund->financial_adjustment_id)return;
        abort_unless(DB::transactionLevel(),409,'Hoàn tài chính cần transaction.');
        if ($action === 'reverse') app(\App\Services\Support\ConsignmentAdvanceRevision::class)->assertRefundNotUsedForRevision($refund);
        $rows=RefundAllocation::where('refund_request_id',$refund->id)->orderBy('id')->lockForUpdate()->get();
        abort_unless($rows->isNotEmpty() && (int)$rows->sum('amount_vnd')===$refund->amount_vnd,409,'Thiếu phân bổ hoàn tiền đầy đủ.');
        if($action==='reject') {
            foreach($rows as $row){abort_unless($row->status==='reserved',409);$row->update(['status'=>'released']);}
            return;
        }
        $engine=app(PaymentAllocationService::class);$vouchers=PaymentVoucher::whereIn('id',PaymentAllocation::whereIn('id',$rows->pluck('payment_allocation_id'))->select('payment_voucher_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $sources=PaymentAllocation::whereIn('id',$rows->pluck('payment_allocation_id'))->get()->keyBy('id');
        if($action==='execute') {
            $document=FinancialAdjustment::findOrFail($refund->financial_adjustment_id);
            foreach($rows->groupBy(fn($r)=>$sources[$r->payment_allocation_id]->payment_voucher_id) as $vid=>$part) {
                $voucher=$vouchers[$vid];$position=$engine->position($voucher);
                foreach($part->groupBy(fn($r)=>$r->settlement_snapshot['order_id']) as $oid=>$orderRows){
                    $this->assertCostsCovered($voucher,(int)$oid,$document);
                    $allReserved=(int)RefundAllocation::where('status','reserved')->whereHas('paymentAllocation',fn($q)=>$q->where('payment_voucher_id',$vid)->where('order_id',$oid))->sum('amount_vnd');
                    abort_if($allReserved > $position['orders'][(string)$oid]['excess_vnd'],409,'Nghĩa vụ/nguồn hoàn đã thay đổi; không thực hiện khoản hoàn cũ.');
                }
            }
        }
        foreach($rows as $row) {
            $source=$sources[$row->payment_allocation_id];$voucher=$vouchers[$source->payment_voucher_id];
            if($action==='execute') {
                abort_unless($row->status==='reserved',409,'Khoản hoàn không còn được giữ hợp lệ.');
                $engine->append($voucher,$engine->components($voucher)[$source->component_key],-$row->amount_vnd,$source->payment_transaction_id,$source->source_ledger_id,
                    $source->allocation_snapshot['source_role'],'refund_release','refund-execute:'.$row->id,$source->id,
                    ['refund_allocation_id'=>$row->id,'settlement_ledger_id'=>$refund->credited_ledger_id,'payment_reference'=>$refund->payment_reference]);
                $row->update(['status'=>'executed','executed_at'=>now(),'settlement_ledger_id'=>$refund->credited_ledger_id,
                    'settlement_snapshot'=>[...$row->settlement_snapshot,'payment_reference'=>$refund->payment_reference,'settlement_ledger_id'=>$refund->credited_ledger_id]]);
            }elseif($action==='reconcile') {
                abort_unless($row->status==='executed',409);$row->update(['status'=>'reconciled','reconciled_at'=>now()]);
            }elseif($action==='reverse') {
                abort_unless($row->status==='reconciled' && $refund->reversal_ledger_id,409,'Cần chứng từ thu hồi số dư đã duyệt.');
                $engine->append($voucher,$engine->components($voucher)[$source->component_key],$row->amount_vnd,$source->payment_transaction_id,$source->source_ledger_id,
                    $source->allocation_snapshot['source_role'],'refund_reversal','refund-reverse:'.$row->id,null,
                    ['parent_allocation_id'=>$source->id,'refund_allocation_id'=>$row->id,'reversal_ledger_id'=>$refund->reversal_ledger_id]);
                $row->update(['status'=>'reversed','settlement_snapshot'=>[...$row->settlement_snapshot,'reversal_ledger_id'=>$refund->reversal_ledger_id]]);
            }
        }
        foreach($vouchers as $voucher){
            if(in_array($action,['execute','reverse'],true))$engine->rebalance($voucher,'refund-'.$refund->id.'-'.$action);
            $engine->refresh($voucher);
        }
    }

    private function sourceRows(PaymentTransaction|CustomerBalanceLedger $source, array $orders)
    {
        return PaymentAllocation::with('voucher')->whereIn('order_id',$orders)->where('amount_vnd','>',0)
            ->where($source instanceof PaymentTransaction ? 'payment_transaction_id':'source_ledger_id',$source->id)
            ->whereHas('voucher',fn($q)=>$q->whereNull('cancelled_at')->whereNotNull('financial_version'))->orderBy('id')->get();
    }

    private function assertCostsCovered(PaymentVoucher $voucher, int $orderId, FinancialAdjustment $document): void
    {
        if(! $voucher->isDeposit())return;
        if ($voucher->voucher_type === 'shipping_deposit') {
            app(\App\Services\Support\ConsignmentAdvanceRevision::class)->assertRefundable($voucher, $document, $orderId);
            return;
        }
        // Once goods enter logistics, a deposit alone cannot prove all incurred
        // shipping/warehouse costs. Require the real settlement voucher first.
        $order=Order::findOrFail($orderId);
        abort_if($order->cnPackages()->exists() || $order->orderTrackings()->exists(),409,'Đơn đã có logistics; cần phiếu quyết toán đầy đủ chi phí trước khi hoàn cọc.');
        abort_if(PaymentVoucher::where('voucher_type','!=','deposit')->whereNull('cancelled_at')
            ->where(fn($q)=>$q->where('order_id',$orderId)->orWhereHas('packages',fn($p)=>$p->where('order_id',$orderId)))->exists(),409,'Cọc đã chuyển sang phiếu cuối; xét hoàn trên nguồn phân bổ của phiếu đó.');
    }
}
