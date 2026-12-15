<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\OrderResolver;
use App\Models\{AuditLog, Customer, CustomerAccount, ExchangeRate, Order, OrderItem, OrderPurchaseAssignment, PaymentAccount, PaymentVoucher, RiskDepositPolicy, Role, User};
use App\Services\Orders\{CustomerOrderCancellation, CustomerPurchaseRequestService, OrderPricingService, PurchaseOwnershipService};
use App\Services\Payments\PaymentVoucherService;
use App\Services\Support\{CaseHandlingService, SupportCaseService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchaseOrderIntakeTest extends TestCase
{
    use DatabaseTransactions;
    private User $buyer;
    private User $other;
    private User $admin;
    private User $csr;
    private Customer $customer;
    private CustomerAccount $account;

    protected function setUp(): void
    {
        parent::setUp(); $this->assertApprovedMysqlTestConnection();
        $tag = Str::random(12);
        foreach (['buyer' => ['sales', ['orders.read','orders.update','support_cases.read','support_cases.update','support_cases.support.read','support_cases.cancel.read']], 'other' => ['sales', ['orders.read','orders.update']], 'admin' => ['operations', ['all']], 'csr' => ['customer_service', ['orders.read','orders.create','orders.update']]] as $key => [$department,$permissions]) {
            $role=Role::create(['key'=>'qa_intake_'.$key.'_'.$tag,'name'=>'QA intake '.$key.' '.$tag,'permissions'=>$permissions]);
            $this->$key = User::factory()->create([
                'email' => 'qa-intake-'.$key.'-'.Str::uuid().'@example.test',
                'role_id' => $role->id,
                'department' => $department,
                'status' => 'active',
            ]);
        }
        $this->customer=Customer::create(['code'=>'QI-'.$tag,'name'=>'QA intake customer','phone'=>'0900000000','status'=>'active']);
        $this->account=CustomerAccount::create(['customer_id'=>$this->customer->id,'email'=>$tag.'@example.test','phone_e164'=>'+849'.random_int(10000000,99999999),'password'=>'QA-only','status'=>'active','email_verified_at'=>now()]);
        ExchangeRate::create(['from_currency'=>'CNY','to_currency'=>'VND','rate'=>3600,'effective_from'=>now()->subSecond(),'is_active'=>true]);
        PaymentAccount::create(['bank_name'=>'QA','bank_code'=>'MB','account_number'=>'QI-'.$tag,'account_holder'=>'QA ONLY','is_active'=>true,'is_default'=>true]);
        RiskDepositPolicy::where('code','low')->update(['is_active'=>true,'requires_manager_approval'=>false]);
    }


    public function test_purchase_fee_locks_in_actual_confirmation_and_stays_out_of_deposit(): void
    {
        config(['purchase_fees.enabled'=>true]);
        \App\Models\FeeRateCard::where('status','published')->update(['status'=>'retired']);
        $card=\App\Models\FeeRateCard::first()->replicate();$card->version=\App\Models\FeeRateCard::max('version')+1;$card->status='draft';$card->effective_from=now()->subDay();$card->save();
        $card->details()->create(['amount_from_vnd'=>0,'amount_to_vnd'=>null,'percentage'=>'3.0000','sort_order'=>0]);$card->update(['status'=>'published']);
        $order=$this->order();app(\App\Services\Fees\PurchaseFeeService::class)->enrollPurchase($order);
        $input=$this->input();$confirmed=$this->confirm($order,input:$input);
        $charge=\App\Models\OrderServiceCharge::where('order_id',$order->id)->sole();
        $this->assertSame(360000,$charge->base_amount_vnd);$this->assertSame(10800,$charge->final_amount_vnd);
        $this->assertSame(360000,$confirmed->product_total_vnd);$this->assertSame('100.00',$confirmed->product_total_cny);
        $voucher=PaymentVoucher::where('order_id',$order->id)->sole();
        $this->assertSame('deposit',$voucher->voucher_type);$this->assertSame(252000,(int)$voucher->total_amount);
        $this->assertSame(0,$voucher->items()->where('item_type','purchase_fee')->count());
        $this->confirm($order,input:$input);$this->assertSame(1,\App\Models\OrderServiceCharge::where('order_id',$order->id)->count());
    }

    private function order(): Order
    {
        $o=Order::create(['order_code'=>'QA-INTAKE-'.Str::random(12),'customer_id'=>$this->customer->id,'status'=>'pending','creation_source'=>'customer_portal','submitted_at'=>now(),'submitted_by_customer_account_id'=>$this->account->id,'total_amount'=>0]);
        OrderItem::create(['order_id'=>$o->id,'product_name'=>'QA SKU','quantity'=>2,'price_cny'=>50]);
        return app(OrderPricingService::class)->recalculateOrderTotals($o->fresh('items'));
    }

    private function input(bool $waive=false): array
    {
        return ['status'=>$waive?'purchasing':'awaiting_deposit','risk_level'=>'low','risk_reason'=>'QA verified all source conditions','risk_evidence'=>['seller_checked'=>true,'product_checked'=>true,'returns_checked'=>true,'anomaly_checked'=>true],'waive_deposit'=>$waive,'exception_reason'=>$waive?'QA approved deposit waiver with manager permission':null,'confirmation_key'=>(string)Str::uuid()];
    }

    private function confirm(Order $o, ?User $actor=null, ?array $input=null): Order
    {
        Auth::login($actor??$this->buyer);
        if ($o->fresh()->status === 'pending') app(PurchaseOwnershipService::class)->confirmReceipt($o, Auth::user(), (string)Str::uuid());
        return app(OrderResolver::class)->update(null,['id'=>$o->id,'input'=>$input??$this->input()]);
    }

    public function test_real_customer_submission_is_pending_unassigned_and_reads_do_not_receive(): void
    {
        config(['cross_border.enabled'=>false]);
        $w=\App\Models\VnWarehouse::create(['code'=>'QI-'.Str::random(8),'name'=>'QA pickup','address'=>'QA','status'=>'active']);
        $o=app(CustomerPurchaseRequestService::class)->submit($this->customer->id,$this->account->id,['idempotency_key'=>(string)Str::uuid(),'delivery_method'=>'pickup_at_warehouse','collection_method'=>'prepaid','vn_warehouse_id'=>$w->id,'warehouse_confirmed'=>true,'items'=>[['local_item_id'=>(string)Str::uuid(),'product_url'=>'https://item.taobao.com/item.htm?id=123','platform'=>'taobao','title'=>'QA SKU','quantity'=>2,'reference_price_cny'=>50]]])['order'];
        $this->assertSame('pending',$o->status);$this->assertSame('customer_portal',$o->creation_source);$this->assertSame($this->account->id,$o->submitted_by_customer_account_id);$this->assertNull($o->created_by);
        $this->actingAs($this->buyer,'api')->getJson('/api/orders/'.$o->id.'/purchase-owner')->assertOk()->assertJsonPath('can_confirm',true);
        $this->assertNull(OrderPurchaseAssignment::find($o->id));$this->assertNull($o->fresh()->approved_at);
    }

    public function test_confirmation_and_deposit_atomically_record_owner_receiver_and_approver(): void
    {
        $o=$this->order();$in=$this->input();$confirmed=$this->confirm($o,input:$in);
        $this->assertSame('awaiting_deposit',$confirmed->status);$a=OrderPurchaseAssignment::findOrFail($o->id);
        $this->assertSame($this->buyer->id,$a->owner_id);$this->assertNotNull($a->accepted_at);$this->assertSame($this->buyer->id,$confirmed->approved_by);$this->assertNotNull($confirmed->approved_at);$this->assertNull($confirmed->created_by);
        $this->assertSame(1,PaymentVoucher::where('order_id',$o->id)->where('voucher_type','deposit')->count());
        $this->assertDatabaseHas('audit_logs',['entity_type'=>'Order','entity_id'=>$o->id,'action'=>'order_confirmed','user_id'=>$this->buyer->id]);
        $this->assertSame($this->buyer->id,app(PurchaseOwnershipService::class)->describe($confirmed)['accepted_by']['id']);
        $this->confirm($o,$this->buyer,$in);
        $this->assertSame(1,AuditLog::where('entity_type','Order')->where('entity_id',$o->id)->where('action','order_confirmed')->count());
        $this->assertSame(1,AuditLog::where('entity_type','OrderPurchaseAssignment')->where('entity_id',$o->id)->where('action','purchase_owner_accept')->count());
        $this->assertSame(1,PaymentVoucher::where('order_id',$o->id)->count());
    }

    public function test_super_admin_can_confirm_waived_order_without_becoming_sales(): void
    {
        $o=$this->order();$r=$this->confirm($o,$this->admin,$this->input(true));
        $this->assertSame('purchasing',$r->status);$this->assertSame($this->admin->id,$r->approved_by);$this->assertSame('operations',$this->admin->fresh()->department);$this->assertSame($this->admin->id,$r->purchaseAssignment->owner_id);
        $this->assertSame(0,PaymentVoucher::where('order_id',$o->id)->count());
    }

    public function test_confirmation_retry_rejects_changed_actor_or_payload_but_legacy_exact_retry_is_safe(): void
    {
        $o=$this->order();$in=$this->input();$this->confirm($o,input:$in);
        foreach ([[$this->other,$in],[$this->buyer,[...$in,'risk_reason'=>'Different reviewed content']]] as [$actor,$payload]) {
            try {$this->confirm($o,$actor,$payload);$this->fail('Conflicting retry');}
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(409,$e->getStatusCode());}
        }
        $legacy=$this->order();$input=$this->input();unset($input['confirmation_key']);
        $this->confirm($legacy,input:$input);$this->confirm($legacy,input:$input);
        $this->assertSame(1,PaymentVoucher::where('order_id',$legacy->id)->count());
        $this->assertSame(1,AuditLog::where('entity_type','Order')->where('entity_id',$legacy->id)->where('action','order_confirmed')->count());
    }

    public function test_confirmation_keeps_an_existing_explicit_acceptance_timestamp(): void
    {
        $o=$this->order();$svc=app(PurchaseOwnershipService::class);
        $svc->change($o,['action'=>'assign','owner_id'=>$this->buyer->id,'version'=>0,'reason'=>'QA allocation before acceptance','idempotency_key'=>(string)Str::uuid()],$this->admin);
        $svc->change($o,['action'=>'accept','version'=>1,'idempotency_key'=>(string)Str::uuid()],$this->buyer);
        $accepted=OrderPurchaseAssignment::findOrFail($o->id)->accepted_at->toISOString();
        $this->travel(2)->minutes();$this->confirm($o);
        $this->assertSame($accepted,OrderPurchaseAssignment::findOrFail($o->id)->accepted_at->toISOString());
        $this->assertSame(1,AuditLog::where('entity_type','OrderPurchaseAssignment')->where('entity_id',$o->id)->where('action','purchase_owner_accept')->count());
        $this->travelBack();
    }

    public function test_assigned_buyer_accepts_and_preserves_assigner_then_explicit_transfer_preserves_confirmation(): void
    {
        $o=$this->order();$svc=app(PurchaseOwnershipService::class);$svc->change($o,['action'=>'assign','owner_id'=>$this->buyer->id,'version'=>0,'reason'=>'QA initial allocation','idempotency_key'=>(string)Str::uuid()],$this->admin);
        $r=$this->confirm($o);$a=$r->purchaseAssignment;$this->assertSame($this->admin->id,$a->assigned_by);$this->assertSame(1,OrderPurchaseAssignment::where('order_id',$o->id)->count());
        $svc->change($r,['action'=>'assign','owner_id'=>$this->other->id,'version'=>$a->version,'reason'=>'QA explicit buyer transfer','idempotency_key'=>(string)Str::uuid()],$this->admin);
        $r->refresh();$this->assertSame($this->buyer->id,$r->approved_by);$this->assertSame($this->other->id,$r->purchaseAssignment->owner_id);$this->assertNull($r->purchaseAssignment->accepted_at);$this->assertNotNull($r->purchaseAssignment->started_at);
    }

    public function test_another_buyer_or_admin_does_not_silently_replace_existing_owner(): void
    {
        $o=$this->order();app(PurchaseOwnershipService::class)->change($o,['action'=>'assign','owner_id'=>$this->buyer->id,'version'=>0,'reason'=>'QA assigned first','idempotency_key'=>(string)Str::uuid()],$this->admin);
        foreach([$this->other,$this->admin] as $actor){try{$this->confirm($o,$actor);$this->fail('Must reject a foreign owner');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(409,$e->getStatusCode());}}
        $this->assertSame('pending',$o->fresh()->status);$this->assertNull($o->fresh()->approved_by);$this->assertSame($this->buyer->id,$o->fresh()->purchaseAssignment->owner_id);$this->assertNull($o->fresh()->purchaseAssignment->accepted_at);
    }

    public function test_deposit_failure_preserves_intake_and_rolls_back_only_financial_setup(): void
    {
        $o=$this->order();$this->mock(PaymentVoucherService::class)->shouldReceive('createDepositVoucher')->once()->andThrow(new \RuntimeException('QA deposit failed'));
        try{$this->confirm($o);$this->fail('Must fail');}catch(\RuntimeException $e){$this->assertSame('QA deposit failed',$e->getMessage());}
        $this->assertSame('pending',$o->fresh()->status);$this->assertSame($this->buyer->id,OrderPurchaseAssignment::findOrFail($o->id)->owner_id);$this->assertSame($this->buyer->id,$o->fresh()->approved_by);$this->assertNull($o->fresh()->exchange_rate_locked_at);$this->assertSame(0,PaymentVoucher::where('order_id',$o->id)->count());$this->assertSame(0,AuditLog::where('entity_id',$o->id)->where('action','order_deposit_setup')->count());
    }

    public function test_staff_creator_is_not_owner_and_csr_cannot_confirm(): void
    {
        Auth::login($this->csr);$o=app(OrderResolver::class)->create(null,['input'=>['customer_id'=>$this->customer->id,'items'=>[['product_name'=>'QA staff-created SKU','quantity'=>1,'price_cny'=>50]]]]);
        $this->assertSame($this->csr->id,$o->created_by);$this->assertSame('admin_portal',$o->creation_source);$this->assertNull($o->purchaseAssignment);
        try{$this->confirm($o,$this->csr);$this->fail('CSR is not a buyer');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(403,$e->getStatusCode());}
        $this->assertNull(OrderPurchaseAssignment::find($o->id));$r=$this->confirm($o);$this->assertSame($this->csr->id,$r->created_by);$this->assertSame($this->buyer->id,$r->purchaseAssignment->owner_id);
    }

    public function test_cancelled_order_cannot_be_confirmed_and_acceptance_blocks_self_cancel(): void
    {
        $o=$this->order();$o->update(['status'=>'cancelled']);try{$this->confirm($o);$this->fail('Cancelled');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame(422,$e->getStatusCode());}$this->assertNull(OrderPurchaseAssignment::find($o->id));
        $o=$this->order();$this->assertTrue(app(CustomerOrderCancellation::class)->inspect($o)['can_self_cancel']);$this->confirm($o);$this->assertFalse(app(CustomerOrderCancellation::class)->inspect($o->fresh())['can_self_cancel']);
    }

    public function test_support_prefers_whole_order_owner_without_using_shop_creators(): void
    {
        $o=$this->order();$this->confirm($o);$case=app(SupportCaseService::class)->create(['type'=>'cancel','category'=>'cancel','order_id'=>$o->id,'title'=>'QA verify cancellation','description'=>'QA buyer owner selection','idempotency_key'=>(string)Str::uuid()],$this->admin,$this->customer->id,null);
        $work=app(CaseHandlingService::class)->work($case,['kind'=>'shop_verification','department'=>'sales','title'=>'QA ask primary buyer','idempotency_key'=>(string)Str::uuid()],$this->admin);
        $this->assertSame($this->buyer->id,$work->assigned_to);$this->assertSame($this->buyer->id,OrderPurchaseAssignment::find($o->id)->owner_id);
    }

    public function test_graphql_confirmation_uses_auth_identity_and_returns_assignment_fields(): void
    {
        $o=$this->order();$this->actingAs($this->buyer,'api');app(PurchaseOwnershipService::class)->confirmReceipt($o,$this->buyer,(string)Str::uuid());
        $this->postJson('/graphql',['query'=>'mutation($id:ID!,$input:UpdateOrderInput!){updateOrder(id:$id,input:$input){id status approved_by approved_at approver{id name} purchaseAssignment{owner_id accepted_at owner{id name}}}}','variables'=>['id'=>$o->id,'input'=>$this->input()]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.updateOrder.approved_by',(string)$this->buyer->id)->assertJsonPath('data.updateOrder.purchaseAssignment.owner_id',(string)$this->buyer->id);
    }
    public function test_intake_endpoint_persists_pending_receipt_without_any_financial_work(): void
    {
        config(['business.financial_writes_enabled'=>false]);
        ExchangeRate::query()->update(['is_active'=>false]);
        $o=$this->order();$key=(string)Str::uuid();
        $this->actingAs($this->buyer,'api')->postJson('/api/orders/'.$o->id.'/receive',['idempotency_key'=>$key])->assertOk()->assertJsonPath('assignment.owner.id',$this->buyer->id);
        $o->refresh();$this->assertSame('pending',$o->status);$this->assertSame($this->buyer->id,$o->approved_by);$accepted=$o->purchaseAssignment->accepted_at->toISOString();
        $this->assertNull($o->exchange_rate_locked_at);$this->assertSame(0,PaymentVoucher::where('order_id',$o->id)->count());
        $this->assertDatabaseMissing('order_deposit_policy_snapshots',['order_id'=>$o->id]);
        $this->getJson('/api/orders/'.$o->id.'/purchase-owner')->assertOk()->assertJsonPath('can_confirm',false)->assertJsonPath('can_setup_deposit',true);
        $this->postJson('/api/orders/'.$o->id.'/receive',['idempotency_key'=>$key])->assertOk();
        $this->assertSame($accepted,$o->fresh()->purchaseAssignment->accepted_at->toISOString());
        $this->assertSame(1,AuditLog::where('entity_type','Order')->where('entity_id',$o->id)->where('action','order_confirmed')->count());
        $this->assertFalse(app(CustomerOrderCancellation::class)->inspect($o)['can_self_cancel']);
        try {
            app(\App\Services\Orders\TaobaoPurchaseOrderService::class)->save($o->id, [], $this->buyer->id);
            $this->fail('Receipt alone must not allow shop purchasing.');
        } catch (\App\Exceptions\TaobaoPurchaseValidationException $e) {
            $this->assertStringContainsString('Đang đặt hàng', $e->getMessage());
        }
        $this->actingAs($this->other,'api')->postJson('/api/orders/'.$o->id.'/receive',['idempotency_key'=>(string)Str::uuid()])->assertStatus(409);
    }

    public function test_financial_setup_cannot_implicitly_receive_an_unowned_pending_order(): void
    {
        $o=$this->order();Auth::login($this->buyer);
        try {app(OrderResolver::class)->update(null,['id'=>$o->id,'input'=>$this->input()]);$this->fail('Must receive first');}
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(422,$e->getStatusCode());}
        $this->assertNull($o->fresh()->purchaseAssignment);$this->assertNull($o->fresh()->approved_at);$this->assertSame(0,PaymentVoucher::where('order_id',$o->id)->count());
    }

    public function test_legacy_explicitly_accepted_order_does_not_need_to_repeat_intake(): void
    {
        $o=$this->order();$svc=app(PurchaseOwnershipService::class);
        $svc->change($o,['action'=>'assign','owner_id'=>$this->buyer->id,'version'=>0,'reason'=>'QA legacy explicit assignment','idempotency_key'=>(string)Str::uuid()],$this->admin);
        $svc->change($o,['action'=>'accept','version'=>1,'idempotency_key'=>(string)Str::uuid()],$this->buyer);
        $accepted=$o->fresh()->purchaseAssignment->accepted_at->toISOString();
        $this->actingAs($this->buyer,'api')->getJson('/api/orders/'.$o->id.'/purchase-owner')->assertOk()->assertJsonPath('can_confirm',false)->assertJsonPath('can_setup_deposit',true);
        $r=app(OrderResolver::class)->update(null,['id'=>$o->id,'input'=>$this->input()]);
        $this->assertSame('awaiting_deposit',$r->status);$this->assertSame($accepted,$r->purchaseAssignment->accepted_at->toISOString());
        $this->assertNull($r->approved_by); // Do not backfill a historical confirmer from a creator or current operator.
    }

}
