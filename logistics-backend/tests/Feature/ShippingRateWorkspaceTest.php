<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Models\PaymentVoucherPackage;
use App\Models\Role;
use App\Models\ShippingRate;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Shipping\ShippingRateService;
use Brick\Math\BigDecimal;
use Database\Seeders\CrossBorderFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ShippingRateWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private int $service;

    private int $route;

    private int $offering;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        DB::table('cn_warehouses')->updateOrInsert(['code' => 'QC'], ['name' => 'Quang Chau', 'status' => 'active']);
        DB::table('vn_warehouses')->updateOrInsert(['code' => 'VN'], ['name' => 'Ha Noi', 'status' => 'active']);
        $this->seed(CrossBorderFoundationSeeder::class);
        DB::table('cross_border_services')->update(['is_active' => true]);
        DB::table('cross_border_routes')->update(['status' => 'active']);
        DB::table('partner_service_offerings')->update(['is_active' => true]);
        DB::table('shipping_rates')->whereNotNull('cross_border_service_id')->update(['status' => 'active']);
        DB::table('partner_rate_cards')->update(['status' => 'active']);
        $this->service = (int) DB::table('cross_border_services')->where('code', 'normal')->value('id');
        $this->route = (int) DB::table('cross_border_routes')->where('code', 'QC-HN-01')->value('id');
        $this->offering = (int) DB::table('partner_service_offerings')->where('service_id', $this->service)->value('id');
        $this->actor(['all']);
    }

    private function actor(array $permissions, string $key = 'qa_shipping'): User
    {
        $attributes = ['name' => 'QA Shipping '.uniqid(), 'permissions' => $permissions];
        $role = $key === 'china_warehouse_partner'
            ? Role::updateOrCreate(['key' => $key], $attributes)
            : Role::create(['key' => $key.'-'.uniqid(), ...$attributes]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->actingAs($user, 'api');

        return $user;
    }

    private function payload(): array
    {
        return ['kind' => 'retail', 'name' => 'QA version', 'service_id' => $this->service, 'route_id' => $this->route,
            'currency' => 'VND', 'calculation_method' => 'progressive', 'effective_from' => '2028-01-01', 'effective_to' => null, 'status' => 'inactive',
            'details' => [['min_weight' => 0.001, 'max_weight' => 5, 'price' => 35000, 'price_type' => 'per_kg'],
                ['min_weight' => 5.001, 'max_weight' => 20, 'price' => 32000, 'price_type' => 'per_kg'],
                ['min_weight' => 20.001, 'max_weight' => null, 'price' => 29000, 'price_type' => 'per_kg']]];
    }

    public function test_unsaved_draft_uses_same_engine_and_preserves_all_database_rows(): void
    {
        DB::table('exchange_rates')->where('from_currency','CNY')->where('to_currency','VND')->update(['is_active'=>false]);
        DB::table('exchange_rates')->insert(['from_currency'=>'CNY','to_currency'=>'VND','rate'=>3600,'effective_from'=>'2026-12-01','is_active'=>true]);
        $before=[];
        foreach(['shipping_rates','shipping_rate_details','orders','payment_vouchers','invoices','payment_transactions'] as $table)$before[$table]=DB::table($table)->count();
        $payload=$this->payload()+['weight'=>10,'service_type'=>'purchase','product_price_cny'=>100,'quantity'=>5,'delivery_method'=>'pickup'];
        $draft=$this->postJson('/api/shipping-rate-workspace/preview-draft',$payload)->assertOk()
            ->assertJsonPath('draft',true)->assertJsonPath('write_performed',false)->assertJsonPath('total',335000)
            ->assertJsonPath('domestic.status','pickup')->assertJsonPath('total_vnd',null)->json();
        $orders=app(\App\Services\Orders\OrderPricingService::class);
        $exchange=app(\App\Services\Shipping\CustomerPricingQuote::class)->exchange();
        if($exchange)$this->assertSame(335000+$orders->convertCnyToVnd('500',$exchange['rate']),$draft['known_total_vnd']);
        $expected=app(ShippingRateService::class)->calculateCrossBorderFee(BigDecimal::of(10),$this->service,$this->route,['date'=>'2026-12-02']);
        $this->assertSame($expected['shipping_fee'],$draft['total']);
        $withoutId=fn($rows)=>array_map(function($r){unset($r['id']);return $r;},$rows);
        $this->assertSame($withoutId($expected['rate_snapshot']['charged_tiers']),$withoutId($draft['snapshot']['charged_tiers']));
        $this->assertNull($draft['snapshot']['rate_id']);
        if(getenv('EXPORT_COMMERCIAL_PREVIEW')==='1')file_put_contents(__DIR__.'/../../../.codex-artifacts/commercial-pricing/qa-purchase-preview.json',json_encode([
            'qa_only'=>true,'database'=>'logistics_system_test:3311','approved_commercial_prices'=>false,'result'=>$draft,
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        foreach($before as $table=>$count)$this->assertSame($count,DB::table($table)->count(),$table);
    }

    public function test_draft_consignment_fast_and_manual_delivery_never_assume_missing_fees_are_zero(): void
    {
        $payload=$this->payload()+['weight'=>10,'service_type'=>'consignment','delivery_method'=>'delivery'];
        $payload['service_id']=DB::table('cross_border_services')->where('code','fast')->value('id');
        foreach($payload['details'] as &$band)$band['price']=52500;unset($band);
        $draft=$this->postJson('/api/shipping-rate-workspace/preview-draft',$payload)->assertOk()
            ->assertJsonPath('total',525000)->assertJsonPath('known_total_vnd',525000)
            ->assertJsonPath('domestic.status','manual_confirmation')->assertJsonPath('domestic.customer_fee_vnd',null)
            ->assertJsonCount(1,'lines')->json();
        $this->assertStringNotContainsString('Phí mua hộ',implode(' ',$draft['missing_charges']));
        if(getenv('EXPORT_COMMERCIAL_PREVIEW')==='1')file_put_contents(__DIR__.'/../../../.codex-artifacts/commercial-pricing/qa-fast-delivery-preview.json',json_encode([
            'qa_only'=>true,'database'=>'logistics_system_test:3311','approved_commercial_prices'=>false,'result'=>$draft,
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        $payload['calculation_method']='whole_weight';
        $payload['details']=[['min_weight'=>0.001,'max_weight'=>null,'price'=>12345,'price_type'=>'fixed']];
        $this->postJson('/api/shipping-rate-workspace/preview-draft',$payload)->assertOk()->assertJsonPath('total',12345);
    }

    public function test_preview_reports_demo_and_overlap_and_rejects_bad_drafts(): void
    {
        $payload=$this->payload()+['weight'=>10,'service_type'=>'consignment','delivery_method'=>'pickup'];
        $payload['effective_from']='2026-12-02';
        $draft=$this->postJson('/api/shipping-rate-workspace/preview-draft',$payload)->assertOk()->assertJsonPath('eligible_catalogue',false)->json();
        $this->assertStringContainsString('trùng phạm vi',implode(' ',$draft['activation_warnings']));
        $payload['details'][1]['min_weight']=5.002;
        $this->postJson('/api/shipping-rate-workspace/preview-draft',$payload)->assertUnprocessable();
        $payload=$this->payload()+['weight'=>10,'service_type'=>'purchase','delivery_method'=>'pickup'];
        $this->postJson('/api/shipping-rate-workspace/preview-draft',$payload)->assertUnprocessable()->assertJsonValidationErrors(['product_price_cny','quantity']);
    }

    public function test_commercial_readiness_does_not_expose_costs_or_credentials_and_is_permission_checked(): void
    {
        $this->actor(['shipping_rates.read']);
        $body=$this->getJson('/api/shipping-rate-workspace/commercial-readiness')->assertOk()
            ->assertJsonPath('write_performed',false)->assertJsonPath('purchase_fee.automatic_rule_supported',false)->json();
        $this->assertArrayNotHasKey('partner_rate_cards',$body);
        $this->assertStringNotContainsString('token',json_encode($body));
        $this->actor([]);
        $this->getJson('/api/shipping-rate-workspace/commercial-readiness')->assertForbidden();
        $this->postJson('/api/shipping-rate-workspace/preview-draft',[])->assertForbidden();
    }

    public function test_approved_qa_configuration_becomes_public_without_promoting_demo_or_legacy_prices(): void
    {
        $this->travelTo(now()->setDate(2026,12,2));
        config(['cross_border.enabled'=>true,'cross_border.customer_billing_enabled'=>true]);
        // New identities only, in QA rollback transaction; no DEMO records are promoted.
        $service=\App\Models\CrossBorderService::findOrFail($this->service)->replicate();
        $service->forceFill(['code'=>'qa-commercial-normal','name'=>'QA commercial normal','is_demo'=>false])->save();
        $route=\App\Models\CrossBorderRoute::findOrFail($this->route)->replicate();
        $route->forceFill(['code'=>'qa-commercial-route','name'=>'QA commercial route','is_demo'=>false])->save();
        $oldOffering=\App\Models\PartnerServiceOffering::findOrFail($this->offering);
        $partner=\App\Models\LogisticsPartner::findOrFail($oldOffering->partner_id)->replicate();
        $partner->forceFill(['code'=>'qa-commercial-partner','name'=>'QA commercial partner','is_demo'=>false])->save();
        $offering=$oldOffering->replicate();
        $offering->forceFill(['service_id'=>$service->id,'route_id'=>$route->id,'partner_id'=>$partner->id])->save();
        $payload=$this->payload();
        $payload['service_id']=$service->id;$payload['route_id']=$route->id;$payload['effective_from']='2026-12-01';
        $draft=$this->postJson('/api/shipping-rate-workspace/preview-draft',$payload+['weight'=>10,'service_type'=>'consignment','delivery_method'=>'pickup'])
            ->assertOk()->assertJsonPath('eligible_catalogue',true)->assertJsonCount(0,'activation_warnings')->json();
        $saved=$this->postJson('/api/shipping-rate-workspace/save',$payload)->assertOk()->json();
        $payload['id']=$saved['id'];$payload['status']='active';
        $this->postJson('/api/shipping-rate-workspace/save',$payload)->assertOk();
        $public=$this->getJson('/customer-portal/public-pricing')->assertOk()->json();
        $option=collect($public['options'])->firstWhere('service_id',$service->id);
        $this->assertSame($saved['id'],$option['rate']['id']);
        $customer=$this->getJson('/customer-portal/public-pricing/estimate?'.http_build_query([
            'service_type'=>'consignment','weight_kg'=>10,'service_id'=>$service->id,'route_id'=>$route->id,'warehouse_id'=>$route->vn_warehouse_id,'delivery_method'=>'pickup'
        ]))->assertOk()->json();
        $this->assertSame($draft['known_total_vnd'],$customer['known_total_vnd']);
        if(getenv('EXPORT_COMMERCIAL_PREVIEW')==='1')file_put_contents(__DIR__.'/../../../.codex-artifacts/commercial-pricing/qa-activation-customer-match.json',json_encode([
            'qa_only'=>true,'database'=>'logistics_system_test:3311','approved_commercial_prices'=>false,
            'admin_preview'=>$draft,'customer_option'=>$option,'customer_quote'=>$customer,
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        $this->assertTrue((bool)\App\Models\CrossBorderService::findOrFail($this->service)->is_demo);
    }

    public function test_catalogue_preview_and_separately_approved_save_use_existing_tables_without_promoting_demo(): void
    {
        $input=['service_code'=>'qa-approved-normal','service_name'=>'QA approved standard','route_code'=>'QA-APPROVED-ROUTE',
            'route_name'=>'QA real route','cn_warehouse_id'=>DB::table('cross_border_routes')->where('id',$this->route)->value('cn_warehouse_id'),
            'vn_warehouse_id'=>DB::table('cross_border_routes')->where('id',$this->route)->value('vn_warehouse_id'),
            'partner_code'=>'QA-APPROVED-PARTNER','partner_name'=>'QA approved partner','eta_min_days'=>5,'eta_max_days'=>8];
        $tables=['cross_border_services','cross_border_routes','logistics_partners','partner_service_offerings','shipping_rates','orders','payment_vouchers'];
        $before=array_combine($tables,array_map(fn($t)=>DB::table($t)->count(),$tables));
        $this->postJson('/api/shipping-rate-workspace/preview-catalogue',$input)->assertOk()->assertJsonPath('write_performed',false);
        foreach($before as $t=>$n)$this->assertSame($n,DB::table($t)->count());
        $this->postJson('/api/shipping-rate-workspace/save-catalogue',$input)->assertUnprocessable();
        $saved=$this->postJson('/api/shipping-rate-workspace/save-catalogue',$input+['approved'=>true])->assertOk()->json();
        $this->assertSame($before['shipping_rates'],DB::table('shipping_rates')->count());
        $this->assertFalse((bool)\App\Models\CrossBorderService::findOrFail($saved['service_id'])->is_demo);
        $this->assertTrue((bool)\App\Models\CrossBorderService::findOrFail($this->service)->is_demo);
        $partnerId=DB::table('partner_service_offerings')->where('id',$saved['offering_id'])->value('partner_id');
        $fast=['service_code'=>'qa-approved-fast','service_name'=>'QA approved fast','eta_min_days'=>2,'eta_max_days'=>4,
            'existing_route_id'=>$saved['route_id'],'partner_id'=>$partnerId];
        $this->postJson('/api/shipping-rate-workspace/save-catalogue',$fast+['approved'=>true])->assertOk()->assertJsonPath('route_id',$saved['route_id']);
        $bad=$fast;$bad['existing_service_id']=$this->service;
        $this->postJson('/api/shipping-rate-workspace/preview-catalogue',$bad)->assertUnprocessable();
        config(['business.writes_enabled'=>false]);
        $this->postJson('/api/shipping-rate-workspace/save-catalogue',$fast+['approved'=>true])->assertStatus(423);
        config(['business.writes_enabled'=>true]);
        $this->actor(['shipping_rates.read']);
        $this->postJson('/api/shipping-rate-workspace/save-catalogue',$input+['approved'=>true])->assertForbidden();
    }

    public function test_workspace_separates_sources_and_blocks_unauthorized_costs(): void
    {
        $this->getJson('/api/shipping-rate-workspace')->assertOk()->assertJsonPath('can_cost', true)->assertJsonCount(2, 'partner');
        $this->actor(['shipping_rates.read', 'shipping_rates.update']);
        $this->getJson('/api/shipping-rate-workspace')->assertOk()->assertJsonPath('can_cost', false)->assertJsonCount(0, 'partner')->assertJsonCount(0, 'offerings');
        $this->postJson('/api/shipping-rate-workspace/save', ['kind' => 'partner'])->assertForbidden();
        $this->postJson('/api/shipping-rate-workspace/quote', ['service_id' => $this->service, 'route_id' => $this->route, 'weight' => 10, 'date' => '2026-12-02', 'offering_id' => $this->offering])->assertForbidden();
        $this->actor(['all'], 'china_warehouse_partner');
        $this->getJson('/api/shipping-rate-workspace')->assertForbidden();
        $this->actor([]);
        $this->getJson('/api/shipping-rate-workspace')->assertForbidden();
    }

    public function test_quote_boundaries_and_fast_and_standard_totals_without_writes(): void
    {
        $before = DB::table('payment_vouchers')->count();
        $expected = ['0.001' => 35, '5' => 175000, '5.001' => 175032, '10' => 335000, '20' => 655000, '20.001' => 655029, '50' => 1525000];
        foreach ($expected as $weight => $total) {
            $this->postJson('/api/shipping-rate-workspace/quote', [
                'service_id' => $this->service, 'route_id' => $this->route, 'weight' => $weight, 'date' => '2026-12-02'])->assertOk()->assertJsonPath('total', $total);
        }
        $this->postJson('/api/shipping-rate-workspace/quote', ['service_id' => $this->service, 'route_id' => $this->route, 'weight' => 0, 'date' => '2026-12-02'])->assertUnprocessable();
        $fast = DB::table('cross_border_services')->where('code', 'fast')->value('id');
        $this->postJson('/api/shipping-rate-workspace/quote', ['service_id' => $fast, 'route_id' => $this->route, 'weight' => 10, 'date' => '2026-12-02'])->assertOk()->assertJsonPath('total', 525000);
        $this->postJson('/api/shipping-rate-workspace/quote', ['service_id' => $this->service, 'route_id' => $this->route, 'weight' => 10, 'date' => '2026-12-02', 'offering_id' => $this->offering])->assertOk()->assertJsonPath('comparison.cost', '210000')->assertJsonPath('comparison.difference', '125000');
        $this->assertSame($before, DB::table('payment_vouchers')->count());
    }

    public function test_create_update_partner_cards_and_reject_invalid_ranges_and_overlap(): void
    {
        $payload = $this->payload();
        $created = $this->postJson('/api/shipping-rate-workspace/save', $payload)->assertOk()->assertJsonCount(3, 'details')->json();
        $this->postJson('/api/shipping-rate-workspace/save', $payload)->assertOk()->assertJsonPath('id', $created['id']);
        $this->assertSame(1, ShippingRate::where('name', 'QA version')->count());
        $this->postJson('/api/shipping-rate-workspace/save', $payload + ['id' => $created['id']])->assertOk();
        foreach ([0, 4, 5.002] as $invalid) {
            $bad = $payload;
            $bad['details'][1]['min_weight'] = $invalid;
            $this->postJson('/api/shipping-rate-workspace/save', $bad)->assertUnprocessable();
        }
        $overlap = $payload;
        $overlap['status'] = 'active';
        $overlap['effective_from'] = '2026-12-02';
        $this->postJson('/api/shipping-rate-workspace/save', $overlap)->assertUnprocessable();
        $cost = $payload;
        $cost['kind'] = 'partner';
        $cost['offering_id'] = $this->offering;
        foreach ($cost['details'] as $i => &$band) {
            $band['min_weight'] = [0, 5, 20][$i];
        } unset($band);
        $card = $this->postJson('/api/shipping-rate-workspace/save', $cost)->assertOk()->assertJsonPath('kind', 'partner')->json();
        $this->postJson('/api/shipping-rate-workspace/save', $cost + ['id' => $card['id']])->assertOk();
    }

    public function test_active_prices_and_legacy_are_immutable_and_future_version_preserves_tiers(): void
    {
        $source = ShippingRate::where('cross_border_service_id', $this->service)->firstOrFail();
        $tiers = DB::table('shipping_rate_details')->where('rate_id', $source->id)->get()->toJson();
        $this->postJson('/api/shipping-rate-workspace/save', $this->payload() + ['id' => $source->id])->assertConflict();
        $version = $this->payload();
        $version['source_id'] = $source->id;
        $version['status'] = 'active';
        $version['effective_from'] = now('Asia/Ho_Chi_Minh')->addYears(2)->toDateString();
        $this->postJson('/api/shipping-rate-workspace/save', $version)->assertOk();
        $this->postJson('/api/shipping-rate-workspace/save', $version)->assertOk();
        $this->assertSame($tiers, DB::table('shipping_rate_details')->where('rate_id', $source->id)->get()->toJson());
        $this->assertSame(1, ShippingRate::where('name', 'QA version')->count());
        $legacy = ShippingRate::create(['name' => 'QA legacy', 'valid_from' => '2026-01-01', 'valid_to' => '2027-01-01', 'status' => 'active']);
        $this->postJson('/api/shipping-rate-workspace/deactivate', ['kind' => 'retail', 'id' => $legacy->id])->assertConflict();
        try {
            app(ShippingRateService::class)->update($legacy->id, ['name' => 'Changed']);
            $this->fail('Legacy must be protected through GraphQL service too');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_new_version_and_rejected_edits_preserve_issued_package_and_snapshot(): void
    {
        $source = ShippingRate::where('cross_border_service_id', $this->service)->firstOrFail();
        $quote = app(ShippingRateService::class)->calculateCrossBorderFee(BigDecimal::of(10), $this->service, $this->route, ['date' => '2026-12-02']);
        $customer = Customer::create(['code' => 'QA-RATE-HISTORY', 'name' => 'QA History', 'phone' => '0900000000']);
        $order = Order::create(['order_code' => 'QA-RATE-HISTORY', 'customer_id' => $customer->id]);
        $cn = DB::table('cn_warehouses')->where('code', 'QC')->value('id');
        $vn = DB::table('vn_warehouses')->where('code', 'VN')->value('id');
        $china = CnPackage::create(['warehouse_id' => $cn, 'order_id' => $order->id, 'tracking_number' => 'QA-RATE-HISTORY', 'weight' => 10, 'status' => 'matched']);
        $batch = CnBatch::create(['batch_code' => 'QA-RATE-HISTORY', 'warehouse_id' => $cn, 'shipping_type' => 'normal', 'status' => 'arrived_vn']);
        $receipt = VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $vn, 'batch_code' => $batch->batch_code, 'status' => 'confirmed']);
        $package = VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $china->id, 'tracking_number_snapshot' => $china->tracking_number, 'actual_weight' => 10]);
        $voucher = PaymentVoucher::create(['voucher_code' => 'QA-RATE-HISTORY', 'customer_id' => $customer->id, 'subtotal' => 335000, 'total_amount' => 335000, 'status' => 'waiting_payment']);
        $row = PaymentVoucherPackage::create(['payment_voucher_id' => $voucher->id, 'vn_package_id' => $package->id, 'order_id' => $order->id,
            'shipping_rate_id' => $source->id, 'shipping_rate_detail_id' => $quote['detail']->id, 'service_code_snapshot' => 'normal',
            'chargeable_weight' => 10, 'unit_price' => 33500, 'price_type' => 'progressive', 'shipping_fee' => 335000, 'total_amount' => 335000]);
        $item = PaymentVoucherItem::create(['payment_voucher_id' => $voucher->id, 'item_type' => 'weight_fee', 'description' => 'QA issued history',
            'quantity' => 1, 'unit_price' => 335000, 'amount' => 335000, 'reference_type' => 'PaymentVoucherPackage', 'reference_id' => $row->id, 'metadata' => ['cross_border_rate' => $quote['rate_snapshot']]]);
        $before = [$voucher->fresh()->getAttributes(), $row->fresh()->getAttributes(), $item->fresh()->getAttributes()];
        DB::table('shipping_rates')->where('id', $source->id)->update(['status' => 'inactive']);
        $this->postJson('/api/shipping-rate-workspace/save', $this->payload() + ['id' => $source->id])->assertConflict();
        $this->postJson('/api/shipping-rate-workspace/deactivate', ['kind' => 'retail', 'id' => $source->id])->assertConflict();
        $new = $this->payload();
        $new['source_id'] = $source->id;
        $new['status'] = 'active';
        $new['effective_from'] = now('Asia/Ho_Chi_Minh')->addYears(2)->toDateString();
        $this->postJson('/api/shipping-rate-workspace/save', $new)->assertOk();
        $this->assertSame($before, [$voucher->fresh()->getAttributes(), $row->fresh()->getAttributes(), $item->fresh()->getAttributes()]);
        $this->assertTrue(DB::table('shipping_rate_details')->where('id', $quote['detail']->id)->exists());
    }

    public function test_missing_service_price_never_falls_back_and_whole_weight_uses_matching_tier(): void
    {
        DB::table('shipping_rates')->where('cross_border_service_id', $this->service)->update(['calculation_method' => 'whole_weight']);
        $this->postJson('/api/shipping-rate-workspace/quote', ['service_id' => $this->service, 'route_id' => $this->route, 'weight' => 10, 'date' => '2026-12-02'])->assertOk()->assertJsonPath('total', 320000);
        DB::table('shipping_rates')->where('cross_border_service_id', $this->service)->update(['status' => 'inactive']);
        $this->postJson('/api/shipping-rate-workspace/quote', ['service_id' => $this->service, 'route_id' => $this->route, 'weight' => 10, 'date' => '2026-12-02'])->assertUnprocessable()->assertJsonFragment(['message' => 'Chưa có bảng giá khả dụng khớp dịch vụ và tuyến Trung–Việt.']);
    }
}
