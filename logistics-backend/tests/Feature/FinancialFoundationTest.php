<?php

namespace Tests\Feature;

use App\Models\{CaseAttachment, Customer, FeeRateCard, FinancialActionReceipt, FinancialAdjustment, FinancialAdjustmentItem, Order, PurchaseExecutionItem, Role, SupportCase, TaobaoPurchaseOrder, User};
use App\Services\Fees\PurchaseFeeService;
use App\Services\Finance\{FinancialCommandService, FinancialSchema, PurchaseAdjustmentPolicy, PurchaseExecutionService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FinancialFoundationTest extends TestCase
{
    use DatabaseTransactions;
    private User $actor;
    private Customer $customer;
    private Order $order;
    private SupportCase $case;
    private CaseAttachment $evidence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $this->assertTrue(FinancialSchema::installed());
        config(['financial_adjustments.enabled' => true, 'purchase_fees.enabled' => true]);
        $role=Role::create(['name' => 'QA financial '.Str::uuid(), 'permissions' => ['all']]);
        $this->actor=User::factory()->create(['role_id' => $role->id, 'status' => 'active']);Auth::login($this->actor);
        $this->customer=Customer::create(['code' => 'QAF-'.Str::random(12), 'name' => 'QA financial foundation', 'phone' => '0900000090', 'status' => 'active']);
        FeeRateCard::where('status', 'published')->update(['status' => 'retired']);
        $card=FeeRateCard::firstOrFail()->replicate();$card->version=FeeRateCard::max('version')+1;$card->status='published';$card->effective_from=now()->subDay();$card->save();
        $card->details()->create(['amount_from_vnd' => 0, 'amount_to_vnd' => null, 'percentage' => '2.5000', 'sort_order' => 0]);
        $this->order=Order::create(['order_code' => 'QAF-'.Str::random(12), 'customer_id' => $this->customer->id, 'status' => 'pending', 'product_total_vnd' => 5000000,
            'product_total_cny' => 1000, 'exchange_rate' => '5000.0000', 'exchange_rate_locked_at' => now()]);
        $this->order->items()->create(['product_name' => 'QA goods', 'price_cny' => 100, 'quantity' => 10, 'subtotal_vnd' => 5000000]);
        app(PurchaseFeeService::class)->enrollPurchase($this->order);
        app(PurchaseFeeService::class)->confirm($this->order);
        $this->case=SupportCase::create(['code' => 'QAF-'.Str::random(12), 'type' => 'refund', 'category' => 'payment', 'title' => 'QA policy', 'description' => 'QA isolated financial foundation',
            'customer_id' => $this->customer->id, 'order_id' => $this->order->id, 'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a',64), 'status' => 'verifying']);
        $this->evidence=$this->case->attachments()->create(['path' => 'qa/finance.pdf', 'name' => 'QA finance evidence.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
    }

    private function preview(string $reason, int $amount, int $quantity = 0): array
    {
        return app(PurchaseAdjustmentPolicy::class)->preview($this->order->fresh(), $reason,
            [['order_item_id' => $this->order->items()->value('id'), 'amount_vnd' => $amount, 'affected_quantity' => $quantity]]);
    }

    private function record(array $preview): FinancialAdjustment
    {
        $document=FinancialAdjustment::create(['adjustment_code' => 'FA-'.Str::uuid(), 'customer_id' => $this->customer->id, 'support_case_id' => $this->case->id,
            'evidence_attachment_id' => $this->evidence->id, 'adjustment_type' => 'credit', 'policy_reason' => $preview['policy_reason'], 'total_amount_vnd' => $preview['total_amount_vnd'],
            'reason' => 'QA approved policy fixture', 'status' => 'draft', 'created_by' => $this->actor->id, 'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b',64), 'metadata' => []]);
        foreach ($preview['items'] as $line) {
            $document->items()->create($line+['reason' => 'QA approved policy fixture']);
        }
        $document->update(['status' => 'posted', 'posted_by' => $this->actor->id, 'posted_at' => now()]);
        return $document;
    }

    private function deny(callable $fn, int $status): void
    {
        try {$fn();$this->fail('Expected guarded rejection');}catch(HttpException $e){$this->assertSame($status,$e->getStatusCode(),$e->getMessage());}
    }

    public static function policyReasons(): array
    {
        return [
            'unperformed cancellation'=>['before_purchase_cancel',25000],
            'unperformed customer cancellation'=>['customer_cancel',25000],
            'shop cancellation'=>['shop_cancel',25000],
            'shop stock shortage'=>['shop_out_of_stock',25000],
            'shop partial missing'=>['shop_missing',25000],
            'wrong shop goods'=>['shop_wrong',25000],
            'staff wrong purchase'=>['staff_wrong',25000],
            'customer exchange retains service fee'=>['customer_exchange',0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('policyReasons')]
    public function test_each_approved_reason_uses_the_locked_rate_without_repricing(string $reason,int $fee): void
    {
        $preview=$this->preview($reason,1000000,0);
        $this->assertSame(1000000,$preview['goods_reduction_vnd']);
        $this->assertSame($fee,$preview['fee_reduction_vnd']);
        $this->assertSame(1000000+$fee,$preview['total_amount_vnd']);
        $this->assertSame(5000000,$this->order->fresh()->product_total_vnd);
        $this->assertSame(125000,\App\Models\OrderServiceCharge::where('order_id',$this->order->id)->value('final_amount_vnd'));
    }

    public function test_policy_rejects_duplicate_lines_foreign_items_excess_quantity_and_arbitrary_surcharge(): void
    {
        $item=$this->order->items()->value('id');$policy=app(PurchaseAdjustmentPolicy::class);
        $line=['order_item_id'=>$item,'amount_vnd'=>1000000,'affected_quantity'=>1];
        $this->deny(fn()=>$policy->preview($this->order,'shop_missing',[$line,$line]),422);
        $this->deny(fn()=>$policy->preview($this->order,'shop_missing',[array_replace($line,['order_item_id'=>PHP_INT_MAX])]),422);
        $this->deny(fn()=>$policy->preview($this->order,'shop_missing',[array_replace($line,['affected_quantity'=>11])]),409);
        $this->deny(fn()=>$policy->preview($this->order,'shop_missing',[$line],1000),422);
        $this->deny(fn()=>$policy->preview($this->order,'arbitrary_surcharge',[$line]),422);
    }

    public function test_policy_examples_cumulative_reductions_and_immutable_documents(): void
    {
        $first=$this->preview('shop_missing',1000000,2);
        $this->assertSame(25000,$first['fee_reduction_vnd']);$this->assertSame(1025000,$first['total_amount_vnd']);
        $document=$this->record($first);
        $second=$this->preview('shop_missing',1000000,2);
        $this->assertSame(25000,$second['fee_reduction_vnd']);
        $this->assertSame(25000,$second['items'][1]['calculation_snapshot']['previous_policy_reductions_vnd']);
        $this->deny(fn()=>$document->update(['reason'=>'Changed after posting']),409);
        $this->deny(fn()=>$document->items()->first()->update(['amount_vnd'=>1]),409);
        $this->deny(fn()=>$document->delete(),409);
        $this->deny(fn()=>$this->preview('shop_missing',4500000,9),409);
    }

    public function test_locked_original_order_and_item_money_cannot_be_changed_in_place(): void
    {
        foreach(['product_total_cny'=>999,'total_amount'=>999,'currency'=>'VND','financial_policy_version'=>null] as $field=>$value){
            $this->deny(fn()=>$this->order->fresh()->forceFill([$field=>$value])->save(),409);
        }
        foreach(['unit_price_vnd'=>1,'subtotal_cny'=>1] as $field=>$value){
            $this->deny(fn()=>$this->order->items()->first()->forceFill([$field=>$value])->save(),409);
        }
        $this->assertSame(5000000,$this->order->fresh()->product_total_vnd);
    }

    public function test_completed_work_survives_purchase_cancellation_and_customer_change_keeps_earned_fee(): void
    {
        $purchase=TaobaoPurchaseOrder::create(['order_id'=>$this->order->id,'platform'=>'taobao','external_order_code'=>'QA-'.Str::uuid(),'status'=>'confirmed','confirmed_by'=>$this->actor->id,'confirmed_at'=>now()]);
        $purchase->items()->create(['order_item_id'=>$this->order->items()->value('id'),'quantity'=>4]);
        $purchase->evidence()->create(['original_path'=>'qa/purchase.png','original_filename'=>'QA TEST purchase.png','evidence_type'=>'purchase_confirmation','mime_type'=>'image/png','file_size'=>100,'uploaded_by'=>$this->actor->id]);
        app(PurchaseExecutionService::class)->capture($purchase);app(PurchaseExecutionService::class)->capture($purchase);
        $this->assertSame(1,PurchaseExecutionItem::where('order_id',$this->order->id)->count());
        $purchase->update(['status'=>'cancelled']);
        $preview=$this->preview('customer_cancel',5000000,10);
        $this->assertSame(75000,$preview['fee_reduction_vnd']);
        $this->assertSame(2000000,$preview['items'][0]['calculation_snapshot']['performed_goods_vnd']);
        $this->assertSame(125000,$this->preview('shop_cancel',5000000,10)['fee_reduction_vnd']);
        $this->assertSame(0,$this->preview('customer_exchange',1000000,2)['fee_reduction_vnd']);
        $this->deny(fn()=>PurchaseExecutionItem::where('order_id',$this->order->id)->first()->delete(),409);
    }

    public function test_confirmed_purchase_without_execution_evidence_is_unknown_not_unbought(): void
    {
        $purchase=TaobaoPurchaseOrder::create(['order_id'=>$this->order->id,'platform'=>'taobao','external_order_code'=>'QA-'.Str::uuid(),'status'=>'cancelled','confirmed_by'=>$this->actor->id,'confirmed_at'=>now()]);
        $purchase->items()->create(['order_item_id'=>$this->order->items()->value('id'),'quantity'=>1]);
        $this->deny(fn()=>$this->preview('before_purchase_cancel',5000000,10),409);
    }

    public function test_special_waiver_never_increases_remaining_policy_refund_capacity(): void
    {
        $policy=app(PurchaseAdjustmentPolicy::class);
        $special=$policy->preview($this->order,'special_fee_waiver',[],115000);$this->record($special);
        $next=$this->preview('shop_wrong',1000000,2);
        $this->assertSame(10000,$next['fee_reduction_vnd']);
        $this->record($next);
        $this->assertSame(0,$this->preview('staff_wrong',1000000,2)['fee_reduction_vnd']);
    }

    public function test_durable_action_receipts_check_payload_actor_and_rollback(): void
    {
        $service=app(FinancialCommandService::class);$key=(string)Str::uuid();$writes=0;
        $write=function()use(&$writes){$writes++;return ['value'=>1];};
        $args=[$this->actor,$this->customer->id,[$this->order->id],'adjustment.propose',$key,['amount'=>100,'reason'=>'QA']];
        $this->assertSame(['value'=>1],$service->run(...[...$args,$write]));
        $this->assertSame(['value'=>1],$service->run(...[...$args,$write]));$this->assertSame(1,$writes);
        $changed=$args;$changed[5]['amount']=101;$this->deny(fn()=>$service->run(...[...$changed,$write]),409);
        $other=$this->actor->replicate();$other->email=Str::uuid().'@example.test';$other->save();$changed=$args;$changed[0]=$other;
        $this->deny(fn()=>$service->run(...[...$changed,$write]),403);
        $failed=(string)Str::uuid();$args[4]=$failed;
        try{$service->run(...[...$args,function(){throw new \RuntimeException('QA command fault');}]);$this->fail('Expected fault');}catch(\RuntimeException $e){$this->assertSame('QA command fault',$e->getMessage());}
        $this->assertFalse(FinancialActionReceipt::where('idempotency_key',$failed)->exists());
        $this->assertSame(['value'=>1],$service->run(...[...$args,$write]));
    }

    public function test_service_workflow_requires_approval_independent_posting_and_append_only_reversal(): void
    {
        $other=$this->actor->replicate();$other->email=Str::uuid().'@example.test';$other->save();
        \App\Models\CaseResolution::create(['support_case_id'=>$this->case->id,'plan'=>'refund','root_cause'=>'shop_shortage','responsible_party'=>'shop',
            'findings'=>'QA verified shop shortage','proposed_by'=>$this->actor->id,'approved_by'=>$other->id,'approved_at'=>now(),'version'=>2,
            'evidence_attachment_id'=>$this->evidence->id]);
        $service=app(\App\Services\Finance\FinancialAdjustmentService::class);
        $input=['order_id'=>$this->order->id,'policy_reason'=>'shop_missing','goods'=>[['order_item_id'=>$this->order->items()->value('id'),'amount_vnd'=>1000000,'affected_quantity'=>2]],
            'reason'=>'QA verified missing goods','evidence_attachment_id'=>$this->evidence->id,'idempotency_key'=>(string)Str::uuid()];
        $doc=$service->propose($this->case,$input,$this->actor);
        $this->assertSame($doc->id,$service->propose($this->case,$input,$this->actor)->id);
        $this->assertSame(1025000,$doc->total_amount_vnd);
        $act=fn($action,$actor,$document)=>$service->act($this->case,$document,['action'=>$action,'version'=>$document->version,'note'=>'QA decision with evidence','idempotency_key'=>(string)Str::uuid()],$actor);
        $this->deny(fn()=>$act('post',$this->actor,$doc),403);
        $doc=$act('submit',$this->actor,$doc);$this->assertSame('pending_approval',$doc->status);
        $doc=$act('approve',$other,$doc);$this->assertSame('approved',$doc->status);
        $this->deny(fn()=>$act('post',$other,$doc),403);
        $post=['action'=>'post','version'=>$doc->version,'note'=>'QA independent financial posting','idempotency_key'=>(string)Str::uuid()];
        $doc=$service->act($this->case,$doc,$post,$this->actor);$this->assertSame('posted',$doc->status);
        $this->assertSame($doc->id,$service->act($this->case,$doc,$post,$this->actor)->id);
        $reversal=$service->proposeReversal($this->case,$doc,['reason'=>'QA approved correction of policy','evidence_attachment_id'=>$this->evidence->id,'idempotency_key'=>(string)Str::uuid()],$this->actor);
        $this->assertSame('debit',$reversal->adjustment_type);$this->assertSame($doc->id,$reversal->reversal_of_id);
        $reversal=$act('submit',$this->actor,$reversal);$reversal=$act('approve',$other,$reversal);$reversal=$act('post',$this->actor,$reversal);
        $this->assertSame('posted',$reversal->status);
        $this->assertSame(25000,$this->preview('shop_missing',1000000,2)['fee_reduction_vnd']);
        $this->assertSame(5000000,$this->order->fresh()->product_total_vnd);
    }

    public function test_before_purchase_cancel_has_zero_fee_and_zero_obligation_without_fake_receipt(): void
    {
        $this->case->update(['type'=>'cancel','category'=>'cancel']);
        \App\Models\CaseResolution::create(['support_case_id'=>$this->case->id,'plan'=>'cancel','root_cause'=>'customer_request','responsible_party'=>'customer',
            'findings'=>'QA customer cancels before purchase','proposed_by'=>$this->actor->id,'approved_by'=>$this->actor->id,'approved_at'=>now(),'version'=>2,'evidence_attachment_id'=>$this->evidence->id]);
        $service=app(\App\Services\Finance\FinancialAdjustmentService::class);
        $input=['order_id'=>$this->order->id,'policy_reason'=>'before_purchase_cancel','goods'=>[['order_item_id'=>$this->order->items()->value('id'),'amount_vnd'=>5000000,'affected_quantity'=>10]],
            'reason'=>'QA cancel all unperformed goods','evidence_attachment_id'=>$this->evidence->id,'idempotency_key'=>(string)Str::uuid()];
        $doc=$service->propose($this->case,$input,$this->actor);
        $other=$this->actor->replicate();$other->email=Str::uuid().'@example.test';$other->save();
        foreach(['submit','approve','post'] as $action){$doc=$service->act($this->case,$doc,['action'=>$action,'version'=>$doc->version,'note'=>'QA cancellation with approved basis','idempotency_key'=>(string)Str::uuid()],$action==='approve'?$other:$this->actor);}
        $settlement=$this->order->paymentVouchers()->where('voucher_type','financial_settlement')->firstOrFail();
        $this->assertSame(0,(int)$settlement->remaining_amount);$this->assertSame(0,$settlement->transactions()->count());
        $this->assertSame(0,$settlement->financial_position['net_obligation_vnd']);
        $this->assertSame(5125000,(int)$settlement->total_amount);
        $finance=app(\App\Services\Finance\FinancialCancellationService::class);
        $this->assertTrue($finance->inspect($this->order)['can_cancel']);
        $this->deny(fn()=>$this->order->update(['status'=>'cancelled']),409);
        $this->case->update(['status'=>'pending_approval','assigned_to'=>$this->actor->id]);
        app(\App\Services\Support\SupportCaseService::class)->cancelOrder($this->case,$this->actor,$this->case->version,'QA approved cancellation settled at source');
        $this->assertSame('cancelled',$this->order->fresh()->status);
        $this->assertSame('resolved',$this->case->fresh()->status);
        $this->assertSame(125000,\App\Models\OrderServiceCharge::where('order_id',$this->order->id)->value('final_amount_vnd'));
        $this->assertTrue(\App\Services\Finance\FinancialCancellationService::isApprovedSettlement($settlement));
    }

    public function test_http_preview_proposal_scoping_and_financial_evidence_permissions(): void
    {
        $this->actingAs($this->actor,'api');
        $input=['order_id'=>$this->order->id,'policy_reason'=>'shop_missing','goods'=>[['order_item_id'=>$this->order->items()->value('id'),'amount_vnd'=>1000000,'affected_quantity'=>2]],
            'reason'=>'QA HTTP approved shortage proposal','evidence_attachment_id'=>$this->evidence->id,'idempotency_key'=>(string)Str::uuid()];
        $this->postJson('/api/support-cases/'.$this->case->id.'/financial-adjustments/preview',$input)->assertOk()->assertJsonPath('fee_reduction_vnd',25000);
        $created=$this->postJson('/api/support-cases/'.$this->case->id.'/financial-adjustments',$input)->assertOk()->assertJsonPath('adjustment.status','draft');
        $id=$created->json('adjustment.id');
        $this->postJson('/api/support-cases/'.$this->case->id.'/financial-adjustments',$input)->assertOk()->assertJsonPath('adjustment.id',$id);
        $this->getJson('/api/support-cases/'.$this->case->id.'/financial-adjustments')->assertOk()->assertJsonPath('documents.0.id',$id);
        $this->assertContains($this->evidence->id,app(\App\Services\Support\CaseEvidenceService::class)->financialIds($this->case));
        $other=$this->case->replicate();$other->code='QAF-'.Str::random(12);$other->idempotency_key=(string)Str::uuid();$other->save();
        $this->postJson('/api/support-cases/'.$other->id.'/financial-adjustments/'.$id.'/action',[
            'action'=>'submit','version'=>1,'note'=>'QA cross case must reject','idempotency_key'=>(string)Str::uuid()])->assertNotFound();
        $restricted=Role::create(['name'=>'QA no finance '.Str::uuid(),'permissions'=>['support_cases.read','support_cases.refund.read']]);
        $this->actor->role_id=$restricted->id;$this->actor->save();$this->actor->unsetRelation('role');
        $this->postJson('/api/support-cases/'.$this->case->id.'/financial-adjustments/preview',$input)->assertForbidden();
    }

    public function test_partial_completed_purchase_cancels_at_source_and_retained_fee_remains_payable(): void
    {
        $this->case->update(['type'=>'cancel','category'=>'cancel','status'=>'pending_approval','assigned_to'=>$this->actor->id]);
        $purchase=TaobaoPurchaseOrder::create(['order_id'=>$this->order->id,'platform'=>'taobao','external_order_code'=>'QA-'.Str::uuid(),'status'=>'confirmed','confirmed_by'=>$this->actor->id,'confirmed_at'=>now()]);
        $purchase->items()->create(['order_item_id'=>$this->order->items()->value('id'),'quantity'=>4]);
        $purchase->evidence()->create(['original_path'=>'qa/completed.png','original_filename'=>'QA TEST completed purchase.png','evidence_type'=>'purchase_confirmation','mime_type'=>'image/png','file_size'=>100,'uploaded_by'=>$this->actor->id]);
        app(PurchaseExecutionService::class)->capture($purchase);
        $other=$this->actor->replicate();$other->email=Str::uuid().'@example.test';$other->save();
        \App\Models\CaseResolution::create(['support_case_id'=>$this->case->id,'plan'=>'cancel','root_cause'=>'shop_cancel_accepted','responsible_party'=>'customer',
            'findings'=>'QA shop permits cancellation; customer changes mind after four correct purchases','proposed_by'=>$this->actor->id,'approved_by'=>$other->id,'approved_at'=>now(),'version'=>2,'evidence_attachment_id'=>$this->evidence->id]);
        $this->case->workItems()->create(['kind'=>'shop_verification','department'=>'sales','title'=>'QA shop accepted cancellation','status'=>'completed','required'=>true,
            'result'=>'QA shop permits cancellation and goods refund only, no external verification asserted','evidence_attachment_id'=>$this->evidence->id,'created_by'=>$this->actor->id,
            'idempotency_key'=>(string)Str::uuid(),'request_hash'=>str_repeat('c',64)]);
        $service=app(\App\Services\Finance\FinancialAdjustmentService::class);
        $doc=$service->propose($this->case,['order_id'=>$this->order->id,'policy_reason'=>'customer_cancel','goods'=>[['order_item_id'=>$this->order->items()->value('id'),'amount_vnd'=>5000000,'affected_quantity'=>10]],
            'reason'=>'QA customer cancellation with accepted goods refund','evidence_attachment_id'=>$this->evidence->id,'idempotency_key'=>(string)Str::uuid()],$this->actor);
        foreach(['submit','approve','post'] as $action)$doc=$service->act($this->case,$doc,['action'=>$action,'version'=>$doc->version,'note'=>'QA independent policy decision','idempotency_key'=>(string)Str::uuid()],$action==='approve'?$other:$this->actor);
        $voucher=$this->order->paymentVouchers()->where('voucher_type','financial_settlement')->firstOrFail();
        $this->assertSame(50000,(int)$voucher->remaining_amount);$this->assertSame(0,$voucher->transactions()->count());
        app(\App\Services\Support\SupportCaseService::class)->cancelOrder($this->case->fresh(),$this->actor,$this->case->fresh()->version,'QA source cancelled with earned work retained');
        $this->assertSame('cancelled',$purchase->fresh()->status);$this->assertSame('cancelled',$this->order->fresh()->status);
        $this->assertSame(50000,(int)$voucher->fresh()->remaining_amount);
        $this->assertSame(4,array_values(app(PurchaseExecutionService::class)->inspect($this->order->fresh()))[0]['quantity']);
        $input=['amount'=>50000,'payment_method'=>'cash','note'=>'QA actual receipt for retained fee only','idempotency_key'=>(string)Str::uuid()];
        $payments=app(\App\Services\Payments\PaymentVoucherService::class);$payments->confirmTransaction($voucher->id,$input);$payments->confirmTransaction($voucher->id,$input);
        $this->assertSame(0,(int)$voucher->fresh()->remaining_amount);$this->assertSame(50000,(int)$voucher->transactions()->sum('amount'));
        $this->assertSame(1,$voucher->invoice()->count());$this->assertSame(5000000,$this->order->fresh()->product_total_vnd);
    }
}
