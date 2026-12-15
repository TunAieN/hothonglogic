<?php

namespace Tests\Feature;

use App\Models\{Customer, FeeRateCard, Order, OrderServiceCharge, PaymentAllocation, PaymentTransaction, PaymentVoucher};
use App\Services\Fees\PurchaseFeeService;
use App\Services\Finance\PaymentAllocationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentAllocationFoundationTest extends TestCase
{
    use DatabaseTransactions;
    private Customer $customer;
    private Order $order;
    private OrderServiceCharge $charge;

    protected function setUp(): void
    {
        parent::setUp();$this->assertApprovedMysqlTestConnection();
        config(['financial_adjustments.enabled'=>true,'purchase_fees.enabled'=>true]);
        $this->customer=Customer::create(['code'=>'QAAF-'.Str::random(12),'name'=>'QA allocation foundation','phone'=>'0900000090','status'=>'active']);
        FeeRateCard::where('status','published')->update(['status'=>'retired']);
        $card=FeeRateCard::firstOrFail()->replicate();$card->version=FeeRateCard::max('version')+1;$card->status='published';$card->effective_from=now()->subDay();$card->save();
        $card->details()->create(['amount_from_vnd'=>0,'amount_to_vnd'=>null,'percentage'=>'3.0000','sort_order'=>0]);
        $this->order=Order::create(['order_code'=>'QAAF-'.Str::random(12),'customer_id'=>$this->customer->id,'status'=>'pending','product_total_vnd'=>1800000,'product_total_cny'=>500,'exchange_rate'=>3600,'exchange_rate_locked_at'=>now()]);
        $this->order->items()->create(['product_name'=>'QA goods','price_cny'=>500,'quantity'=>1,'subtotal_vnd'=>1800000]);
        app(PurchaseFeeService::class)->enrollPurchase($this->order);$this->charge=app(PurchaseFeeService::class)->confirm($this->order);
    }

    private function receipt(PaymentVoucher $voucher, int $amount, string $method='cash'): PaymentTransaction
    {
        $tx=PaymentTransaction::create(['transaction_code'=>'QAAF-'.Str::random(12),'payment_voucher_id'=>$voucher->id,'amount'=>$amount,'payment_method'=>$method,'status'=>'confirmed','received_at'=>now()]);
        $this->assertSame(0,app(PaymentAllocationService::class)->receipt($voucher,$tx));
        return $tx;
    }

    private function deposit(): PaymentVoucher
    {
        $deposit=PaymentVoucher::create(['voucher_code'=>'QAAF-'.Str::random(12),'order_id'=>$this->order->id,'customer_id'=>$this->customer->id,'voucher_type'=>'deposit','status'=>'paid','total_amount'=>1260000,'paid_amount'=>1260000]);
        $deposit->items()->create(['item_type'=>'deposit','description'=>'QA deposit','quantity'=>1,'amount'=>1260000,'unit_price'=>1260000]);
        $this->assertTrue(app(PaymentAllocationService::class)->initialize($deposit));
        $this->receipt($deposit,1260000);
        return $deposit;
    }

    private function finalVoucher(): PaymentVoucher
    {
        $v=PaymentVoucher::create(['voucher_code'=>'QAAF-'.Str::random(12),'order_id'=>$this->order->id,'customer_id'=>$this->customer->id,'voucher_type'=>'shipping','status'=>'waiting_payment',
            'subtotal'=>2004000,'discount_amount'=>1260000,'total_amount'=>744000,'paid_amount'=>0]);
        foreach(['order_amount'=>1800000,'weight_fee'=>150000,'deposit_applied'=>-1260000] as $type=>$amount){
            $v->items()->create(['item_type'=>$type,'description'=>'QA '.$type,'quantity'=>1,'amount'=>$amount,'unit_price'=>$amount]);
        }
        app(PurchaseFeeService::class)->bill($v,[$this->charge->toArray()]);
        $this->assertTrue(app(PaymentAllocationService::class)->initialize($v));
        return $v;
    }

    public function test_deposit_transfer_partial_receipt_and_final_receipt_have_exact_provenance(): void
    {
        $engine=app(PaymentAllocationService::class);$deposit=$this->deposit();$v=$this->finalVoucher();
        $this->assertSame([], $engine->availableRows($deposit));
        $advance=$engine->position($deposit);
        $this->assertSame(1260000,$advance['transferred_vnd']);
        $this->assertSame(0,$advance['settled_vnd']);
        $this->assertSame(0,$advance['remaining_vnd']);
        $this->assertSame(0,$advance['excess_vnd']);
        $this->assertSame(1260000,$deposit->fresh()->financial_position['transferred_vnd']);
        $this->assertSame(1260000,(int)PaymentAllocation::where('payment_voucher_id',$v->id)->where('allocation_type','deposit_applied')->sum('amount_vnd'));
        $first=$this->receipt($v,200000);
        $byType=PaymentAllocation::where('payment_transaction_id',$first->id)->get()->groupBy('component_type')->map(fn($rows)=>(int)$rows->sum('amount_vnd'))->all();
        $this->assertSame(145161,$byType['order_amount']);$this->assertSame(14516,$byType['purchase_fee']);$this->assertSame(40323,$byType['weight_fee']);
        $this->assertSame(544000,$engine->position($v)['remaining_vnd']);
        $this->assertSame(0,$engine->receipt($v,$first));
        $this->assertSame(3,PaymentAllocation::where('payment_transaction_id',$first->id)->count());
        $this->receipt($v,544000);
        $position=$engine->position($v);$this->assertSame(0,$position['remaining_vnd']);$this->assertSame(0,$position['excess_vnd']);
        $this->assertSame(2004000,$position['settled_vnd']);
        $this->assertSame(1260000,(int)$deposit->getRawOriginal('paid_amount'));
        $this->assertSame(744000,(int)$v->getRawOriginal('total_amount'));
    }

    public function test_wallet_transaction_is_one_source_even_when_a_ledger_link_is_added_afterward(): void
    {
        $this->deposit();$v=$this->finalVoucher();$tx=$this->receipt($v,744000,'customer_balance');
        $this->assertSame(744000,(int)PaymentAllocation::where('payment_transaction_id',$tx->id)->sum('amount_vnd'));
        $this->assertSame(0,app(PaymentAllocationService::class)->receipt($v,$tx));
        $this->assertSame(3,PaymentAllocation::where('payment_transaction_id',$tx->id)->count());
    }

    private function adjustment(int $goods = 300000, string $reason = 'shop_missing', int $specialFee = 0): array
    {
        $role=\App\Models\Role::create(['name'=>'QA finance '.Str::uuid(),'permissions'=>['all']]);
        $actor=\App\Models\User::factory()->create(['role_id'=>$role->id,'status'=>'active']);
        \Illuminate\Support\Facades\Auth::login($actor);
        $case=\App\Models\SupportCase::create(['code'=>'QAAF-'.Str::random(12),'type'=>'refund','category'=>'payment','title'=>'QA finance refund','description'=>'QA approved fixture',
            'customer_id'=>$this->customer->id,'order_id'=>$this->order->id,'status'=>'verifying','idempotency_key'=>(string)Str::uuid(),'request_hash'=>str_repeat('a',64)]);
        $evidence=$case->attachments()->create(['path'=>'qa/fixture.pdf','name'=>'QA TEST fixture.pdf','mime'=>'application/pdf','size'=>100,'internal'=>true]);
        $policy=app(\App\Services\Finance\PurchaseAdjustmentPolicy::class)->preview($this->order,$reason,$goods ? [
            ['order_item_id'=>$this->order->items()->value('id'),'amount_vnd'=>$goods,'affected_quantity'=>0]] : [],$specialFee);
        $doc=\App\Models\FinancialAdjustment::create(['adjustment_code'=>'QA-'.Str::uuid(),'customer_id'=>$this->customer->id,'support_case_id'=>$case->id,
            'evidence_attachment_id'=>$evidence->id,'adjustment_type'=>'credit','policy_reason'=>$reason,'total_amount_vnd'=>$policy['total_amount_vnd'],'reason'=>'QA lower-level approved fixture',
            'status'=>'draft','created_by'=>$actor->id,'idempotency_key'=>(string)Str::uuid(),'request_hash'=>str_repeat('b',64),'metadata'=>[]]);
        foreach($policy['items'] as $line)$doc->items()->create($line+['reason'=>'QA lower-level approved fixture']);
        $doc->update(['status'=>'approved','approved_by'=>$actor->id,'approved_at'=>now()]);
        return [$doc,$case,$actor,$evidence];
    }

    public static function debtExamples(): array
    {
        return ['deposit_only'=>[0,435000,0], 'part_paid'=>[200000,235000,0], 'fully_paid'=>[744000,0,309000]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('debtExamples')]
    public function test_approved_credit_reduces_debt_before_refund_and_preserves_originals(int $paid,int $debt,int $excess): void
    {
        $this->deposit();$v=$this->finalVoucher();if($paid)$this->receipt($v,$paid);
        [$doc,$case,$actor]=$this->adjustment();
        app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $position=app(PaymentAllocationService::class)->position($v->fresh());
        $this->assertSame(1695000,$position['net_obligation_vnd']);$this->assertSame($debt,$position['remaining_vnd']);$this->assertSame($excess,$position['excess_vnd']);
        $this->assertSame(744000,(int)$v->fresh()->getRawOriginal('total_amount'));$this->assertSame(1800000,$this->order->fresh()->product_total_vnd);
        $this->assertSame(54000,$this->charge->fresh()->final_amount_vnd);
        $this->assertSame(2,\App\Models\FinancialAdjustmentApplication::where('payment_voucher_id',$v->id)->count());
    }

    public function test_refund_reservation_execution_and_reversal_keep_debt_zero_without_double_entitlement(): void
    {
        $this->deposit();$v=$this->finalVoucher();$tx=$this->receipt($v,744000);
        [$doc,$case,$actor]=$this->adjustment();app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $this->assertSame(309000,app(\App\Services\Support\CaseRefundService::class)->budget($tx)['available_vnd']);
        $finance=app(\App\Services\Support\CaseInvestigationService::class)->inspect($case,$actor)['finance'];
        $this->assertSame(309000,$finance['available_vnd']);
        $refund=app(\App\Services\Support\CaseRefundService::class)->propose($case,[
            'financial_adjustment_id'=>$doc->id,'amount_vnd'=>309000,'reason'=>'QA full actual surplus','payment_transaction_id'=>$tx->id,
            'source_type'=>'receipt','settlement_method'=>'wallet','idempotency_key'=>(string)Str::uuid()],$actor);
        $this->assertSame(309000,(int)\App\Models\RefundAllocation::where('refund_request_id',$refund->id)->sum('amount_vnd'));
        $this->assertSame(0,app(\App\Services\Support\CaseRefundService::class)->budget($tx)['available_vnd']);
        $this->assertSame(0,app(\App\Services\Support\CaseInvestigationService::class)->inspect($case,$actor)['finance']['available_vnd']);
        try{
            app(\App\Services\Support\CaseRefundService::class)->propose($case,['financial_adjustment_id'=>$doc->id,'amount_vnd'=>1,'reason'=>'QA duplicate entitlement blocked',
                'payment_transaction_id'=>$tx->id,'idempotency_key'=>(string)Str::uuid()],$actor);$this->fail('Must block duplicate reserve');
        }catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(422,$e->getStatusCode());}
        // Exercise allocation transitions with an actual ledger entry; the full
        // Support Center approval workflow is tested separately.
        $ledger=app(\App\Services\Payments\CustomerLedgerService::class)->credit($this->customer->id,309000,'refund','QA TEST source refund',$v->id,null,$actor->id);
        $refund->update(['status'=>'executed','credited_ledger_id'=>$ledger->id,'payment_reference'=>'QA-REF-'.$refund->id]);
        $service=app(\App\Services\Finance\FinancialRefundService::class);$service->transition($refund,'execute');
        $position=app(PaymentAllocationService::class)->position($v->fresh());
        $this->assertSame(0,$position['remaining_vnd']);$this->assertSame(0,$position['excess_vnd']);$this->assertSame(309000,$position['refunded_vnd']);
        $this->assertSame(1695000,$position['settled_vnd']);
        $feeKey=\App\Services\Finance\FinancialSnapshotFactory::feeKey($this->order->id,$this->charge->id);
        $this->assertSame(45000,$position['component_settled_vnd'][$feeKey]);
        foreach(app(PaymentAllocationService::class)->components($v) as $key=>$component){
            $this->assertSame($component['amount_vnd'],$position['component_settled_vnd'][$key]);
        }
        $this->assertSame(0,app(\App\Services\Support\CaseRefundService::class)->budget($tx)['available_vnd']);
        $service->transition($refund,'reconcile');
        $debit=app(\App\Services\Payments\CustomerLedgerService::class)->debit($this->customer->id,309000,'debit','QA TEST approved refund reversal',null,null,$actor->id);
        $refund->update(['status'=>'reconciled','reversal_ledger_id'=>$debit->id]);$service->transition($refund,'reverse');
        $position=app(PaymentAllocationService::class)->position($v->fresh());
        $this->assertSame(0,$position['remaining_vnd']);$this->assertSame(309000,$position['excess_vnd']);$this->assertSame(0,$position['refunded_vnd']);
        $this->assertSame(309000,app(\App\Services\Support\CaseRefundService::class)->budget($tx)['available_vnd']);
        $this->assertSame(0,app(\App\Services\Payments\CustomerLedgerService::class)->balance($this->customer->id,true));
    }

    public function test_real_manual_writer_uses_net_remaining_and_replays_durable_receipts(): void
    {
        $this->deposit();$v=$this->finalVoucher();[$doc,$case,$actor]=$this->adjustment();
        $service=app(\App\Services\Payments\PaymentVoucherService::class);
        $first=['amount'=>200000,'payment_method'=>'cash','note'=>'QA real manual writer partial','idempotency_key'=>(string)Str::uuid()];
        $service->confirmTransaction($v->id,$first);$service->confirmTransaction($v->id,$first);
        app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $this->assertSame(235000,(int)$v->fresh()->remaining_amount);
        $last=['amount'=>235000,'payment_method'=>'cash','note'=>'QA real manual writer net remaining','idempotency_key'=>(string)Str::uuid()];
        $service->confirmTransaction($v->id,$last);$service->confirmTransaction($v->id,$last);
        $this->assertSame(0,(int)$v->fresh()->remaining_amount);$this->assertSame(435000,(int)$v->fresh()->paid_amount);
        $this->assertSame(2,$v->transactions()->count());$this->assertSame(435000,(int)$v->transactions()->sum('amount'));
        $this->assertSame(1,$v->invoice()->count());
        $this->assertSame(744000,(int)$v->fresh()->total_amount);
        $service->recalculateVoucherStatus($v);$this->assertSame('paid',$v->fresh()->status);
    }

    public function test_support_refund_full_workflow_and_approved_wallet_reversal_use_original_allocations(): void
    {
        $this->deposit();$v=$this->finalVoucher();$tx=$this->receipt($v,744000);
        [$doc,$case,$actor,$evidence]=$this->adjustment();app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $other=$actor->replicate();$other->email=Str::uuid().'@example.test';$other->save();
        $service=app(\App\Services\Support\CaseRefundService::class);
        $refund=$service->propose($case,['financial_adjustment_id'=>$doc->id,'amount_vnd'=>309000,'reason'=>'QA actual surplus approved','payment_transaction_id'=>$tx->id,
            'settlement_method'=>'wallet','idempotency_key'=>(string)Str::uuid()],$actor);
        $base=['note'=>'QA independently verified source','basis_attachment_id'=>$evidence->id];
        $keys=[];$advance=function($action,$who,$extra=[])use(&$keys,$base,$service,$case,$refund){
            $keys[$action]??=(string)Str::uuid();return $service->advance($case,$refund->id,$base+['action'=>$action,'idempotency_key'=>$keys[$action]]+$extra,$who);
        };
        $advance('review',$actor,['reviewed_eligible_vnd'=>744000]);$advance('approve',$other);$advance('execute',$actor);$advance('execute',$actor);
        try{$service->advance($case,$refund->id,['action'=>'execute','idempotency_key'=>$keys['execute'],'note'=>'QA changed intention must conflict','basis_attachment_id'=>$evidence->id],$actor);$this->fail('Same key with changed payload');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(409,$e->getStatusCode());}
        $advance('reconcile',$other);
        $position=app(PaymentAllocationService::class)->position($v->fresh());
        $this->assertSame(0,$position['remaining_vnd']);$this->assertSame(0,$position['excess_vnd']);
        $this->assertSame(309000,app(\App\Services\Payments\CustomerLedgerService::class)->balance($this->customer->id,true));
        $advance('request_reversal',$actor);$advance('approve_reversal',$other);$advance('reverse',$actor);$advance('reverse',$actor);
        $this->assertSame(0,app(\App\Services\Payments\CustomerLedgerService::class)->balance($this->customer->id,true));
        $position=app(PaymentAllocationService::class)->position($v->fresh());$this->assertSame(309000,$position['excess_vnd']);
        $this->assertSame(0,$position['remaining_vnd']);$this->assertSame(0,$position['refunded_vnd']);
        $this->assertSame(2,\App\Models\CustomerBalanceLedger::where('customer_id',$this->customer->id)->count());
    }

    public function test_reports_use_net_obligation_and_service_fee_without_counting_transferred_deposit_twice(): void
    {
        $this->deposit();$v=$this->finalVoucher();$this->receipt($v,200000);
        [$doc,$case,$actor]=$this->adjustment();app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $date=now('Asia/Bangkok')->toDateString();
        $scope=new \App\Services\Reports\FinancialReportScope(['dateFrom'=>$date,'dateTo'=>$date,'customerId'=>$this->customer->id,'includeDemo'=>true]);
        $totals=app(\App\Services\Reports\SalesReporting::class)->totals($scope);
        $this->assertSame(1695000,$totals['payable']);$this->assertSame(195000,$totals['services']);
        $this->assertSame(235000,app(\App\Services\Reports\ReceivablesReporting::class)->totals($scope)['remaining']);
        $posted=app(\App\Services\Reports\FinancialAdjustmentReporting::class)->totals($scope);
        $this->assertSame(300000,$posted['goods_reductions']);$this->assertSame(9000,$posted['purchase_fee_reductions']);
        $cash=app(\App\Services\Reports\CashCollectionReporting::class)->totals($scope);
        $this->assertSame(1460000,$cash['cash']);
        $trace=app(\App\Services\Reports\FinancialReconciliationReporting::class)->trace($scope,$v->id);
        $this->assertSame(235000,(int)$trace['voucher']['remaining']);$this->assertSame(1695000,(int)$trace['voucher']['amount']);
        $this->assertContains('financial_adjustment',array_column($trace['documents']['rows'],'category'));
    }

    public function test_cancel_and_reissue_transfers_deposit_once_and_keeps_original_receipt(): void
    {
        $deposit=$this->deposit();$v=$this->finalVoucher();
        $role=\App\Models\Role::create(['name'=>'QA cancel '.Str::uuid(),'permissions'=>['all']]);
        \Illuminate\Support\Facades\Auth::login(\App\Models\User::factory()->create(['role_id'=>$role->id,'status'=>'active']));
        app(\App\Services\Payments\PaymentVoucherService::class)->cancel($v->id,'QA unpaid final voucher reissue');
        $engine=app(PaymentAllocationService::class);
        $this->assertSame(1260000,$engine->position($deposit->fresh())['settled_vnd']);
        $this->assertSame(0,$engine->position($deposit->fresh())['transferred_vnd']);
        $this->assertSame('cancelled',$v->fresh()->status);
        $new=$this->finalVoucher();
        $this->assertSame(1260000,$engine->position($new)['prepaid_vnd']);
        $this->assertSame(744000,$engine->position($new)['remaining_vnd']);
        $this->assertSame(0,$engine->position($deposit->fresh())['settled_vnd']);
        $this->assertSame(1,$deposit->transactions()->count());
        $this->assertSame(0,$new->transactions()->count());
    }

    public function test_multiorder_surplus_cannot_offset_another_order_debt_or_refund_source(): void
    {
        $second=$this->order->replicate();$second->order_code='QAAF-'.Str::random(12);$second->save();
        $second->items()->create(['product_name'=>'QA second order goods','price_cny'=>500,'quantity'=>1,'subtotal_vnd'=>1800000]);
        $charge=app(PurchaseFeeService::class)->confirm($second);
        $v=PaymentVoucher::create(['voucher_code'=>'QAAF-'.Str::random(12),'customer_id'=>$this->customer->id,'voucher_type'=>'shipping','status'=>'waiting_payment',
            'subtotal'=>3708000,'total_amount'=>3708000,'paid_amount'=>0]);
        foreach([$this->order,$second] as $order){
            $pid=\Illuminate\Support\Facades\DB::table('vn_packages')->insertGetId(['inspection_status'=>'inspected','delivery_status'=>'inspected','payment_status'=>'unpaid','received_at'=>now()]);
            $v->packages()->create(['vn_package_id'=>$pid,'order_id'=>$order->id,'chargeable_weight'=>1,'unit_price'=>0]);
        }
        $v->items()->create(['item_type'=>'order_amount','description'=>'QA two orders','quantity'=>1,'amount'=>3600000,'unit_price'=>3600000]);
        app(PurchaseFeeService::class)->bill($v,[$this->charge->toArray(),$charge->toArray()]);
        $engine=app(PaymentAllocationService::class);$this->assertTrue($engine->initialize($v));
        $tx=$this->receipt($v,3600000);
        [$doc,$case,$actor]=$this->adjustment();app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $p=$engine->position($v->fresh());
        $this->assertSame(255000,$p['orders'][(string)$this->order->id]['excess_vnd']);
        $this->assertSame(54000,$p['orders'][(string)$second->id]['remaining_vnd']);
        $this->assertSame(54000,$p['remaining_vnd']);$this->assertSame(255000,$p['excess_vnd']);
        $refunds=app(\App\Services\Finance\FinancialRefundService::class);
        $this->assertSame(255000,$refunds->sourceCapacity($tx,$this->order->id));
        $this->assertSame(0,$refunds->sourceCapacity($tx,$second->id));
        $this->assertSame(0,app(\App\Services\Support\CaseRefundService::class)->budget($tx,$second->id)['available_vnd']);
        $header=app(\App\Services\Support\CaseInvestigationService::class)->inspect($case,$actor)['finance'];
        $this->assertSame(0,$header['outstanding_vnd']);$this->assertSame(255000,$header['available_vnd']);
    }

    public static function refundKinds(): array
    {
        return ['goods only'=>[300000,'customer_exchange',0,300000,'wallet'],
            'partial approved fee waiver'=>[0,'special_fee_waiver',27000,27000,'wallet'],
            'full approved fee waiver and external QA proof'=>[0,'special_fee_waiver',54000,54000,'manual']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refundKinds')]
    public function test_separate_goods_or_fee_refunds_and_external_qa_proof_are_reconciled_once(int $goods,string $reason,int $fee,int $amount,string $method): void
    {
        $this->deposit();$v=$this->finalVoucher();$tx=$this->receipt($v,744000);
        [$doc,$case,$actor,$evidence]=$this->adjustment($goods,$reason,$fee);
        app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        $this->assertSame($amount,app(PaymentAllocationService::class)->position($v->fresh())['excess_vnd']);
        $other=$actor->replicate();$other->email=Str::uuid().'@example.test';$other->save();
        $refunds=app(\App\Services\Support\CaseRefundService::class);
        $refund=$refunds->propose($case,['financial_adjustment_id'=>$doc->id,'amount_vnd'=>$amount,'reason'=>'QA TEST separate financial component refund',
            'payment_transaction_id'=>$tx->id,'settlement_method'=>$method,'idempotency_key'=>(string)Str::uuid()],$actor);
        $base=['note'=>'QA TEST approved internal fixture; no bank transaction','basis_attachment_id'=>$evidence->id];
        $refunds->advance($case,$refund->id,$base+['action'=>'review','reviewed_eligible_vnd'=>744000,'idempotency_key'=>(string)Str::uuid()],$actor);
        $refunds->advance($case,$refund->id,$base+['action'=>'approve','idempotency_key'=>(string)Str::uuid()],$other);
        $execute=$base+['action'=>'execute','idempotency_key'=>(string)Str::uuid()];
        if($method==='manual')$execute+=['payment_reference'=>'QA-TEST-NO-BANK-'.Str::uuid(),'receipt_attachment_id'=>$evidence->id];
        $refunds->advance($case,$refund->id,$execute,$actor);$refunds->advance($case,$refund->id,$execute,$actor);
        $refunds->advance($case,$refund->id,$base+['action'=>'reconcile','idempotency_key'=>(string)Str::uuid()],$other);
        $p=app(PaymentAllocationService::class)->position($v->fresh());
        $this->assertSame(0,$p['remaining_vnd']);$this->assertSame(0,$p['excess_vnd']);$this->assertSame($amount,$p['refunded_vnd']);
        $this->assertSame(2004000-$amount,$p['net_obligation_vnd']);
        $this->assertSame($method==='wallet'?$amount:0,app(\App\Services\Payments\CustomerLedgerService::class)->balance($this->customer->id,true));
        $this->assertSame($method==='wallet'?1:0,\App\Models\CustomerBalanceLedger::where('customer_id',$this->customer->id)->count());
        $this->assertSame(54000,$this->charge->fresh()->final_amount_vnd);$this->assertSame(744000,(int)$v->fresh()->total_amount);
        $this->assertSame(0,app(\App\Services\Support\CaseRefundService::class)->budget($tx,$this->order->id)['available_vnd']);
    }

    public function test_cancel_after_deposit_refunds_only_actual_collected_money_and_no_unearned_fee(): void
    {
        $deposit=$this->deposit();[$doc,$case,$actor,$evidence]=$this->adjustment(1800000,'before_purchase_cancel');
        $case->update(['type'=>'cancel','category'=>'cancel']);
        \App\Models\CaseResolution::create(['support_case_id'=>$case->id,'plan'=>'cancel','root_cause'=>'customer_request','responsible_party'=>'customer',
            'findings'=>'QA customer cancels before any purchase after deposit','proposed_by'=>$actor->id,'approved_by'=>$actor->id,'approved_at'=>now(),'version'=>2,'evidence_attachment_id'=>$evidence->id]);
        app(\App\Services\Finance\FinancialPostingService::class)->post($doc->load('supportCase'),$actor);
        $settlement=$this->order->paymentVouchers()->where('voucher_type','financial_settlement')->firstOrFail();
        $position=app(PaymentAllocationService::class)->position($settlement);
        $this->assertSame(0,$position['net_obligation_vnd']);$this->assertSame(1260000,$position['excess_vnd']);
        $this->assertSame(0,$position['remaining_vnd']);$this->assertSame(0,$settlement->transactions()->count());
        $tx=$deposit->transactions()->firstOrFail();
        $this->assertSame(1260000,app(\App\Services\Finance\FinancialRefundService::class)->sourceCapacity($tx,$this->order->id));
        $this->assertSame(54000,$this->charge->fresh()->final_amount_vnd);
    }

    public function test_financial_enrollment_off_stops_new_agreements_but_keeps_locked_settlement(): void
    {
        $this->deposit();$v=$this->finalVoucher();
        config(['financial_adjustments.enabled'=>false,'purchase_fees.enabled'=>false]);
        $this->receipt($v,744000);
        $this->assertSame(0,(int)$v->fresh()->remaining_amount);
        $new=Order::create(['order_code'=>'QAAF-OFF-'.Str::random(12),'customer_id'=>$this->customer->id,'status'=>'pending','product_total_vnd'=>1800000]);
        app(PurchaseFeeService::class)->enrollPurchase($new);
        $this->assertFalse((bool)$new->fresh()->purchase_fee_eligible);$this->assertNull($new->fresh()->financial_policy_version);
        $this->assertSame(0,OrderServiceCharge::where('order_id',$new->id)->count());
        $this->assertSame(1,$this->order->fresh()->financial_policy_version);
    }

    public function test_public_voucher_documents_are_sanitized_and_loaded_in_a_constant_query_budget(): void
    {
        $deposit=$this->deposit();$v=$this->finalVoucher();[$doc,$case,$actor]=$this->adjustment();
        app(\App\Services\Finance\FinancialPostingService::class)->post($doc,$actor);
        \Illuminate\Support\Facades\DB::enableQueryLog();\Illuminate\Support\Facades\DB::flushQueryLog();
        $reader=app(\App\Services\Finance\FinancialReadService::class);$reader->preloadVoucherDocuments([$deposit,$v]);
        $documents=$reader->voucherDocuments($v);$reader->voucherDocuments($deposit);
        $this->assertLessThanOrEqual(3,count(\Illuminate\Support\Facades\DB::getQueryLog()));
        \Illuminate\Support\Facades\DB::disableQueryLog();
        $this->assertSame($doc->id,$documents[0]['id']);
        foreach(['reason','metadata','evidence_attachment_id','request_hash','idempotency_key','approved_by'] as $private)$this->assertArrayNotHasKey($private,$documents[0]);
        $summary=$reader->positionSummary($v->fresh());$this->assertArrayNotHasKey('component_settled_vnd',$summary);$this->assertArrayNotHasKey('orders',$summary);
        $this->assertSame(1695000,$summary['net_obligation_vnd']);
    }
}
