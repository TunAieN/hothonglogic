<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\ShippingRate;
use App\Services\Orders\OrderPricingService;
use App\Services\Shipping\ShippingRateService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicPricingTest extends TestCase
{
    use DatabaseTransactions;

    private int $normal;
    private int $fast;
    private int $route;
    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $this->travelTo(now()->setDate(2026, 12, 2));
        config(['cross_border.enabled' => true, 'cross_border.customer_billing_enabled' => true]);
        DB::table('cn_warehouses')->updateOrInsert(['code'=>'QC'], ['name'=>'Quang Chau','status'=>'active']);
        DB::table('vn_warehouses')->updateOrInsert(['code'=>'VN'], ['name'=>'Ha Noi','status'=>'active']);
        $this->seed(\Database\Seeders\CrossBorderFoundationSeeder::class);
        // Existing QA foundation, changed only inside a rollback transaction.
        foreach (['cross_border_services','cross_border_routes','logistics_partners'] as $table) {
            DB::table($table)->update(['is_demo' => false]);
        }
        DB::table('cross_border_services')->update(['is_active' => true]);
        DB::table('cross_border_routes')->update(['status' => 'active']);
        DB::table('logistics_partners')->update(['status' => 'active']);
        DB::table('partner_service_offerings')->update(['is_active' => true]);
        DB::table('shipping_rates')->whereNotNull('cross_border_service_id')->update(['status' => 'active', 'name' => 'QA customer tariff', 'effective_from' => '2026-12-01', 'effective_to' => null, 'customer_type' => null]);
        $this->normal = (int) DB::table('cross_border_services')->where('code', 'normal')->value('id');
        $this->fast = (int) DB::table('cross_border_services')->where('code', 'fast')->value('id');
        $this->route = (int) DB::table('cross_border_routes')->where('code', 'QC-HN-01')->value('id');
        $this->warehouse = (int) DB::table('cross_border_routes')->where('id', $this->route)->value('vn_warehouse_id');
        // Independent suites may seed other QA tariffs. This test owns only its
        // foundation services; hide other fixtures inside the rollback transaction.
        DB::table('partner_service_offerings')->whereNotIn('service_id', [$this->normal, $this->fast])->update(['is_active'=>false]);
        DB::table('exchange_rates')->where('from_currency', 'CNY')->where('to_currency', 'VND')->update(['is_active' => false]);
        DB::table('exchange_rates')->insert(['from_currency'=>'CNY','to_currency'=>'VND','rate'=>3600,'effective_from'=>'2026-12-01','is_active'=>true]);
    }

    private function payload(array $replace = []): array
    {
        return array_replace(['service_type'=>'purchase','product_price_cny'=>'100','quantity'=>5,'weight_kg'=>'10',
            'service_id'=>$this->normal,'route_id'=>$this->route,'warehouse_id'=>$this->warehouse,'delivery_method'=>'pickup'], $replace);
    }

    public function test_explicit_project_rate_approval_is_based_on_retail_ids_and_never_exposes_partner_costs(): void
    {
        foreach(['cross_border_services','cross_border_routes','logistics_partners'] as $table)DB::table($table)->update(['is_demo'=>true]);
        $ids=ShippingRate::whereIn('cross_border_service_id',[$this->normal,$this->fast])->pluck('id')->map(fn($id)=>(int)$id)->all();
        DB::table('shipping_rates')->whereIn('id',$ids)->update(['name'=>'[DEMO] Owner-approved retail']);
        $before=DB::table('shipping_rates')->whereIn('id',$ids)->get()->toJson();
        config(['pricing_quote.public_rate_ids'=>[]]);
        $this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonCount(0,'options');
        config(['pricing_quote.public_rate_ids'=>$ids]);
        $catalog=$this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonCount(2,'options')->json();
        $this->assertArrayNotHasKey('partner_rate_cards',$catalog);
        $this->quote()->assertOk()->assertJsonPath('known_total_vnd',2135000)->assertJsonPath('shipping_total_vnd',335000);
        $this->quote(['service_id'=>$this->fast,'service_type'=>'consignment'])->assertOk()->assertJsonPath('shipping_total_vnd',525000);
        $this->assertSame($before,DB::table('shipping_rates')->whereIn('id',$ids)->get()->toJson());
    }

    private function quote(array $replace = [])
    {
        return $this->getJson('/customer-portal/public-pricing/estimate?'.http_build_query($this->payload($replace)));
    }

    public function test_customer_projection_and_estimate_reuse_engines_without_financial_writes(): void
    {
        $tables = ['orders','payment_vouchers','payment_transactions','invoices','customer_balance_ledgers'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);
        $this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonCount(2, 'options')->assertJsonPath('exchange_rate.rate', '3600.0000');
        $expected = app(ShippingRateService::class)->calculateCrossBorderFee(BigDecimal::of(10), $this->normal, $this->route, ['warehouse_id'=>$this->warehouse]);
        $goods = app(OrderPricingService::class)->convertCnyToVnd('500', '3600');
        $this->quote()->assertOk()->assertJsonPath('lines.0.amount_vnd', $goods)->assertJsonPath('lines.1.amount_vnd', $expected['shipping_fee'])
            ->assertJsonPath('known_total_vnd', $goods+$expected['shipping_fee'])->assertJsonPath('total_vnd', null)->assertJsonPath('status', 'partial');
        $this->quote(['service_type'=>'consignment','product_price_cny'=>null,'quantity'=>null])->assertOk()->assertJsonCount(1,'lines')->assertJsonPath('lines.0.code','freight');
        $this->quote(['service_id'=>$this->fast])->assertOk()->assertJsonPath('lines.1.amount_vnd',525000);
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
    }

    public function test_rounding_boundaries_dimensions_and_whole_weight_match_engine(): void
    {
        foreach (['0.001'=>35,'5'=>175000,'5.001'=>175032,'10'=>335000,'20.001'=>655029] as $weight=>$fee) {
            $this->quote(['weight_kg'=>$weight])->assertOk()->assertJsonPath('lines.1.amount_vnd',$fee);
        }
        $this->quote(['actual_length'=>60,'actual_width'=>50,'actual_height'=>40])->assertOk()
            ->assertJsonPath('volumetric_weight','20.000')->assertJsonPath('chargeable_weight','20.000')->assertJsonPath('lines.1.amount_vnd',655000);
        DB::table('shipping_rates')->where('cross_border_service_id',$this->normal)->update(['calculation_method'=>'whole_weight']);
        $this->quote()->assertOk()->assertJsonPath('lines.1.amount_vnd',320000);
    }

    public function test_missing_expired_or_demo_config_never_falls_back_to_legacy_or_costs(): void
    {
        DB::table('exchange_rates')->update(['is_active'=>false]);
        $this->quote()->assertOk()->assertJsonCount(1,'lines')->assertJsonPath('lines.0.code','freight')->assertJsonPath('exchange_rate',null);
        DB::table('shipping_rates')->whereNotNull('cross_border_service_id')->update(['effective_to'=>'2026-12-01']);
        $this->quote()->assertOk()->assertJsonCount(0,'lines')->assertJsonPath('known_total_vnd',null);
        DB::table('cross_border_services')->update(['is_demo'=>true]);
        $response = $this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonCount(0,'options');
        $this->assertStringNotContainsString('partner_rate', $response->getContent());
        $this->quote()->assertOk()->assertJsonCount(0,'lines');
    }

    public function test_validation_and_unavailable_destination(): void
    {
        foreach (['weight_kg'=>0,'quantity'=>0,'product_price_cny'=>-1,'actual_length'=>-1] as $key=>$value) {
            $this->quote([$key=>$value])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->quote(['actual_length'=>20])->assertUnprocessable()->assertJsonValidationErrors(['actual_width','actual_height']);
        $this->quote(['warehouse_id'=>999999])->assertOk()->assertJsonCount(1,'lines')->assertJsonPath('lines.0.code','goods')->assertJsonPath('total_vnd',null);
    }

    public function test_live_rate_updates_and_group_is_taken_only_from_customer_session(): void
    {
        DB::table('exchange_rates')->where('is_active',true)->update(['rate'=>3700]);
        $this->quote()->assertOk()->assertJsonPath('lines.0.amount_vnd',1850000);
        $rate = ShippingRate::where('cross_border_service_id',$this->normal)->firstOrFail();
        $private = $rate->replicate();
        $private->name = 'QA private group';
        $private->customer_type = 'qa-vip';
        $private->save();
        foreach ($rate->details as $detail) {
            $copy = $detail->replicate();
            $copy->rate_id=$private->id; $copy->shipping_rate_id=$private->id;
            $copy->price=10000; $copy->price_per_kg=10000; $copy->save();
        }
        $this->quote(['customer_type'=>'qa-vip'])->assertOk()->assertJsonPath('lines.1.amount_vnd',335000);
        $customer=Customer::create(['code'=>'QA-PUBLIC-'.uniqid(),'name'=>'QA','phone'=>'0900000001','status'=>'active','vip_group'=>'qa-vip']);
        $account=CustomerAccount::create(['customer_id'=>$customer->id,'email'=>uniqid().'@qa.test','password'=>'qa-secret','status'=>'active']);
        $this->actingAs($account,'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$account->password)]);
        $this->quote()->assertOk()->assertJsonPath('lines.1.amount_vnd',100000);
        $catalogue = $this->getJson('/customer-portal/public-pricing')->assertOk()->json();
        $this->assertSame('account', collect($catalogue['options'])->firstWhere('service_id', $this->normal)['pricing_scope']);
        // Owner-approved catalogue metadata may still carry DEMO labels; legitimate private retail remains eligible.
        $publicIds = ShippingRate::whereNull('customer_type')->whereIn('cross_border_service_id', [$this->normal, $this->fast])->pluck('id')->map(fn($id)=>(int)$id)->all();
        config(['pricing_quote.public_rate_ids'=>$publicIds]);
        foreach (['cross_border_services','cross_border_routes','logistics_partners'] as $table) DB::table($table)->update(['is_demo'=>true]);
        $this->quote()->assertOk()->assertJsonPath('lines.1.amount_vnd',100000);
        $other=Customer::create(['code'=>'QA-OTHER-'.uniqid(),'name'=>'QA','phone'=>'0900000002','status'=>'active','vip_group'=>'qa-other']);
        $account->customer_id=$other->id; $account->save(); $account->unsetRelation('customer');
        $this->quote(['customer_type'=>'qa-vip'])->assertOk()->assertJsonPath('lines.1.amount_vnd',335000);
        $catalogue = $this->getJson('/customer-portal/public-pricing')->assertOk()->json();
        $this->assertSame('public', collect($catalogue['options'])->firstWhere('service_id', $this->normal)['pricing_scope']);
    }

    public function test_changing_route_and_destination_uses_the_exact_tariff(): void
    {
        $warehouse = (array) DB::table('vn_warehouses')->where('id',$this->warehouse)->first();
        unset($warehouse['id']);
        $warehouse['code']='QA-PRICE'; $warehouse['name']='Kho QA thứ hai';
        $destination=DB::table('vn_warehouses')->insertGetId($warehouse);
        $route=(array) DB::table('cross_border_routes')->where('id',$this->route)->first();
        unset($route['id']); $route['code']='QA-PRICE'; $route['vn_warehouse_id']=$destination;
        $routeId=DB::table('cross_border_routes')->insertGetId($route);
        $offering=(array) DB::table('partner_service_offerings')->where('service_id',$this->normal)->where('route_id',$this->route)->first();
        unset($offering['id']); $offering['route_id']=$routeId;
        DB::table('partner_service_offerings')->insert($offering);
        $source=ShippingRate::where('cross_border_service_id',$this->normal)->where('cross_border_route_id',$this->route)->firstOrFail();
        $rate=$source->replicate(); $rate->cross_border_route_id=$routeId; $rate->save();
        foreach ($source->details as $d) {
            $copy=$d->replicate(); $copy->rate_id=$rate->id; $copy->shipping_rate_id=$rate->id;
            $copy->price=40000; $copy->price_per_kg=40000; $copy->save();
        }
        $this->quote(['route_id'=>$routeId,'warehouse_id'=>$destination])->assertOk()->assertJsonPath('lines.1.amount_vnd',400000);
        $this->quote(['route_id'=>$routeId])->assertOk()->assertJsonCount(1,'lines')->assertJsonPath('total_vnd',null);
        DB::table('shipping_rate_details')->where('rate_id',$rate->id)->update(['price'=>45000,'price_per_kg'=>45000]);
        $this->quote(['route_id'=>$routeId,'warehouse_id'=>$destination])->assertOk()->assertJsonPath('lines.1.amount_vnd',450000);
    }

    public function test_inactive_warehouses_and_revoked_sessions_cannot_expose_private_prices(): void
    {
        DB::table('vn_warehouses')->where('id',$this->warehouse)->update(['status'=>'inactive']);
        $this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonCount(0,'options');
        $this->quote()->assertOk()->assertJsonCount(1,'lines');
        $customer=Customer::create(['code'=>'QA-REVOKED-'.uniqid(),'name'=>'QA','phone'=>'0900000003','status'=>'active','vip_group'=>'qa-private']);
        $account=CustomerAccount::create(['customer_id'=>$customer->id,'email'=>uniqid().'@qa.test','password'=>'qa-secret','status'=>'active']);
        $this->actingAs($account,'customer')->withSession(['customer_password_fingerprint'=>'revoked']);
        $this->getJson('/customer-portal/public-pricing')->assertUnauthorized();
    }

    public function test_partial_goods_quote_without_route_and_bulky_fields_are_explicit(): void
    {
        $this->quote(['service_id'=>null,'route_id'=>null,'warehouse_id'=>null])->assertOk()
            ->assertJsonPath('known_total_vnd',1800000)->assertJsonCount(1,'lines')->assertJsonPath('total_vnd',null);
        $this->quote(['measurement_mode'=>'dimensions'])->assertUnprocessable()
            ->assertJsonValidationErrors(['actual_length','actual_width','actual_height']);
    }

    public function test_demo_is_not_enabled_by_client_and_requires_approved_qa_context(): void
    {
        DB::table('cross_border_services')->update(['is_demo'=>true]);
        $this->getJson('/customer-portal/public-pricing?qa_demo=1&demo=true')->assertOk()
            ->assertJsonPath('demo',false)->assertJsonCount(0,'options')->assertJsonMissingPath('configuration_help');
        config(['pricing_quote.qa_demo'=>true]);
        $this->getJson('/customer-portal/public-pricing')->assertOk()->assertJsonPath('demo',true)->assertJsonCount(2,'options');
        config(['database.connections.mysql.port'=>3310]);
        $this->expectException(\LogicException::class);
        app(\App\Services\Shipping\CustomerPricingQuote::class)->isQaDemo();
    }
}
