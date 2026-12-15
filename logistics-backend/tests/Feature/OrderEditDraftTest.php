<?php
namespace Tests\Feature;

use App\GraphQL\Resolvers\OrderResolver;
use App\Models\{AuditLog,Customer,Order,OrderItem,OrderTracking,OrderTrackingItem,Role,User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrderEditDraftTest extends TestCase
{
    use DatabaseTransactions;
    protected function setUp(): void { parent::setUp(); $this->assertApprovedMysqlTestConnection(); }
    private function fixture(): Order {
        $role=Role::create(['name'=>'Order edit QA '.uniqid(),'permissions'=>['orders.read','orders.update','audit_logs.read']]);
        $user=User::create(['name'=>'QA editor','email'=>uniqid().'@example.test','password'=>bcrypt('test-only'),'status'=>'active','role_id'=>$role->id]);
        Auth::login($user);
        $customer=Customer::create(['code'=>'EDIT'.uniqid(),'name'=>'QA customer','phone'=>'0900000012','status'=>'active']);
        $order=Order::create(['order_code'=>'EDIT'.uniqid(),'customer_id'=>$customer->id,'created_by'=>$user->id,'status'=>'pending','total_amount'=>0,'currency'=>'CNY']);
        $order->items()->create(['product_name'=>'Original','price_cny'=>1.99,'quantity'=>1]);
        return $order->fresh('items');
    }
    private function context(Order $order): array { return json_decode(app(OrderResolver::class)->editContext($order->fresh(),[]),true); }
    private function update(Order $order,array $input):Order {return app(OrderResolver::class)->update(null,['id'=>$order->id,'input'=>['expected_revision'=>$this->context($order)['revision'],...$input]]);}
    private function row(OrderItem $item,array $extra=[]):array {return [...$item->only(['product_name','product_link','product_image','price_cny','quantity','note','seller','shop_id','shop_name','size','color']),'id'=>$item->id,'price_cny'=>(float)$item->price_cny,...$extra];}
    public function test_atomic_edit_preserves_ids_and_signed_metadata_without_changing_financial_snapshots():void {
        $order=$this->fixture();$id=$order->items->first()->id;$before=$order->only(['status','exchange_rate','exchange_rate_locked_at','deposit_amount_vnd']);
        $saved=$this->update($order,['expected_revision'=>$this->context($order)['revision'],'note'=>'QA note','items'=>[$this->row($order->items->first(),['price_cny'=>2.10,'quantity'=>2,'editor_json'=>json_encode(['attributes'=>[['name'=>'Material','value'=>'Cotton']],'reference_price'=>1.99,'images'=>['https://example.test/image.jpg']])]),['product_name'=>'Added','price_cny'=>.93,'quantity'=>1]]]);
        $this->assertSame($id,$saved->items->first()->id);$this->assertSame('5.13',(string)$saved->product_total_cny);$this->assertCount(2,$saved->items);$this->assertSame($before,$saved->only(array_keys($before)));
        $this->assertSame('Cotton',$this->context($saved)['items'][0]['editor']['attributes'][0]['value']);$this->assertNull($saved->items->first()->note);
        $this->assertTrue(AuditLog::where('action','order_updated')->where('entity_id',$order->id)->exists());
    }
    public function test_stale_revision_is_rejected_without_losing_newer_note():void {
        $order=$this->fixture();$revision=$this->context($order)['revision'];$order->update(['note'=>'Newer change']);
        try{$this->update($order,['expected_revision'=>$revision,'note'=>'stale']);$this->fail('Expected conflict');}catch(HttpException $e){$this->assertSame(409,$e->getStatusCode());}
        $this->assertSame('Newer change',$order->fresh()->note);
    }
    public function test_foreign_item_rolls_back_order_and_earlier_row_changes():void {
        $order=$this->fixture();$other=$this->fixture();
        try{$this->update($order,['note'=>'must rollback','items'=>[$this->row($order->items->first(),['quantity'=>2]),$this->row($other->items->first())]]);$this->fail('Expected ownership guard');}catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}
        $this->assertNull($order->fresh()->note);$this->assertSame(1,$order->items()->first()->quantity);
    }
    public function test_linked_item_delete_is_rejected_and_keeps_links():void {
        $order=$this->fixture();$tracking=OrderTracking::create(['order_id'=>$order->id,'tracking_number'=>'QA'.uniqid(),'status'=>'pending']);
        OrderTrackingItem::create(['order_tracking_id'=>$tracking->id,'order_item_id'=>$order->items->first()->id,'quantity'=>1]);
        $this->assertTrue($this->context($order)['items'][0]['linked']);
        try{$this->update($order,['items'=>[['product_name'=>'replacement','price_cny'=>2,'quantity'=>1]]]);$this->fail('Expected relation guard');}catch(HttpException $e){$this->assertSame(409,$e->getStatusCode());}
        $this->assertSame($order->items->first()->id,$order->items()->first()->id);$this->assertSame(1,$order->items()->count());
    }
    public function test_state_and_permission_are_rechecked_at_save():void {
        $order=$this->fixture();$revision=$this->context($order)['revision'];Auth::user()->role->update(['permissions'=>['orders.read']]);Auth::user()->unsetRelation('role');
        $this->assertFalse($this->context($order)['products']);
        try{$this->update($order,['expected_revision'=>$revision,'note'=>'forbidden']);$this->fail('Expected permission guard');}catch(HttpException $e){$this->assertSame(403,$e->getStatusCode());}
        $this->assertNull($order->fresh()->note);
    }
    public function test_readonly_preview_never_writes_rate_fee_or_items():void {
        $order=$this->fixture();$before=$order->getAttributes();$count=AuditLog::count();
        $result=json_decode(app(OrderResolver::class)->editContext($order,['items'=>[['product_name'=>'Draft','price_cny'=>2.15,'quantity'=>3]]]),true);
        $this->assertSame('6.45',$result['total_cny']);$this->assertSame($before,$order->fresh()->getAttributes());$this->assertSame($count,AuditLog::count());$this->assertSame('Original',$order->items()->first()->product_name);
    }
    public function test_empty_order_and_invalid_price_are_rejected():void {
        $order=$this->fixture();foreach([[],[$this->row($order->items->first(),['price_cny'=>0])],[$this->row($order->items->first(),['quantity'=>0])]] as $rows){try{$this->update($order,['items'=>$rows]);$this->fail('Expected validation');}catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}}
        $this->assertSame(1,$order->items()->count());
    }
    public function test_graphql_edit_context_and_transactional_mutation_contract():void {
        $order=$this->fixture();$this->actingAs(Auth::user(),'api');
        $response=$this->postJson('/graphql',['query'=>'query($id:ID!){order(id:$id){id edit_context}}','variables'=>['id'=>$order->id]])->assertOk();
        $this->assertArrayNotHasKey('errors',$response->json(),json_encode($response->json()));
        $context=json_decode($response->json('data.order.edit_context'),true);$this->assertTrue($context['products']);
        $this->postJson('/graphql',['query'=>'mutation($id:ID!,$input:UpdateOrderInput!){updateOrder(id:$id,input:$input){id items{id quantity} edit_context}}',
            'variables'=>['id'=>$order->id,'input'=>['expected_revision'=>$context['revision'],'items'=>[$this->row($order->items->first(),['quantity'=>2])]]]])
            ->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.updateOrder.items.0.id',(string)$order->items->first()->id)->assertJsonPath('data.updateOrder.items.0.quantity',2);
    }
    public function test_locked_rate_disables_products_and_rejects_forged_update():void {
        $order=$this->fixture();$order->forceFill(['exchange_rate'=>'4000','exchange_rate_locked_at'=>now()])->save();
        $this->assertFalse($this->context($order)['products']);
        try{$this->update($order,['items'=>[$this->row($order->items->first(),['quantity'=>2])]]);$this->fail('Expected lock guard');}catch(HttpException $e){$this->assertSame(403,$e->getStatusCode());}
        $this->assertSame(1,$order->items()->first()->quantity);
    }
    public function test_edit_retains_original_authenticated_shop_snapshot():void {
        $order=$this->fixture();$item=$order->items->first();$url='https://item.taobao.com/item.htm?id=123';
        $profile=\App\Services\Orders\ShopSourceSnapshot::fromInput(['product_url'=>$url,'seller_url'=>'https://shop42.taobao.com/','seller'=>'Original shop']);
        $item->update(['product_link'=>$url,'note'=>\App\Services\Orders\ShopSourceSnapshot::append('Original note',$profile),'seller'=>'https://shop42.taobao.com/','shop_id'=>'42']);
        $saved=$this->update($order,['items'=>[$this->row($item,['quantity'=>2,'editor_json'=>'{"reference_price":1.99}'])]]);
        $source=$saved->items->first()->shop_source;unset($source['order_edit']);$this->assertSame($profile,$source);$this->assertSame('Original note',$saved->items->first()->note);
    }
    public function test_source_sku_stock_and_moq_are_validated_and_spoofed_sku_link_is_rejected():void {
        $order=$this->fixture();$sku=['sku_id'=>'a','attributes'=>[['name'=>'Material','value'=>'Cotton']],'stock'=>2,'minimum_quantity'=>2];
        $editor=['source'=>['normalized_url'=>'https://item.taobao.com/item.htm?id=123','has_variants'=>true,'sku_extraction_complete'=>true,'skus'=>[$sku]],'sku_id'=>'a','attributes'=>$sku['attributes']];
        foreach([[1,'a'],[3,'a'],[2,'b']] as [$quantity,$urlSku]){
            try{$this->update($order,['items'=>[$this->row($order->items->first(),['product_link'=>'https://item.taobao.com/item.htm?id=123&skuId='.$urlSku,'quantity'=>$quantity,'editor_json'=>json_encode($editor)])]]);$this->fail('Expected source validation');}
            catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}
        }
        $this->assertSame(1,$order->items()->first()->quantity);
    }
    public function test_new_item_edit_contract_cannot_omit_revision_guard():void {
        $order=$this->fixture();
        try{app(OrderResolver::class)->update(null,['id'=>$order->id,'input'=>['items'=>[$this->row($order->items->first(),['quantity'=>2])]]]);$this->fail('Expected revision guard');}
        catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}
        $this->assertSame(1,$order->items()->first()->quantity);
    }
}
