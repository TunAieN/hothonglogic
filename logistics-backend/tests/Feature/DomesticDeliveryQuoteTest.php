<?php

namespace Tests\Feature;

use App\Models\VnPackage;
use App\Services\Shipping\GhnService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomesticDeliveryQuoteTest extends TestCase
{
    use DatabaseTransactions;

    private int $warehouse;
    private bool $carrierFail=false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $this->warehouse=DB::table('vn_warehouses')->insertGetId(['code'=>'QA-GHN-'.uniqid(),'name'=>'Kho QA','address'=>'Kho QA','status'=>'active']);
        config(['services.ghn.mode'=>'preview','services.ghn.base_url'=>'https://online-gateway.ghn.vn/shiip/public-api',
            'services.ghn.token'=>'isolated-test-token','services.ghn.shop_id'=>12345,'services.ghn.from_district_id'=>1452,
            'services.ghn.from_ward_code'=>'21007','pricing_quote.warehouse_pickups'=>[$this->warehouse=>['shop_id'=>12345,'district_id'=>1452,'ward_code'=>'21007']],
            'pricing_quote.domestic_sale_policy'=>null]);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            if ($this->carrierFail) return Http::response(['code'=>500,'message'=>'Unavailable'],503);
            $path=parse_url($r->url(),PHP_URL_PATH);
            $data=match(true) {
                str_ends_with($path,'/province/all')=>[['_id'=>1000000,'name'=>'Hà Nội','parent_id'=>1,'status'=>1]],
                str_ends_with($path,'/ward/all-by-province-id')=>[['_id'=>1003442,'name'=>'Phường Hai Bà Trưng','parent_id'=>1000000,'status'=>1]],
                str_ends_with($path,'/shop/all')=>['shops'=>[['_id'=>12345,'status'=>1,'district_id'=>1452,'ward_code'=>'21007','address'=>'Kho QA']]],
                str_ends_with($path,'/province')=>[['ProvinceID'=>201,'ProvinceName'=>'Hà Nội'],['ProvinceID'=>202,'ProvinceName'=>'Hồ Chí Minh']],
                str_ends_with($path,'/district')=>[['DistrictID'=>1488,'ProvinceID'=>201,'DistrictName'=>'Hai Bà Trưng']],
                str_ends_with($path,'/ward')=>[['WardCode'=>'1A0301','DistrictID'=>1488,'WardName'=>'Bạch Đằng']],
                str_ends_with($path,'/available-services')=>[['service_id'=>301,'service_type_id'=>2,'short_name'=>'Nhẹ'],['service_id'=>305,'service_type_id'=>5,'short_name'=>'Nhiều kiện']],
                str_ends_with($path,'/fee')=>['total'=>76100,'service_fee'=>67100,'insurance_fee'=>9000],
                default=>throw new \LogicException('Unexpected carrier request: '.$path),
            };
            return Http::response(['code'=>200,'data'=>$data]);
        });
    }

    private function input(array $replace=[]): array
    {
        return array_replace(['warehouse_id'=>$this->warehouse,'province_id'=>201,'district_id'=>1488,'ward_code'=>'1A0301',
            'address_line'=>'Địa chỉ chỉ dùng trong test cô lập','insurance_value'=>1800000,
            'packages'=>[['weight_kg'=>10,'length'=>30,'width'=>25,'height'=>20]]],$replace);
    }

    public function test_new_two_level_quote_shares_ghn_engine_and_preserves_legacy_and_global_configuration(): void
    {
        $before=config('services.ghn');
        $payload=$this->input(['is_new_to_address'=>true,'province_id'=>1000000,'to_ward_id_v2'=>1003442]);
        unset($payload['district_id'],$payload['ward_code']);
        $this->postJson('/customer-portal/public-pricing/estimate',[
            'service_type'=>'consignment','weight_kg'=>10,'delivery_method'=>'delivery','domestic'=>$payload,
        ])->assertOk()->assertJsonPath('domestic.carrier_fee_vnd',76100)->assertJsonPath('domestic.dimensions.weight',10000);
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/fee') && $r['is_new_to_address']===true && $r['to_ward_id_v2']===1003442
            && $r['service_type_id']===2 && str_contains($r['to_address_v2'],'Phường Hai Bà Trưng'));
        $this->assertSame($before,config('services.ghn'));
        $payload['to_ward_id_v2']=1009999;
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$payload)->assertUnprocessable();
        $payload['to_ward_id_v2']=1003442;$payload['packages']=[['weight_kg'=>10]];
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$payload)->assertOk()->assertJsonPath('carrier_fee_vnd',76100);
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/fee') && !isset($r['length']) && $r['weight']===10000);
    }

    public function test_quote_reuses_voucher_ghn_service_and_does_not_create_financial_documents(): void
    {
        $tables=['orders','payment_vouchers','payment_transactions','invoices','shipping_tasks'];
        $before=array_map(fn($t)=>DB::table($t)->count(),$tables);
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input())->assertOk()
            ->assertJsonPath('carrier_fee_vnd',76100)->assertJsonPath('customer_fee_vnd',null)->assertJsonPath('dimensions.weight',10000);
        $packages=collect([new VnPackage(['actual_weight'=>10,'actual_length'=>30,'actual_width'=>25,'actual_height'=>20])]);
        $old=app(GhnService::class)->quote(['to_district_id'=>1488,'to_ward_code'=>'1A0301','insurance_value'=>1800000,'service_id'=>301],$packages);
        $this->assertSame(76100,(int)$old['total']);
        $this->assertSame($before,array_map(fn($t)=>DB::table($t)->count(),$tables));
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/fee') && $r['weight']===10000 && $r['cod_value']===0
            && !isset($r['address_line']) && !isset($r['receiver_phone']) && !isset($r['receiver_name']));
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'/create'));
    }

    public function test_multiple_packages_use_existing_aggregation_and_matching_service(): void
    {
        $p=[['weight_kg'=>1.25,'length'=>30,'width'=>20,'height'=>10],['weight_kg'=>2,'length'=>20,'width'=>25,'height'=>15]];
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['packages'=>$p]))->assertOk()
            ->assertJsonPath('package_count',2)->assertJsonPath('dimensions.weight',3250)->assertJsonPath('dimensions.length',30)
            ->assertJsonPath('dimensions.width',25)->assertJsonPath('dimensions.height',25)->assertJsonPath('service_type_id',5);
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['packages'=>$p,'service_id'=>301]))->assertUnprocessable();
    }

    public function test_staging_is_not_public_and_malformed_or_unmapped_inputs_never_return_zero_fee(): void
    {
        config(['services.ghn.mode'=>'test']);
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input())->assertStatus(503)->assertJsonMissingPath('carrier_fee_vnd');
        Http::assertNothingSent();
        config(['services.ghn.mode'=>'preview']);
        $this->postJson('/customer-portal/public-pricing/domestic/quote',[])->assertUnprocessable();
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['is_new_to_address'=>true]))->assertUnprocessable();
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['ward_code'=>'not-in-ghn']))->assertUnprocessable();
        config(['pricing_quote.warehouse_pickups'=>[]]);
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input())->assertUnprocessable()->assertJsonMissingPath('carrier_fee_vnd');
    }

    public function test_unknown_saved_address_is_blocked_and_carrier_failure_never_becomes_zero(): void
    {
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['saved_address_id'=>999999]))->assertUnauthorized();
        $this->carrierFail=true;
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input())->assertStatus(502)->assertJsonMissingPath('carrier_fee_vnd');
    }

    public function test_combined_quote_counts_carrier_total_once_only_under_explicit_selling_policy(): void
    {
        DB::table('exchange_rates')->update(['is_active'=>false]);
        DB::table('exchange_rates')->insert(['from_currency'=>'CNY','to_currency'=>'VND','rate'=>3600,'is_active'=>true]);
        $data=['service_type'=>'purchase','product_price_cny'=>100,'quantity'=>5,'weight_kg'=>10,
            'delivery_method'=>'delivery','domestic'=>$this->input()];
        $this->postJson('/customer-portal/public-pricing/estimate',$data)->assertOk()
            ->assertJsonPath('known_total_vnd',1800000)->assertJsonPath('carrier_reference_total_vnd',1876100)
            ->assertJsonPath('domestic.customer_fee_vnd',null)->assertJsonPath('total_vnd',null);
        config(['pricing_quote.domestic_sale_policy'=>'pass_through']);
        $this->postJson('/customer-portal/public-pricing/estimate',$data)->assertOk()
            ->assertJsonPath('known_total_vnd',1876100)->assertJsonPath('carrier_reference_total_vnd',null)->assertJsonCount(2,'lines');
        $data['delivery_method']='pickup';
        $this->postJson('/customer-portal/public-pricing/estimate',$data)->assertOk()
            ->assertJsonPath('known_total_vnd',1800000)->assertJsonPath('domestic.customer_fee_vnd',0);
    }

    public function test_saved_addresses_are_scoped_to_the_authenticated_customer(): void
    {
        $makeCustomer=fn()=>\App\Models\Customer::create(['code'=>'QA-DOM-'.uniqid(),'name'=>'QA','phone'=>'0900000000','status'=>'active']);
        $owner=$makeCustomer(); $other=$makeCustomer();
        $makeAddress=fn($c)=>\App\Models\CustomerAddress::create(['customer_id'=>$c->id,'label'=>'QA','receiver_name'=>'QA',
            'receiver_phone'=>'0900000000','country_code'=>'VN','province_code'=>'201','district_code'=>'1488','ward_code'=>'1A0301','address_line'=>'Chỉ dùng trong test QA']);
        $owned=$makeAddress($owner); $owned->update(['is_default'=>true]); $foreign=$makeAddress($other);
        $account=\App\Models\CustomerAccount::create(['customer_id'=>$owner->id,'email'=>uniqid().'@qa.test','password'=>'test-only','status'=>'active']);
        $this->actingAs($account,'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$account->password)]);
        $this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonCount(1,'domestic.saved_addresses')
            ->assertJsonPath('domestic.saved_addresses.0.id',$owned->id)
            ->assertJsonPath('domestic.saved_addresses.0.is_default',true)->assertJsonPath('domestic.saved_addresses.0.quote_compatible',true);
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['saved_address_id'=>$owned->id]))->assertOk();
        $this->postJson('/customer-portal/public-pricing/domestic/quote',$this->input(['saved_address_id'=>$foreign->id]))->assertForbidden();
    }
}
