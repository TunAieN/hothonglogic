<?php

namespace Tests\Feature;

use App\Models\{Customer,Order,OrderTracking,Role,User};
use App\Services\Lookups\OperationsLookup;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{Auth,DB};
use Tests\TestCase;

class OperationsLookupTest extends TestCase
{
    use DatabaseTransactions;
    private User $staff;
    private Customer $customer;
    private Order $order;
    private string $code;
    protected function setUp():void
    {
        parent::setUp();$this->assertApprovedMysqlTestConnection();
        $role=Role::create(['name'=>'Lookup QA '.uniqid(),'permissions'=>['all']]);
        $this->staff=User::create(['name'=>'Lookup QA','email'=>uniqid().'@example.test','password'=>bcrypt('QA-only'),'status'=>'active','role_id'=>$role->id]);$this->staff->load('role');Auth::login($this->staff);
        $this->code='LOOKUP-'.uniqid();
        $this->customer=Customer::create(['code'=>'C'.$this->code,'name'=>'Khách tra cứu QA','phone'=>'+84900000001','email'=>'lookup-qa@example.test','status'=>'active']);
        $this->order=Order::create(['order_code'=>$this->code,'customer_id'=>$this->customer->id,'created_by'=>$this->staff->id,'status'=>'pending','total_amount'=>10,'product_total_cny'=>10,'product_total_vnd'=>40060]);
        OrderTracking::create(['order_id'=>$this->order->id,'tracking_number'=>$this->code,'carrier'=>'QA carrier','status'=>'declared']);
    }
    private function search(string $term,array $args=[]):array{return app(OperationsLookup::class)->search($this->staff,['term'=>$term,...$args]);}
    private function group(array $result,string $kind):array{return collect($result['groups'])->firstWhere('key',$kind);}
    private function permissions(array $permissions):void{$this->staff->role->update(['permissions'=>$permissions]);$this->staff->unsetRelation('role');$this->staff->load('role');}
    private function graph():array
    {
        $m='App\\Models\\';$tag=uniqid();
        $cn=($m.'CnWarehouse')::create(['code'=>'L'.$tag,'name'=>'QA CN','address'=>'QA CN','status'=>'active']);$vn=($m.'VnWarehouse')::create(['code'=>'L'.$tag,'name'=>'QA VN','address'=>'QA VN','status'=>'active']);
        $tracking=OrderTracking::where('order_id',$this->order->id)->firstOrFail();
        $item=($m.'OrderItem')::create(['order_id'=>$this->order->id,'product_name'=>'Sản phẩm QA tra cứu','quantity'=>2,'price_cny'=>5]);
        ($m.'OrderTrackingItem')::create(['order_tracking_id'=>$tracking->id,'order_item_id'=>$item->id,'quantity'=>2]);
        $purchase=($m.'TaobaoPurchaseOrder')::create(['order_id'=>$this->order->id,'platform'=>'Taobao','external_order_code'=>'BUY-'.$this->code,'status'=>'recorded','created_by'=>$this->staff->id]);
        ($m.'TaobaoPurchaseOrderItem')::create(['taobao_purchase_order_id'=>$purchase->id,'order_item_id'=>$item->id,'quantity'=>2]);$purchase->trackings()->attach($tracking->id);
        $package=($m.'CnPackage')::create(['warehouse_id'=>$cn->id,'order_id'=>$this->order->id,'order_tracking_id'=>$tracking->id,'tracking_number'=>$tracking->tracking_number,'status'=>'matched','created_by'=>$this->staff->id,'received_at'=>now()]);
        ($m.'CnPackageItem')::create(['cn_package_id'=>$package->id,'order_item_id'=>$item->id,'quantity'=>2]);
        $batch=($m.'CnBatch')::create(['batch_code'=>'BATCH-'.$this->code,'warehouse_id'=>$cn->id,'destination_warehouse_id'=>$vn->id,'status'=>'arrived_vn','total_packages'=>1,'shipping_type'=>'road','departed_at'=>now()->subDay(),'arrived_at'=>now()]);$batch->packages()->attach($package->id);
        $receipt=($m.'VnBatchReceipt')::create(['cn_batch_id'=>$batch->id,'vn_warehouse_id'=>$vn->id,'batch_code'=>$batch->batch_code,'status'=>'confirmed','received_at'=>now(),'confirmed_at'=>now()]);
        $vp=($m.'VnPackage')::create(['cn_batch_id'=>$batch->id,'vn_batch_receipt_id'=>$receipt->id,'cn_package_id'=>$package->id,'tracking_number_snapshot'=>$tracking->tracking_number,'actual_weight'=>1,'inspection_status'=>'inspected','delivery_status'=>'ready_for_delivery','received_at'=>now()]);
        $voucher=($m.'PaymentVoucher')::create(['voucher_code'=>'PAY-'.$this->code,'voucher_type'=>'deposit','order_id'=>$this->order->id,'customer_id'=>$this->customer->id,'subtotal'=>100000,'total_amount'=>100000,'paid_amount'=>100000,'status'=>'paid','created_by'=>$this->staff->id,'bank_account_number_snapshot'=>'PRIVATE-BANK-ACCOUNT']);
        ($m.'PaymentVoucherPackage')::create(['payment_voucher_id'=>$voucher->id,'vn_package_id'=>$vp->id,'order_id'=>$this->order->id,'actual_weight'=>1,'unit_price'=>1]);$vp->update(['payment_voucher_id'=>$voucher->id]);
        $transaction=($m.'PaymentTransaction')::create(['transaction_code'=>'TX-'.$this->code,'payment_voucher_id'=>$voucher->id,'amount'=>100000,'payment_method'=>'bank_transfer','provider'=>'sepay','provider_transaction_id'=>'PROVIDER-'.$this->code,'bank_name'=>'PRIVATE-BANK-NAME','bank_transaction_code'=>'BANK-'.$this->code,'received_at'=>now(),'status'=>'confirmed']);
        $intent=($m.'CustomerPaymentIntent')::create(['customer_id'=>$this->customer->id,'payment_voucher_id'=>$voucher->id,'payment_transaction_id'=>$transaction->id,'type'=>'voucher','expires_at'=>now()->addDay(),'completed_at'=>now(),'provider'=>'sepay','reference'=>'REF-'.$this->code,'amount_vnd'=>100000,'idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),'status'=>'completed']);
        $event=($m.'SepayWebhookEvent')::create(['provider_transaction_id'=>'PROVIDER-'.$this->code,'payment_intent_id'=>$intent->id,'payload'=>['secret'=>'PRIVATE-PAYLOAD'],'payload_hash'=>hash('sha256',$this->code),'transfer_type'=>'in','reference'=>'REF-'.$this->code,'amount_vnd'=>100000,'status'=>'processed','account_number'=>'PRIVATE-ACCOUNT','occurred_at'=>now()]);
        $task=($m.'ShippingTask')::create(['task_code'=>'TASK-'.$this->code,'scheduled_delivery_date'=>now()->addDay(),'delivery_staff_id'=>$this->staff->id,'vn_warehouse_id'=>$vn->id,'carrier_code'=>'ghn','carrier_name'=>'GHN','delivery_method'=>'door_delivery','status'=>'created','created_by'=>$this->staff->id]);$task->orders()->attach($this->order->id,['package_count'=>1,'total_weight'=>1,'total_value'=>100000]);
        $delivery=($m.'DeliveryRequest')::create(['order_id'=>$this->order->id,'customer_id'=>$this->customer->id,'shipping_task_id'=>$task->id,'delivery_method'=>'delivery','status'=>'ready_to_ship']);
        $shipment=($m.'Shipment')::create(['delivery_request_id'=>$delivery->id,'carrier_code'=>'ghn','carrier_order_id'=>'GHN-'.$this->code,'tracking_number'=>'GHN-'.$this->code,'status'=>'created']);
        $slip=($m.'ExportSlip')::create(['export_code'=>'EXPORT-'.$this->code,'scheduled_delivery_date'=>now()->addDay(),'shipping_task_id'=>$task->id,'customer_id'=>$this->customer->id,'created_by'=>$this->staff->id,'status'=>'draft']);($m.'ExportItem')::create(['export_id'=>$slip->id,'vn_package_id'=>$vp->id]);
        $case=($m.'SupportCase')::create(['code'=>'CASE-'.substr($tag,-12),'type'=>'support','category'=>'tracking','customer_id'=>$this->customer->id,'order_id'=>$this->order->id,'cn_package_id'=>$package->id,'title'=>'QA hỗ trợ vận đơn','description'=>'QA existing relation','status'=>'open','idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),'request_hash'=>hash('sha256',$tag),'created_by'=>$this->staff->id]);
        return compact('cn','vn','tracking','purchase','package','batch','vp','voucher','transaction','event','task','shipment','slip','case');
    }
    public function test_catalog_projection_matches_installed_qa_schema():void
    {
        foreach(\App\Services\Lookups\LookupCatalog::all() as $key=>$spec){$table=(new $spec[2])->getTable();$columns=\Illuminate\Support\Facades\Schema::getColumnListing($table);$this->assertEmpty(array_diff(\App\Services\Lookups\LookupCatalog::columns($key),$columns),$key.' columns missing: '.implode(',',array_diff(\App\Services\Lookups\LookupCatalog::columns($key),$columns)));}
    }
    public function test_blank_search_loads_capabilities_without_business_queries():void
    {
        DB::enableQueryLog();DB::flushQueryLog();$result=$this->search('');$this->assertFalse($result['searched']);$this->assertCount(14,$result['groups']);$this->assertCount(0,DB::getQueryLog());DB::disableQueryLog();
    }
    public function test_http_empty_string_normalization_still_loads_metadata():void
    {
        $this->actingAs($this->staff,'api');
        $this->postJson('/graphql',['query'=>'query($term:String){operationsLookup(term:$term){searched groups{key status total items{key}}}}','variables'=>['term'=>'']])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.operationsLookup.searched',false)->assertJsonCount(14,'data.operationsLookup.groups')->assertJsonPath('data.operationsLookup.groups.0.status','idle')->assertJsonPath('data.operationsLookup.groups.0.total',null);
    }
    public function test_exact_duplicate_codes_and_actual_related_records_survive_graphql():void
    {
        $this->actingAs($this->staff,'api');$response=$this->postJson('/graphql',['query'=>'query($q:String!){operationsLookup(term:$q){groups{key status reference total items{key code match fields{label value} links{kind code route}}}}}','variables'=>['q'=>$this->code]])->assertOk()->assertJsonMissingPath('errors');
        $result=$response->json('data.operationsLookup');$this->assertEmpty(array_filter($result['groups'],fn($g)=>$g['status']==='error'),json_encode($result));
        $order=$this->group($result,'orders')['items'][0];$tracking=$this->group($result,'cn_tracking')['items'][0];$this->assertSame('exact',$order['match']);$this->assertSame('exact',$tracking['match']);$this->assertNotSame($order['key'],$tracking['key']);
        $this->assertContains('/orders/show/'.$this->order->id,array_column($tracking['links'],'route'));$this->assertSame(1,$this->group($result,'customers')['total']);
    }
    public function test_restricted_staff_never_queries_or_receives_customer_or_finance_data():void
    {
        $this->permissions(['orders.read']);DB::enableQueryLog();DB::flushQueryLog();$result=$this->search($this->code);$queries=DB::getQueryLog();DB::disableQueryLog();
        $this->assertSame(['orders','purchases','cn_tracking'],array_column($result['groups'],'key'));$json=json_encode($result);$this->assertStringNotContainsString('lookup-qa@example.test',$json);$this->assertStringNotContainsString('40060',$json);$this->assertStringNotContainsString('Tiền hàng',$json);
        foreach($queries as $query)$this->assertDoesNotMatchRegularExpression('/`(?:customers|payment_vouchers|payment_transactions|sepay_webhook_events)`/',$query['query']);
    }
    public function test_literal_wildcards_do_not_turn_into_unbounded_search_and_paging_is_stable():void
    {
        $this->permissions(['orders.read']);$this->assertSame(0,$this->group($this->search('%_'),'orders')['total']);
        Order::create(['order_code'=>$this->code.'-SECOND','customer_id'=>$this->customer->id,'created_by'=>$this->staff->id,'status'=>'pending','total_amount'=>1]);
        $a=$this->group($this->search($this->code,['group'=>'orders','first'=>1]),'orders');$b=$this->group($this->search($this->code,['group'=>'orders','first'=>1,'page'=>2]),'orders');
        $this->assertSame(2,$a['total']);$this->assertTrue($a['has_more']);$this->assertFalse($b['has_more']);$this->assertNotSame($a['items'][0]['key'],$b['items'][0]['key']);$this->assertSame('exact',$a['items'][0]['match']);
    }
    public function test_full_persisted_tracking_chain_finance_and_shipping_have_no_hidden_payload_or_n_plus_one():void
    {
        $graph=$this->graph();\Illuminate\Support\Facades\Http::preventStrayRequests();
        DB::enableQueryLog();DB::flushQueryLog();$started=hrtime(true);$result=$this->search($this->code);$elapsed=(hrtime(true)-$started)/1e6;$queries=DB::getQueryLog();DB::disableQueryLog();
        $this->assertEmpty(array_filter($result['groups'],fn($g)=>$g['status']==='error'),json_encode($result));
        foreach(['customers','orders','purchases','cn_tracking','vn_tracking','cn_packages','vn_packages','batches','vouchers','transactions','sepay','tasks','slips','support'] as $kind)$this->assertGreaterThanOrEqual(1,$this->group($result,$kind)['total'],$kind);
        $json=json_encode($result);$this->assertStringNotContainsString('PRIVATE-',$json);$this->assertStringNotContainsString('raw_response',$json);$this->assertStringNotContainsString('payload_hash',$json);
        $this->assertContains('Sản phẩm QA tra cứu',array_column($this->group($result,'cn_tracking')['items'][0]['fields'],'value'));
        foreach(['GHN-'.$this->code,$graph['batch']->batch_code,$graph['voucher']->voucher_code,$graph['transaction']->transaction_code,$graph['case']->code] as $term){$search=$this->search($term);$this->assertEmpty(array_filter($search['groups'],fn($g)=>$g['status']==='error'),$term.' '.json_encode($search));$this->assertSame(1,$this->group($search,'orders')['total']);}
        \Illuminate\Support\Facades\Http::assertNothingSent();
        file_put_contents(base_path('../artifacts/operations-lookups-20261213/qa-performance.json'),json_encode(['database'=>'QA3311','lookup_calls'=>1,'query_count'=>count($queries),'sql_ms'=>array_sum(array_column($queries,'time')),'end_to_end_ms'=>$elapsed],JSON_PRETTY_PRINT));
    }
    public function test_warehouse_only_permissions_do_not_follow_hidden_order_or_customer_codes():void
    {
        $graph=$this->graph();$this->permissions(['cn_packages.read']);$result=$this->search($this->code);$this->assertSame(['cn_packages'],array_column($result['groups'],'key'));$row=$this->group($result,'cn_packages')['items'][0];$this->assertEmpty($row['links']);$this->assertStringNotContainsString('lookup-qa@example.test',json_encode($row));
        $this->assertSame(0,$this->group($this->search($this->customer->code),'cn_packages')['total']);
    }
    public function test_batch_scope_and_support_types_are_applied_before_search_and_related_edges():void
    {
        $graph=$this->graph();$this->permissions(['cn_batches.read','orders.read','cn_packages.read','support_cases.read','support_cases.cn_warehouse.read']);
        config(['cn_warehouse.batch_warehouse_assignments'=>[$this->staff->id=>[]]]);
        $result=$this->search($graph['batch']->batch_code);$this->assertSame(0,$this->group($result,'batches')['total']);$this->assertSame(0,$this->group($result,'orders')['total']);$this->assertSame(0,$this->group($this->search($graph['case']->code),'support')['total']);
    }
    public function test_finance_only_can_follow_voucher_transactions_without_order_or_customer_access():void
    {
        $graph=$this->graph();$this->permissions(['payments.read','payment_vouchers.read']);DB::enableQueryLog();DB::flushQueryLog();
        $result=$this->search($graph['voucher']->voucher_code);$queries=DB::getQueryLog();DB::disableQueryLog();
        $this->assertSame(['vouchers','transactions','sepay'],array_column($result['groups'],'key'));$this->assertSame(1,$this->group($result,'transactions')['total']);$this->assertSame(1,$this->group($result,'sepay')['total']);
        $json=json_encode($result);$this->assertStringNotContainsString('PRIVATE-',$json);$this->assertStringNotContainsString('lookup-qa@example.test',$json);$this->assertStringNotContainsString('/orders/',$json);
        foreach($queries as $query)$this->assertDoesNotMatchRegularExpression('/`(?:orders|customers)`/',$query['query']);
    }
    public function test_partner_role_cannot_use_all_to_escape_native_batch_scope():void
    {
        $graph=$this->graph();$role=Role::updateOrCreate(['key'=>'china_warehouse_partner'],['name'=>'QA native partner lookup','permissions'=>['all','cn_batches.read','orders.read','payments.read']]);$this->staff->update(['role_id'=>$role->id]);$this->staff->unsetRelation('role');$this->staff->load('role');
        DB::enableQueryLog();DB::flushQueryLog();$result=$this->search($graph['batch']->batch_code);$queries=DB::getQueryLog();DB::disableQueryLog();
        $this->assertSame(['batches'],array_column($result['groups'],'key'));$this->assertSame('ready',$result['groups'][0]['status']);$this->assertSame(0,$result['groups'][0]['total']);
        foreach($queries as $query)$this->assertDoesNotMatchRegularExpression('/`(?:orders|customers|payment_vouchers|payment_transactions)`/',$query['query']);
    }
    public function test_phone_normalization_is_exact_and_unrelated_rows_are_not_fabricated():void
    {
        $result=$this->search('+84 900 000 001');$this->assertSame('exact',$this->group($result,'customers')['items'][0]['match']);
        $none=$this->search('NO-RECORD-'.uniqid());foreach($none['groups'] as $g){$this->assertSame('ready',$g['status']);$this->assertSame(0,$g['total']);}
    }
    public function test_query_count_does_not_grow_per_task_row_and_lazy_loading_is_forbidden():void
    {
        $graph=$this->graph();for($i=0;$i<8;$i++){$task=\App\Models\ShippingTask::create(['task_code'=>'TASK-'.$this->code.'-'.$i,'carrier_code'=>'ghn','carrier_name'=>'GHN','delivery_method'=>'door_delivery','scheduled_delivery_date'=>now()->addDay(),'vn_warehouse_id'=>$graph['vn']->id,'delivery_staff_id'=>$this->staff->id,'created_by'=>$this->staff->id,'status'=>'created']);$task->orders()->attach($this->order->id,['package_count'=>1,'total_weight'=>1,'total_value'=>100000]);}
        \Illuminate\Database\Eloquent\Model::preventLazyLoading(true);
        try{DB::enableQueryLog();DB::flushQueryLog();$one=$this->search($this->code,['group'=>'tasks','first'=>1]);$a=count(DB::getQueryLog());DB::flushQueryLog();$many=$this->search($this->code,['group'=>'tasks','first'=>20]);$b=count(DB::getQueryLog());
          $this->assertSame('ready',$many['groups'][0]['status']);$this->assertCount(9,$many['groups'][0]['items']);$this->assertLessThanOrEqual($a+4,$b);
          file_put_contents(base_path('../artifacts/operations-lookups-20261213/qa-query-growth.json'),json_encode(['one_result_queries'=>$a,'nine_result_queries'=>$b],JSON_PRETTY_PRINT));
        }finally{DB::disableQueryLog();\Illuminate\Database\Eloquent\Model::preventLazyLoading(false);}
    }
    public function test_query_limits_and_permission_failures_are_safe_graphql_errors():void
    {
        $this->actingAs($this->staff,'api');config(['app.debug'=>false]);
        foreach([['term'=>str_repeat('x',121)],['term'=>'a'],['term'=>$this->code,'first'=>21],['term'=>$this->code,'page'=>1001]] as $variables){$response=$this->postJson('/graphql',['query'=>'query($term:String!,$first:Int,$page:Int){operationsLookup(term:$term,first:$first,page:$page){searched}}','variables'=>$variables])->assertOk();$this->assertNotEmpty($response->json('errors'));$this->assertStringNotContainsString('Internal server error',$response->getContent());}
        $this->permissions([]);$response=$this->postJson('/graphql',['query'=>'{operationsLookup{searched}}'])->assertOk();$this->assertStringContainsString('quyền',$response->json('errors.0.message'));
    }
    public function test_sepay_deep_link_filter_is_exact_and_keeps_existing_financial_permission():void
    {
        $graph=$this->graph();$this->actingAs($this->staff,'api');
        $query='query($id:ID!){operationsLookupEvent(id:$id){id provider_transaction_id}}';
        $this->postJson('/graphql',['query'=>$query,'variables'=>['id'=>$graph['event']->id]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.operationsLookupEvent.id',(string)$graph['event']->id);
        $this->permissions(['orders.read']);$response=$this->postJson('/graphql',['query'=>$query,'variables'=>['id'=>$graph['event']->id]])->assertOk();$this->assertNotEmpty($response->json('errors'));
    }
    public function test_bulk_voucher_shipment_follows_package_order_rows_without_warehouse_permissions():void
    {
        $graph=$this->graph();$other=Order::create(['order_code'=>$this->code.'-BULK','customer_id'=>$this->customer->id,'created_by'=>$this->staff->id,'status'=>'pending','total_amount'=>1]);
        $graph['voucher']->update(['order_id'=>null,'voucher_type'=>'settlement']);
        $secondPackage=$graph['vp']->replicate();$secondPackage->tracking_number_snapshot.='-SECOND';$secondPackage->save();
        \App\Models\PaymentVoucherPackage::create(['payment_voucher_id'=>$graph['voucher']->id,'vn_package_id'=>$secondPackage->id,'order_id'=>$other->id,'unit_price'=>1]);
        $delivery=$graph['shipment']->deliveryRequest;$delivery->update(['order_id'=>null,'shipping_task_id'=>null,'payment_voucher_id'=>$graph['voucher']->id]);
        $this->permissions(['orders.read','shipping_tasks.read','payment_vouchers.read','payments.read']);
        foreach([$graph['shipment']->tracking_number,$graph['voucher']->voucher_code,$graph['transaction']->transaction_code] as $term){
            $result=$this->search($term);$this->assertEmpty(array_filter($result['groups'],fn($g)=>$g['status']==='error'));$this->assertSame(2,$this->group($result,'orders')['total']);
        }
        $row=$this->group($this->search($graph['shipment']->tracking_number),'vn_tracking')['items'][0];$this->assertSame('/payment-vouchers/'.$graph['voucher']->id,$row['route']);
        // An explicitly assigned order must not pull in every other order on its task.
        $delivery->update(['order_id'=>$this->order->id,'payment_voucher_id'=>null,'shipping_task_id'=>$graph['task']->id]);$graph['task']->orders()->attach($other->id,['package_count'=>1,'total_weight'=>1,'total_value'=>1]);
        $this->assertSame(1,$this->group($this->search($graph['shipment']->tracking_number),'orders')['total']);
    }
    public function test_relation_permission_state_and_bounded_preview_links_are_explicit():void
    {
        $this->graph();$this->permissions(['cn_packages.read']);$row=$this->group($this->search($this->code),'cn_packages')['items'][0];$this->assertSame('restricted',$row['relation_state']);
        $this->permissions(['all']);for($i=0;$i<10;$i++)OrderTracking::create(['order_id'=>$this->order->id,'tracking_number'=>'EXTRA-'.$this->code.'-'.$i,'carrier'=>'QA','status'=>'declared']);
        $row=$this->group($this->search($this->code,['group'=>'orders']),'orders')['items'][0];$this->assertTrue($row['links_truncated']);$this->assertCount(8,array_filter($row['links'],fn($link)=>$link['kind']==='cn_tracking'));
    }
    public function test_internal_group_error_is_not_reported_as_empty_success_or_raw_exception():void
    {
        $this->permissions(['customers.read']);$fail=true;
        DB::listen(function($query)use(&$fail){if($fail && str_contains($query->sql,'from `customers`'))throw new \RuntimeException('SQLSTATE PRIVATE-PAYLOAD token');});
        \Illuminate\Support\Facades\Log::shouldReceive('error')->once()->with('operations_lookup.group_failed',\Mockery::on(fn($context)=>str_starts_with($context['reference'],'LOOKUP-')&&!str_contains(json_encode($context),'PRIVATE-PAYLOAD')&&!isset($context['term'])));
        try{$result=$this->search('PRIVATE-TERM');$group=$result['groups'][0];$this->assertSame('error',$group['status']);$this->assertNull($group['total']);$this->assertStringStartsWith('LOOKUP-',$group['reference']);$this->assertStringNotContainsString('SQLSTATE',json_encode($result));}finally{$fail=false;}
    }
}
