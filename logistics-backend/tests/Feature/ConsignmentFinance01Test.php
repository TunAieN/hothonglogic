<?php

namespace Tests\Feature;

use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Models\Role;
use App\Models\User;
use App\Services\Fees\ValueAddedService;
use App\Services\Orders\ConsignmentIntake;
use App\Services\Orders\ConsignmentReadiness;
use App\Services\Warehouses\China\ConsignmentReceiving;
use Database\Seeders\ConsignmentVasQaSeeder;
use Database\Seeders\CrossBorderFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ConsignmentFinance01Test extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;

    private CustomerAccount $account;

    private User $actor;

    private int $cn;

    private int $route;

    private int $service;

    private \App\Models\CustomerAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        config(['cross_border.enabled' => true]);
        DB::table('cn_warehouses')->updateOrInsert(['code' => 'QC'], ['name' => 'Quang Chau', 'address' => 'Guangzhou', 'status' => 'active']);
        DB::table('vn_warehouses')->updateOrInsert(['code' => 'VN'], ['name' => 'Hà Nội', 'address' => 'Hà Nội', 'status' => 'active']);
        $this->seed(CrossBorderFoundationSeeder::class);
        $this->seed(ConsignmentVasQaSeeder::class);
        $this->cn = (int) DB::table('cn_warehouses')->where('code', 'QC')->value('id');
        $this->route = (int) DB::table('cross_border_routes')->where('code', 'QC-HN-01')->value('id');
        $this->service = (int) DB::table('cross_border_services')->where('code', 'normal')->value('id');
        DB::table('shipping_rates')->where('cross_border_route_id', $this->route)->update(['status' => 'active']);
        DB::table('cn_warehouses')->where('id', $this->cn)->update(['consignment_enabled' => true,
            'consignment_address' => json_encode(['recipient' => 'QA warehouse', 'phone' => 'QA-NOT-LIVE', 'address_zh' => 'QA fixture only'], JSON_THROW_ON_ERROR)]);
        $this->customer = Customer::create(['code' => 'KG-'.Str::random(12), 'name' => 'Consignment QA', 'phone' => '0900000000', 'status' => 'active']);
        $this->account = CustomerAccount::create(['customer_id' => $this->customer->id, 'email' => Str::uuid().'@consignment.test', 'password' => 'test-password-123', 'status' => 'active', 'email_verified_at' => now()]);
        $this->address = \App\Models\CustomerAddress::create(['customer_id' => $this->customer->id, 'label' => 'QA',
            'receiver_name' => 'QA recipient', 'receiver_phone' => '0900000000', 'country_code' => 'VN', 'country_name' => 'Việt Nam',
            'province_code' => '201', 'province_name' => 'Hà Nội', 'district_code' => '1482', 'district_name' => 'Quận QA',
            'ward_code' => '13001', 'ward_name' => 'Phường QA', 'address_line' => 'QA fixture', 'full_address' => 'QA fixture, Hà Nội', 'is_default' => true]);
        $role = Role::create(['name' => 'Consignment QA', 'permissions' => ['orders.read', 'orders.update', 'cn_packages.update']]);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
    }


    public static function packingConfigurations(): array
    {
        return ['none'=>[[]],'shock'=>[['SHOCK_PROTECTION']],'wood'=>[['WOOD_PACKING']],'both'=>[['SHOCK_PROTECTION','WOOD_PACKING']]];
    }
    private function fin01Offers(): \Illuminate\Support\Collection
    {
        $rates=json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/vas-base-increment-proposals.json'),true,flags:JSON_THROW_ON_ERROR);
        foreach (['SHOCK_PROTECTION'=>['SHOCK_PROTECTION_KG'],'WOOD_PACKING'=>['WOOD_PACKING_KG','WOOD_PACKING_M3']] as $code=>$methods) {
            $id=DB::table('fee_services')->where('code',$code)->value('id');
            DB::table('fee_services')->where('id',$id)->update(['is_active'=>true]);
            FeeRateCard::where('service_id',$id)->where('status','published')->update(['status'=>'retired']);
            $version=(int)FeeRateCard::where('service_id',$id)->max('version');
            foreach($methods as $method){
                FeeRateCard::create(['service_id'=>$id,'name'=>'FIN01 QA '.$method,'version'=>++$version,
                    'status'=>'published','calculation_method'=>'quantity_rules','approved_at'=>now()->subHour(),'effective_from'=>now()->subDay(),
                    'quantity_rules'=>json_encode(array_replace($rates[$method],['measurement_basis'=>'initial']),JSON_THROW_ON_ERROR)]);
            }
        }
        return collect(\App\Services\Orders\ValueAddedCatalogue::enrollmentOffers(app(ValueAddedService::class)->catalogue()))->keyBy('code');
    }

    private function fin01Fixture(array $codes, bool $held, bool $finish = true): array
    {
        config(['consignment.enabled'=>true,'business.financial_writes_enabled'=>true]);
        $this->actor->role->update(['permissions'=>['all']]);
        $offers=$this->fin01Offers();
        $input=$this->input();
        $input['terms_version']=\App\Services\Orders\ValueAddedCatalogue::ENROLLMENT_TERMS;
        $input['services']=array_map(fn($code)=>['service_id'=>$offers[$code]['service_id'],'rate_card_id'=>$offers[$code]['rate_card_id'],
            'offer_fingerprint'=>$offers[$code]['offer_fingerprint'],'scope'=>'order','item_ids'=>[],
            'consent_evidence'=>'QA chấp thuận đúng biểu phí và phương pháp tính.'],$codes);
        $order=app(ConsignmentIntake::class)->create($this->customer->id,$this->account->id,$input);
        $tracking=$order->orderTrackings()->sole();
        $package=$this->package($order,array_fill_keys($order->items()->pluck('id')->all(),5));
        $package->update(['order_tracking_id'=>$tracking->id,'tracking_number'=>$tracking->tracking_number,
            'weight'=>5,'actual_length'=>5,'actual_width'=>5,'actual_height'=>5]);
        $this->verify($package);
        if ($held) {
            $d=$order->consignmentDetail;
            $d->update(['warehouse_snapshot'=>[...$d->warehouse_snapshot,'finance_hold'=>true,
                'instructions'=>\App\Services\Orders\ConsignmentPilot::LEGACY_HOLD_INSTRUCTIONS]]);
            $created=\App\Models\AuditLog::where('entity_type','Order')->where('entity_id',$order->id)->where('action','consignment_created')->sole();
            $created->update(['after_data'=>[...$created->after_data,'finance_hold'=>true]]);
            config(['consignment.pilot.enabled'=>true,'consignment.pilot.staff_id'=>$this->actor->id,
                'consignment.pilot.customer_id'=>$this->customer->id,'consignment.pilot.cn_warehouse_id'=>$this->cn]);
            \App\Models\AuditLog::create(['action'=>\App\Services\Orders\ConsignmentPilot::WAREHOUSE_WORK_APPROVED,
                'entity_type'=>'CnPackage','entity_id'=>$package->id,'created_at'=>now(),
                'after_data'=>['order_id'=>$order->id,'warehouse_id'=>$this->cn,'actor_id'=>$this->actor->id,
                    'warehouse_work_only'=>true,'approval_reference'=>'Test scoped physical warehouse work']]);
        }
        $receiving=app(ConsignmentReceiving::class);
        $engine=app(ValueAddedService::class);
        foreach ($codes as $code) {
            $request=OrderServiceRequest::where('order_id',$order->id)->where('price_snapshot->code',$code)->sole();
            $task=$request->tasks()->sole();
            $proof=['quantity'=>1,'evidence'=>['qa-only-package-photo'],'note'=>'Đã thực hiện tại kho QA.'];
            if (!$finish && $code==='SHOCK_PROTECTION') continue;
            $result=$held?$engine->recordHeldWarehouseWork($task->id,$this->actor->id,$proof):$engine->complete($task->id,$this->actor->id,$proof);
            $this->assertSame('completed',$result->status);
            if ($finish && $code==='WOOD_PACKING') {
                $receiving->measure($package->id,$this->actor->id,['idempotency_key'=>(string) Str::uuid(),'stage'=>'after_wood',
                    'service_task_id'=>$task->id,'weight_kg'=>'6','length_cm'=>'6','width_cm'=>'6','height_cm'=>'6','reason'=>'QA xác nhận sau đóng gỗ']);
            }
        }
        if ($finish) $this->assertSame('done',$receiving->finish($package->id,$this->actor->id)['status']);
        return [$order->fresh(),$package->fresh()];
    }

    private function fin01Mutation(): string
    {
        return 'mutation ($input:AddPackagesToCnBatchInput!){ addPackagesToCnBatch(input:$input){ id batch_code status total_packages } }';
    }

    private function fin01Add(array $packageIds, int $route, int $service): \Illuminate\Testing\TestResponse
    {
        $offering=app(\App\Services\Orders\CrossBorderShipping::class)->offerings()->where('route_id',$route)->where('service_id',$service)->firstOrFail();
        $this->actingAs($this->actor->fresh(),'api');
        return $this->postJson('/graphql',['query'=>$this->fin01Mutation(),'variables'=>['input'=>[
            'cn_package_ids'=>array_map('strval',$packageIds),'cross_border_offering_id'=>(string) $offering->id]]]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('packingConfigurations')]
    public function test_fin01_standard_orders_group_without_an_advance(array $codes): void
    {
        [$order,$package]=$this->fin01Fixture($codes,false);
        $detail=$order->consignmentDetail;
        $this->assertTrue(\App\Services\Payments\ConsignmentShippingDeposit::settlementOnly($detail));
        $this->assertFalse(\App\Services\Orders\ConsignmentPilot::financeHeld($order));
        $this->assertTrue(app(ConsignmentReadiness::class)->inspect($order)['ready_for_dispatch']);
        $this->fin01Add([$package->id],$detail->route_id,$detail->transport_service_id)
            ->assertOk()->assertJsonPath('data.addPackagesToCnBatch.status','pending')->assertJsonMissingPath('errors');
        $this->fin01Add([$package->id],$detail->route_id,$detail->transport_service_id)->assertJsonStructure(['errors']);
        $this->assertSame(1,$package->batchPackages()->count());
        $this->assertSame(count($codes),\App\Models\OrderServiceChargeLine::where('cn_package_id',$package->id)->count());
        $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
        $this->assertDatabaseMissing('vn_packages',['cn_package_id'=>$package->id]);
    }

    public function test_fin01_conversion_uses_exact_approved_scope_and_existing_price(): void
    {
        [$order,$package]=$this->fin01Fixture(['SHOCK_PROTECTION','WOOD_PACKING'],true);
        $conversion=app(\App\Services\Orders\ConsignmentPilotConversion::class);
        $plan=$conversion->preview($order->id);
        $this->assertTrue($plan['eligible'],json_encode($plan['reasons']));
        $this->assertSame(133280,$plan['total_vnd']);
        $this->assertSame(0,\App\Models\OrderServiceChargeLine::where('cn_package_id',$package->id)->count());
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order)['ready_for_dispatch']);
        $snapshot=$order->consignmentDetail->warehouse_snapshot;
        $order->consignmentDetail->update(['warehouse_snapshot'=>[...$snapshot,'risk_hold'=>true]]);
        $this->assertFalse($conversion->preview($order->id)['eligible']);
        try{
            $conversion->apply($order->id,$this->actor->id,$plan['sha256'],'APPROVE-CONSIGNMENT-LEGACY-CONVERSION '.$plan['sha256']);
            $this->fail('Unrelated risk hold was released');
        }catch(HttpException $exception){$this->assertSame(409,$exception->getStatusCode());}
        $order->consignmentDetail->update(['warehouse_snapshot'=>$snapshot]);
        $tasks=OrderServiceTask::where('cn_package_id',$package->id)->orderBy('id')->get()->toArray();
        $phrase='APPROVE-CONSIGNMENT-LEGACY-CONVERSION '.$plan['sha256'];
        $result=$conversion->apply($order->id,$this->actor->id,$plan['sha256'],$phrase);
        $this->assertTrue($result['converted']);
        $this->assertFalse($conversion->apply($order->id,$this->actor->id,$plan['sha256'],$phrase)['converted']);
        $this->assertSame($tasks,OrderServiceTask::where('cn_package_id',$package->id)->orderBy('id')->get()->toArray());
        $this->assertSame(133280,(int)\App\Models\OrderServiceChargeLine::where('cn_package_id',$package->id)->sum('amount_vnd'));
        $this->assertSame(2,\App\Models\OrderServiceChargeLine::where('cn_package_id',$package->id)->count());
        $this->assertSame(1,\App\Models\AuditLog::where('entity_id',$order->id)->where('action',\App\Services\Orders\ConsignmentPilotConversion::CONVERTED)->count());
        $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
        $detail=$order->consignmentDetail;
        $this->fin01Add([$package->id],$detail->route_id,$detail->transport_service_id)->assertJsonMissingPath('errors');
        $this->assertSame(1,$package->batchPackages()->count());
    }

    public function test_fin01_blocks_unfinished_work_and_missing_after_wood_measurement(): void
    {
        foreach (['SHOCK_PROTECTION','WOOD_PACKING'] as $code) {
            [$order,$package]=$this->fin01Fixture([$code],false,false);
            $state=app(ConsignmentReadiness::class)->inspect($order);
            $this->assertFalse($state['ready_for_dispatch']);
            $detail=$order->consignmentDetail;
            $this->fin01Add([$package->id],$detail->route_id,$detail->transport_service_id)->assertJsonStructure(['errors']);
            $this->assertSame(0,$package->batchPackages()->count());
            $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fin01BrowserCases')]
    public function test_fin01_prepare_browser_fixture(string $mode): void
    {
        if (! getenv('FIN01_LIVE_FIXTURE')) $this->markTestSkipped('Opt-in browser fixture only');
        [$order,$package]=$this->fin01Fixture(['SHOCK_PROTECTION','WOOD_PACKING'],true);
        $root=dirname(__DIR__,4);
        $this->assertSame(realpath($root.'/mysql/data'),realpath(DB::selectOne('SELECT @@datadir path')->path));
        $conversion=app(\App\Services\Orders\ConsignmentPilotConversion::class);
        $plan=$conversion->preview($order->id);
        $this->assertTrue($plan['eligible'],json_encode($plan['reasons']));
        $conversion->apply($order->id,$this->actor->id,$plan['sha256'],'APPROVE-CONSIGNMENT-LEGACY-CONVERSION '.$plan['sha256']);
        $actor2=User::create(['name'=>'FIN01 QA staff 2','email'=>Str::uuid().'@fin01.test','password'=>'qa-only-password',
            'role_id'=>$this->actor->role_id,'status'=>'active']);
        $detail=$order->consignmentDetail;
        $offering=app(\App\Services\Orders\CrossBorderShipping::class)->offerings()->where('route_id',$detail->route_id)
            ->where('service_id',$detail->transport_service_id)->firstOrFail();
        $payload=['package'=>$package->id,'order'=>$order->id,'tracking'=>$package->tracking_number,
            'offering'=>$offering->id,'warehouse'=>$detail->cn_warehouse_id,'customer'=>$order->customer_id,
            'email'=>$this->account->email,'token'=>$this->actor->createToken('fin01-browser')->plainTextToken,
            'second_token'=>$actor2->createToken('fin01-race')->plainTextToken];
        DB::commit();
        file_put_contents($root.'/evidence/private-'.$mode.'.json',json_encode($payload,JSON_THROW_ON_ERROR));
    }

    public static function fin01BrowserCases(): array
    {
        return ['browser'=>['browser'],'race'=>['race']];
    }



    public function test_fin01_multi_package_waits_for_full_scope(): void
    {
        config(['consignment.enabled'=>true]);
        $this->actor->role->update(['permissions'=>['all']]);
        $input=$this->input();
        $first=$input['items'][0];
        $first['trackings']=[['code'=>'QA-A-'.Str::uuid(),'quantity'=>2],['code'=>'QA-B-'.Str::uuid(),'quantity'=>3]];
        $input['items']=[$first];
        $order=app(ConsignmentIntake::class)->create($this->customer->id,$this->account->id,$input);
        $trackings=$order->orderTrackings()->get()->keyBy(fn($row)=>strtoupper($row->tracking_number));
        $detail=$order->consignmentDetail;
        $make=function(array $part) use ($order,$trackings): CnPackage {
            $package=$this->package($order,[$order->items()->sole()->id=>$part['quantity']]);
            $package->update(['order_tracking_id'=>$trackings[strtoupper($part['code'])]->id,'tracking_number'=>strtoupper($part['code']),
                'weight'=>5,'actual_length'=>5,'actual_width'=>5,'actual_height'=>5]);
            $this->verify($package);
            $this->assertSame('done',app(ConsignmentReceiving::class)->finish($package->id,$this->actor->id)['status']);
            return $package;
        };
        $one=$make($first['trackings'][0]);
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order->fresh())['ready_for_dispatch']);
        $this->fin01Add([$one->id],$detail->route_id,$detail->transport_service_id)->assertJsonStructure(['errors']);
        $two=$make($first['trackings'][1]);
        $this->assertTrue(app(ConsignmentReadiness::class)->inspect($order->fresh())['ready_for_dispatch']);
        $this->fin01Add([$one->id],$detail->route_id,$detail->transport_service_id)->assertJsonStructure(['errors']);
        $this->fin01Add([$one->id,$two->id],$detail->route_id,$detail->transport_service_id)
            ->assertOk()->assertJsonPath('data.addPackagesToCnBatch.total_packages',2)->assertJsonMissingPath('errors');
        $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
    }

    public function test_fin01_historical_paid_deposit_is_preserved(): void
    {
        [$order,$package]=$this->fin01Fixture([],false);
        $detail=$order->consignmentDetail;
        $voucher=\App\Models\PaymentVoucher::create(['voucher_code'=>'QA'.Str::random(12),'order_id'=>$order->id,
            'customer_id'=>$order->customer_id,'voucher_type'=>'shipping_deposit','status'=>\App\Models\PaymentVoucher::STATUS_PAID,
            'currency'=>'VND','subtotal'=>1000,'total_amount'=>1000,'paid_amount'=>1000]);
        $snapshot=$detail->warehouse_snapshot;
        unset($snapshot['payment_policy']);
        $actual=app(\App\Services\Orders\ConsignmentScope::class)->fingerprint($order->id);
        $detail->update(['warehouse_snapshot'=>$snapshot,'shipping_deposit_voucher_id'=>$voucher->id,
            'confirmed_scope_hash'=>str_repeat('0',64)]);
        $this->fin01Add([$package->id],$detail->route_id,$detail->transport_service_id)->assertJsonStructure(['errors']);
        $detail->update(['confirmed_scope_hash'=>$actual]);
        $before=$voucher->fresh()->getRawOriginal();
        $this->fin01Add([$package->id],$detail->route_id,$detail->transport_service_id)
            ->assertJsonPath('data.addPackagesToCnBatch.status','pending')->assertJsonMissingPath('errors');
        $this->assertSame($before,$voucher->fresh()->getRawOriginal());
        $this->assertSame(1,\App\Models\PaymentVoucher::where('order_id',$order->id)->count());
    }



    private function input(): array
    {
        $code = 'QA-TRACK-'.Str::uuid();
        return ['idempotency_key' => (string) Str::uuid(), 'cn_warehouse_id' => $this->cn,
            'customer_address_id' => $this->address->id,
            'cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route,
            'terms_version' => 'qa-v1', 'accept_terms' => true, 'consent_evidence' => 'Khách QA đã đọc và đồng ý điều khoản.',
            'items' => array_map(fn ($name) => ['product_name' => $name, 'quantity' => 5, 'unit_cny' => '200.10', 'unit_vnd' => '38500',
                'trackings' => [['code' => $code, 'quantity' => 5]]], ['A', 'B', 'C'])];
    }

    private function package(Order $order, array $quantities): CnPackage
    {
        $package = CnPackage::create(['order_id' => $order->id, 'warehouse_id' => $this->cn, 'tracking_number' => 'KG-QA-'.Str::uuid(), 'received_at' => now(), 'status' => 'matched']);
        foreach ($quantities as $id => $qty) {
            $package->packageItems()->create(['order_item_id' => $id, 'quantity' => $qty]);
        }
        app(\App\Services\Orders\CrossBorderShipping::class)->inherit($package);

        return $package;
    }

    private function verify(CnPackage $package): array
    {
        return app(ConsignmentReceiving::class)->verify($package->id, $this->actor->id, ['evidence' => 'QA đối chiếu thực tế từng sản phẩm, không dựa vào nhãn niêm phong.',
            'items' => $package->packageItems->map(fn ($i) => ['order_item_id' => $i->order_item_id, 'quantity' => $i->quantity])->all()]);
    }

    private function measure(CnPackage $package, string $stage, string $weight = '10'): CnPackageMeasurement
    {
        return app(ConsignmentReceiving::class)->measure($package->id, $this->actor->id, ['idempotency_key' => (string) Str::uuid(), 'stage' => $stage,
            'weight_kg' => $weight, 'length_cm' => '10', 'width_cm' => '20', 'height_cm' => '30', 'reason' => 'QA cân đo thực tế']);
    }

}
