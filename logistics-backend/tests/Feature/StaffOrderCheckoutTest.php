<?php
namespace Tests\Feature;

use App\GraphQL\Resolvers\StaffOrderResolver;
use App\Models\{Customer,CustomerAddress,Order,Role,User,AuditLog};
use App\Services\Orders\PurchaseCheckout;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{Auth,DB};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StaffOrderCheckoutTest extends TestCase
{
 use DatabaseTransactions;
 private Customer $customer;private CustomerAddress $address;private User $staff;
 protected function setUp():void{
  parent::setUp();$this->assertApprovedMysqlTestConnection();config(['cross_border.enabled'=>false]);
  $role=Role::create(['name'=>'Staff checkout QA '.uniqid(),'permissions'=>['orders.create','orders.read','customers.read']]);
  $this->staff=User::create(['name'=>'QA Staff','email'=>uniqid().'@example.test','password'=>bcrypt('test-only'),'status'=>'active','role_id'=>$role->id]);Auth::login($this->staff);
  $this->customer=Customer::create(['code'=>'SC'.uniqid(),'name'=>'QA Checkout','phone'=>'0900000012','status'=>'active']);
  $this->address=CustomerAddress::create(['customer_id'=>$this->customer->id,'receiver_name'=>'QA Receiver','receiver_phone'=>'0900000012','country_code'=>'VN','country_name'=>'Việt Nam','province_code'=>'1','province_name'=>'QA Province','district_code'=>'2','district_name'=>'QA District','ward_code'=>'3','ward_name'=>'QA Ward','address_line'=>'QA Address','full_address'=>'QA Address, QA Ward','is_default'=>true]);
 }
 private function input():array{return ['draft_id'=>'ADMIN-'.Str::uuid(),'cart_id'=>(string)Str::uuid(),'customer_id'=>$this->customer->id,'note'=>'QA staff note','delivery_method'=>'delivery','collection_method'=>'prepaid','customer_address_id'=>$this->address->id,'items'=>[['product_name'=>'QA Product','product_link'=>'https://item.taobao.com/item.htm?id=123&skuId=2','quantity'=>2,'price_cny'=>3.10,'source_item_id'=>'cart-a','editor_json'=>json_encode(['sku_id'=>'2','attributes'=>[['name'=>'Size','value'=>'S']]])]]];}
 private function create(array $input):array{return json_decode(app(StaffOrderResolver::class)->create(null,['input_json'=>json_encode($input)]),true);}
 private function shopInput():array{
  $input=$this->input();$editor=json_decode($input['items'][0]['editor_json'],true);
  $editor['source']=['platform'=>'Taobao','product_id'=>'123','normalized_url'=>'https://item.taobao.com/item.htm?id=123&skuId=1','minimum_quantity'=>null,'has_variants'=>true,'sku_extraction_complete'=>true,
   'shop_source'=>['platform'=>'taobao','product_id'=>'123','product_url'=>'https://item.taobao.com/item.htm?id=123&skuId=1','shop_id'=>'397216867','shop_url'=>'https://shop397216867.taobao.com/','shop_name'=>'新华线上图书店'],
   'skus'=>[['sku_id'=>'2','attributes'=>$editor['attributes'],'price_cny'=>3.10,'stock'=>200,'minimum_quantity'=>null,'quantity_price_tiers'=>[]]]];
  $input['items'][0]=[...$input['items'][0],'seller'=>'新华线上图书店','shop_id'=>'397216867','shop_name'=>'新华线上图书店','product_image'=>null,'note'=>null,'editor_json'=>json_encode($editor)];
  return $input;
 }
 public function test_display_shop_name_is_not_treated_as_url_and_exact_snapshot_survives_graphql():void{
  $input=$this->shopInput();$this->actingAs($this->staff,'api');
  $response=$this->postJson('/graphql',['query'=>'mutation($i:String!){createStaffOrder(input_json:$i)}','variables'=>['i'=>json_encode($input)]])->assertOk()->assertJsonMissingPath('errors');
  $receipt=json_decode($response->json('data.createStaffOrder'),true);$order=Order::findOrFail($receipt['order_id']);$source=\App\Services\Orders\ShopSourceSnapshot::authenticated($order->items->first()->getRawOriginal('note'));
  $this->assertSame('397216867',$source['shop_id']);$this->assertSame('新华线上图书店',$source['shop_name']);$this->assertSame('2',$source['order_edit']['sku_id']);$this->assertSame('prepaid',$order->deliveryRequest->checkout_method);
  $replay=$this->create($input);$this->assertSame($receipt['order_id'],$replay['order_id']);$this->assertTrue($replay['replayed']);
 }
 public function test_real_url_mismatch_still_rejects_and_is_client_safe_with_debug_off():void{
  config(['app.debug'=>false]);$input=$this->shopInput();$input['items'][0]['seller']='https://shop999999.taobao.com/';$count=Order::count();$this->actingAs($this->staff,'api');
  $response=$this->postJson('/graphql',['query'=>'mutation($i:String!){createStaffOrder(input_json:$i)}','variables'=>['i'=>json_encode($input)]])->assertOk();
  $response->assertJsonPath('errors.0.message','URL shop gửi kèm không khớp snapshot nguồn.')->assertJsonPath('errors.0.extensions.status',422);
  $this->assertSame($count,Order::count());$this->assertArrayNotHasKey('trace',$response->json('errors.0.extensions'));
 }
 public function test_internal_exception_is_logged_by_reference_and_never_exposes_sql_or_token():void{
  config(['app.debug'=>false]);$input=$this->input();$count=Order::count();
  \Illuminate\Support\Facades\Log::shouldReceive('error')->once()->with('staff_order.create_failed',\Mockery::on(fn($context)=>str_starts_with($context['reference'],'STAFF-') && $context['exception'] instanceof \RuntimeException));
  $this->mock(\App\Services\Orders\CrossBorderShipping::class,function($mock){$mock->shouldReceive('requestSelection')->once()->andThrow(new \RuntimeException('SQLSTATE secret-token stacktrace'));});
  $this->actingAs($this->staff,'api');$response=$this->postJson('/graphql',['query'=>'mutation($i:String!){createStaffOrder(input_json:$i)}','variables'=>['i'=>json_encode($input)]])->assertOk();
  $response->assertJsonPath('errors.0.extensions.code','STAFF_ORDER_INTERNAL');$this->assertStringStartsWith('STAFF-',$response->json('errors.0.extensions.reference'));
  $this->assertStringNotContainsString('SQLSTATE',$response->getContent());$this->assertStringNotContainsString('secret-token',$response->getContent());$this->assertSame($count,Order::count());
 }
 public function test_eligible_customer_cod_uses_shared_policy_with_shop_snapshot():void{
  config(['payment_collection.cod_checkout'=>true]);
  $tier=(new \App\Models\VipTier)->forceFill(['code'=>'SC'.uniqid(),'name'=>'QA COD tier','priority'=>(int)\App\Models\VipTier::max('priority')+1,'minimum_spend_vnd'=>0,'base_deposit_percent'=>100,'credit_limit_vnd'=>0,'deposit_policy_enabled'=>false,'is_default'=>false,'is_active'=>true,'cod_total_limit_vnd'=>5000000,'cod_shipment_limit_vnd'=>5000000]);$tier->save();
  $this->customer->update(['vip_tier_id'=>$tier->id]);DB::table('customer_collection_policies')->insert(['customer_id'=>$this->customer->id,'cod_allowed'=>true]);
  $this->assertTrue(app(PurchaseCheckout::class)->options($this->customer->id)['cod_available']);
  $input=$this->shopInput();$input['collection_method']='cod';$first=$this->create($input);$second=$this->create($input);$this->assertSame($first['order_id'],$second['order_id']);
  $order=Order::findOrFail($first['order_id']);$this->assertSame('cod',$order->deliveryRequest->checkout_method);$this->assertSame('verify_at_voucher',$order->deliveryRequest->checkout_selection['eligibility']);$this->assertNull($order->deposit_requested_at);
 }
 public function test_invalid_checkout_payloads_return_safe_errors_without_partial_writes():void{
  config(['app.debug'=>false]);$this->actingAs($this->staff,'api');$base=$this->shopInput();$cases=[];
  $bad=$base;$bad['collection_method']='later';$cases[]=$bad;
  $bad=$base;$bad['items'][0]['price_cny']=null;$cases[]=$bad;
  $bad=$base;$bad['customer_id']=Customer::max('id')+1000000;$cases[]=$bad;
  $bad=$base;$bad['items'][0]['product_link']='https://item.taobao.com/item.htm?id=123&skuId=999';$cases[]=$bad;
  $orders=Order::count();$items=\App\Models\OrderItem::count();$deliveries=\App\Models\DeliveryRequest::count();$receipts=AuditLog::where('action','staff_order_created')->count();
  foreach($cases as $input){
   $response=$this->postJson('/graphql',['query'=>'mutation($i:String!){createStaffOrder(input_json:$i)}','variables'=>['i'=>json_encode($input)]])->assertOk()->assertJsonPath('errors.0.extensions.status',422);
   $this->assertStringNotContainsString('Internal server error',$response->getContent());$this->assertArrayNotHasKey('trace',$response->json('errors.0.extensions'));
   $this->assertSame($orders,Order::count());$this->assertSame($items,\App\Models\OrderItem::count());$this->assertSame($deliveries,\App\Models\DeliveryRequest::count());$this->assertSame($receipts,AuditLog::where('action','staff_order_created')->count());
  }
 }
 public function test_real_create_snapshot_and_idempotent_replay_without_rate_lock_or_deposit():void{
  $input=$this->input();$first=$this->create($input);$second=$this->create($input);$this->assertSame($first['order_id'],$second['order_id']);$this->assertTrue($second['replayed']);
  $order=Order::findOrFail($first['order_id']);$this->assertSame('pending',$order->status);$this->assertSame($this->staff->id,$order->created_by);$this->assertSame('admin_portal',$order->creation_source);$this->assertNull($order->exchange_rate_locked_at);$this->assertNull($order->submitted_by_customer_account_id);$this->assertSame('6.20',(string)$order->product_total_cny);
  $choice=PurchaseCheckout::present($order->deliveryRequest);$this->assertSame('prepaid',$choice['collection_method']);$this->assertSame('QA Address, QA Ward',$choice['address']['full_address']);$this->assertNull($choice['confirmed_by_account_id']);$this->assertSame($this->staff->id,$choice['confirmed_by_user_id']);
  $this->assertSame(1,AuditLog::where('action','staff_order_created')->where('entity_id',$order->id)->count());$this->assertSame('cart-a',$first['items'][0]['source_item_id']);
  $this->address->update(['full_address'=>'New profile address']);$this->assertSame('QA Address, QA Ward',$order->deliveryRequest->address->full_address);
  $this->assertSame('2',\App\Services\Orders\ShopSourceSnapshot::authenticated($order->items->first()->getRawOriginal('note'))['order_edit']['sku_id']);
 }
 public function test_changed_replay_is_conflict_and_other_actor_cannot_read_receipt():void{
  $input=$this->input();$this->create($input);$input['items'][0]['quantity']=3;
  try{$this->create($input);$this->fail('Expected conflict');}catch(HttpException $e){$this->assertSame(409,$e->getStatusCode());}
  Auth::login(User::where('id','!=',$this->staff->id)->firstOrFail());
  try{app(StaffOrderResolver::class)->receipt(null,['draft_id'=>$input['draft_id']]);$this->fail('Expected permission/owner rejection');}catch(HttpException $e){$this->assertSame(403,$e->getStatusCode());}
 }
 public function test_foreign_address_and_disabled_payment_roll_back_the_entire_order():void{
  $input=$this->input();$count=Order::count();$other=Customer::create(['code'=>'OTHER'.uniqid(),'name'=>'Other QA','phone'=>'0900000022','status'=>'active']);$this->address->update(['customer_id'=>$other->id]);
  try{$this->create($input);$this->fail('Expected address rejection');}catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}$this->assertSame($count,Order::count());
  $this->address->update(['customer_id'=>$this->customer->id]);config(['payment_collection.cod_checkout'=>false,'payment_collection.cod'=>false]);$input['collection_method']='cod';
  try{$this->create($input);$this->fail('Expected COD rejection');}catch(HttpException $e){$this->assertSame(422,$e->getStatusCode());}$this->assertSame($count,Order::count());
 }
 public function test_graphql_contract_and_shared_customer_quote_match():void{
  $input=$this->input();$this->actingAs($this->staff,'api');
  $response=$this->postJson('/graphql',['query'=>'query($c:ID!,$i:String!){staffOrderCheckout(customer_id:$c,items_json:$i)}','variables'=>['c'=>$this->customer->id,'i'=>json_encode($input['items'])]])->assertOk();
  $this->assertArrayNotHasKey('errors',$response->json(),json_encode($response->json()));$data=json_decode($response->json('data.staffOrderCheckout'),true);
  $expected=app(\App\Http\Controllers\PurchaseFeeController::class)->publicQuote(new \Illuminate\Http\Request(['items'=>$input['items']]));$this->assertEquals($expected,$data['quote']);$this->assertCount(1,$data['addresses']);
  $this->postJson('/graphql',['query'=>'mutation($i:String!){createStaffOrder(input_json:$i)}','variables'=>['i'=>json_encode($input)]])->assertOk()->assertJsonMissingPath('errors');
 }
 public function test_mid_transaction_failure_preserves_no_partial_order_or_receipt():void{
  $input=$this->input();$count=Order::count();$audit=AuditLog::count();$this->mock(\App\Services\Orders\CrossBorderShipping::class,function($mock){$mock->shouldReceive('requestSelection')->once()->andThrow(new \RuntimeException('QA injected failure'));});
  try{$this->create($input);$this->fail('Expected rollback');}catch(\App\Exceptions\StaffOrderException $e){$this->assertSame('STAFF_ORDER_INTERNAL',$e->getExtensions()['code']);$this->assertNotEmpty($e->getExtensions()['reference']);$this->assertStringNotContainsString('QA injected failure',$e->getMessage());}$this->assertSame($count,Order::count());$this->assertSame($audit,AuditLog::count());
 }
 public function test_staff_pickup_requires_confirmation_and_shared_package_snapshot_is_inherited():void{
  config(['payment_collection.pickup'=>true]);$warehouse=\App\Models\VnWarehouse::create(['code'=>'SC'.uniqid(),'name'=>'QA pickup','address'=>'QA pickup address','status'=>'active']);
  $input=$this->input();unset($input['customer_address_id']);$input['delivery_method']='pickup_at_warehouse';$input['collection_method']='pickup';$input['vn_warehouse_id']=$warehouse->id;
  try{$this->create($input);$this->fail('Confirmation required');}catch(\App\Exceptions\StaffOrderException $e){$this->assertArrayHasKey('warehouse_confirmed',$e->getExtensions()['validation']);}
  $input['warehouse_confirmed']=true;$result=$this->create($input);$order=Order::findOrFail($result['order_id']);$selection=PurchaseCheckout::present($order->deliveryRequest);
  $this->assertSame('pickup',$selection['collection_method']);$this->assertSame('QA pickup address',$selection['warehouse']['address']);$this->assertNull($selection['address']);
  $cn=new \App\Models\CnPackage;$cn->setRelation('order',$order);$package=new \App\Models\VnPackage;$package->setRelation('cnPackage',$cn);$package->setRelation('receipt',(object)['vn_warehouse_id'=>$warehouse->id]);
  $inherited=PurchaseCheckout::forPackages(new \Illuminate\Database\Eloquent\Collection([$package]));$this->assertSame('pickup',$inherited['collection_method']);$this->assertSame($warehouse->id,$inherited['warehouse']['id']);
 }
 public function test_staff_services_use_real_retail_options_and_persist_the_selected_route_and_actor():void{
  config(['cross_border.enabled'=>true]);$tag=uniqid();
  $cn=DB::table('cn_warehouses')->insertGetId(['code'=>'SC'.$tag,'name'=>'QA CN','address'=>'QA CN','status'=>'active']);
  $vn=DB::table('vn_warehouses')->insertGetId(['code'=>'SC'.$tag,'name'=>'QA VN','address'=>'QA VN','status'=>'active']);
  $route=DB::table('cross_border_routes')->insertGetId(['code'=>'SC'.$tag,'name'=>'QA CN → VN','cn_warehouse_id'=>$cn,'vn_warehouse_id'=>$vn,'status'=>'active']);
  $partner=DB::table('logistics_partners')->insertGetId(['code'=>'SC'.$tag,'name'=>'QA partner','status'=>'active']);
  foreach(['normal','fast'] as $kind){
   $service=DB::table('cross_border_services')->insertGetId(['code'=>'SC-'.$kind.'-'.$tag,'name'=>'QA '.$kind,'is_active'=>true,'eta_min_days'=>2,'eta_max_days'=>8]);
   DB::table('partner_service_offerings')->insert(['partner_id'=>$partner,'route_id'=>$route,'service_id'=>$service,'is_active'=>true]);
   \App\Models\ShippingRate::create(['name'=>'QA retail '.$kind,'status'=>'active','cross_border_service_id'=>$service,'cross_border_route_id'=>$route,'effective_from'=>now()->subDay()->toDateString(),'valid_from'=>now()->subDay()->toDateString(),'valid_to'=>now()->addDay()->toDateString()]);
   $this->assertTrue(collect(app(\App\Services\Orders\CrossBorderShipping::class)->customerOptions())->contains(fn($option)=>(int)$option['id']===$service && (int)$option['route_id']===$route));
   $result=$this->create([...$this->input(),'cross_border_service_id'=>$service,'cross_border_route_id'=>$route]);$order=Order::findOrFail($result['order_id']);
   $present=app(\App\Services\Orders\CrossBorderShipping::class)->present($order,true);$this->assertSame($service,$order->crossBorderSelection->service_id);$this->assertSame($route,$present['route_id']);$this->assertSame($this->staff->id,$order->crossBorderSelection->confirmed_by);$this->assertSame('pending',$order->status);
  }
 }
 public function test_customer_portal_reads_staff_order_and_saved_checkout_without_reentry():void{
  $result=$this->create($this->input());
  $account=\App\Models\CustomerAccount::create(['customer_id'=>$this->customer->id,'email'=>uniqid().'@example.test','password'=>bcrypt('QA-only'),'status'=>'active','email_verified_at'=>now()]);
  $this->actingAs($account,'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$account->password)]);
  $response=$this->getJson('/customer-portal/orders/'.$result['order_id'])->assertOk();
  $response->assertJsonPath('order.creation_source','admin_portal')->assertJsonPath('order.checkout.collection_method','prepaid')->assertJsonPath('order.checkout.address.full_address','QA Address, QA Ward');
 }

 public function test_staff_can_record_consent_for_a_selected_product_during_creation(): void
 {
     $this->seed(\Database\Seeders\ConsignmentVasQaSeeder::class);
     $serviceId = DB::table('fee_services')->where('code', 'SHOCK_PROTECTION')->value('id');
     DB::table('fee_services')->where('id', $serviceId)->update(['is_active' => true]);
     $card = \App\Models\FeeRateCard::where('service_id', $serviceId)->where('status', 'draft')->firstOrFail();
     $card->update(['status' => 'published', 'effective_from' => now()->subDay()]);
     $input = $this->input();
     $input['items'][] = [...$input['items'][0], 'product_name' => 'QA Product B', 'source_item_id' => 'cart-b'];
     $input['services'] = [['service_id' => $serviceId, 'rate_card_id' => $card->id, 'scope' => 'items',
         'item_positions' => [1], 'item_ids' => [], 'consent_evidence' => 'QA khách xác nhận chỉ bọc chống sốc sản phẩm B.']];

     $this->actingAs($this->staff, 'api');
     $mutation = ['query' => 'mutation($i:String!){createStaffOrder(input_json:$i)}', 'variables' => ['i' => json_encode($input)]];
     $response = $this->postJson('/graphql', $mutation)->assertOk();
     $this->assertNull($response->json('errors.0.message'), $response->json('errors.0.message') ?? '');
     $receipt = json_decode($response->json('data.createStaffOrder'), true);
     $order = Order::findOrFail($receipt['order_id']);
     $request = \App\Models\OrderServiceRequest::where('order_id', $order->id)->sole();
     $this->assertSame([$order->items()->where('product_name', 'QA Product B')->sole()->id], $request->item_ids);
     $this->assertSame($this->staff->id, $request->requested_by);
     $this->assertSame($input['services'][0]['consent_evidence'], $request->consent_evidence);
     $this->assertTrue(json_decode($this->postJson('/graphql', $mutation)->assertOk()->json('data.createStaffOrder'), true)['replayed']);
     $this->assertSame(1, \App\Models\OrderServiceRequest::where('order_id', $order->id)->count());

     $this->expectException(HttpException::class);
     $this->expectExceptionMessage('Bạn không có quyền');
     app(\App\Services\Fees\ValueAddedService::class)->request($order->id, [
         ...$input['services'][0], 'item_ids' => $request->item_ids,
     ], null, $this->staff->id);
 }
}
