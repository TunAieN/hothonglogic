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

class ConsignmentVasFoundationTest extends TestCase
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
        if (! DB::table('cross_border_routes')->where('code', 'QC-HN-01')->exists()) {
            $this->seed(CrossBorderFoundationSeeder::class);
        }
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
        $role = Role::create(['name' => 'Consignment QA '.Str::random(8), 'permissions' => ['orders.read', 'orders.update', 'cn_packages.update']]);
        $this->actor = User::query()->create(['name' => 'QA Consignment', 'email' => Str::uuid().'@qa.test', 'password' => 'warehouse-fixture-password', 'role_id' => $role->id, 'status' => 'active']);
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('newServiceMeasurementKinds')]
    public function test_new_tariffs_bind_each_service_input_and_require_final(array $codes, string $woodTariff): void
    {
        $order = $this->order();
        $tariffs = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/vas-base-increment-proposals.json'), true, flags: JSON_THROW_ON_ERROR);
        $requests = [];
        foreach ($codes as $code) {
            $service = DB::table('fee_services')->where('code', $code)->value('id');
            $card = FeeRateCard::where('service_id', $service)->where('status', 'draft')->firstOrFail();
            $rules = $tariffs[$code === 'WOOD_PACKING' ? $woodTariff : 'SHOCK_PROTECTION_KG'];
            $card->update(['quantity_rules' => json_encode($rules), 'status' => 'published', 'effective_from' => now()->subDay()]);
            $requests[$code] = app(ValueAddedService::class)->request($order->id, [
                'service_id' => $service, 'rate_card_id' => $card->id, 'scope' => 'order', 'item_ids' => [],
                'consent_evidence' => 'QA chấp thuận đúng một phương pháp và bảng giá.'], $this->account->id, null);
        }
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $this->verify($package);
        $initial = $this->measure($package, 'initial', '2');
        $engine = app(ValueAddedService::class);
        $prior = $initial;
        foreach ($codes as $index => $code) {
            $task = OrderServiceTask::where('request_id', $requests[$code]->id)->where('cn_package_id', $package->id)->sole();
            $input = ['quantity' => 1, 'evidence' => ['qa-before-after-parcel'], 'note' => 'QA confirmed actual physical work'];
            $done = $engine->complete($task->id, $this->actor->id, $input);
            $this->assertSame($prior->id, $done->calculation_snapshot['measurement_id']);
            $this->assertSame(1, (int) $done->actual_quantity);
            $expected = $code === 'SHOCK_PROTECTION' ? 33440 : ($woodTariff === 'WOOD_PACKING_M3' ? 70000 : ($index ? 77000 : 73500));
            $this->assertSame($expected, $done->amount_vnd);
            $this->assertSame($done->id, $engine->complete($task->id, $this->actor->id, $input)->id);
            try { $this->measure($package, 'final', '6'); $this->fail('Missing after-service measurements accepted.'); }
            catch (HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
            $stage = $code === 'SHOCK_PROTECTION' ? 'after_shock' : 'after_wood';
            $measurementInput = ['idempotency_key' => (string) Str::uuid(), 'stage' => $stage,
                'service_task_id' => $task->id, 'weight_kg' => '3', 'length_cm' => '10', 'width_cm' => '20',
                'height_cm' => '30', 'reason' => 'QA after physical service'];
            $prior = app(ConsignmentReceiving::class)->measure($package->id, $this->actor->id, $measurementInput);
            $this->assertSame($prior->id, app(ConsignmentReceiving::class)->measure($package->id, $this->actor->id, $measurementInput)->id);
        }
        $final = $this->measure($package, 'final', '6');
        $this->assertSame('2.000000000', $initial->fresh()->weight_kg);
        $this->assertSame(6.0, $package->fresh()->weight);
        $this->assertSame('done', app(ConsignmentReceiving::class)->finish($package->id, $this->actor->id)['status']);
        $this->assertSame($final->id, app(ConsignmentReceiving::class)->packageState($order->fresh(), $package->id)['final']->id);
        if ($codes === ['SHOCK_PROTECTION', 'WOOD_PACKING'] && $woodTariff === 'WOOD_PACKING_KG') {
            config(['cross_border.customer_billing_enabled' => true]);
        $vn = $this->receiveAtVietnam($package, 6, function ($taxBatch) {
        $taxBatch->forceFill(['tax_confirmation_required' => true, 'status' => 'exporting',
            'journey_status' => 'import_customs_processing', 'departed_at' => now()->subHour()])->save();
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions,
            'cn_batches.read', 'cn_batches.journey_read', 'cn_batches.journey_update', 'cn_batches.customs_import', 'cn_batches.tax_read']]);
        $actor = $this->actor->fresh();
        $this->actingAs($actor, 'api');
        $tax = app(\App\Services\Warehouses\China\ImportTaxEstimate::class);
        $view = $tax->view($taxBatch);
        $tax->save($taxBatch, $actor, ['request_key' => (string) Str::uuid(), 'version' => $view['version'],
            'cargo_token' => $view['cargo_token'], 'items' => array_map(fn ($row) => [
                'id' => $row['id'], 'customs_value' => '100000', 'duty_rate' => '10', 'vat_rate' => '10',
                'unsupported' => false, 'note' => 'QA synthetic tax basis'], $view['goods'])]);
        $savedTax = $tax->view($taxBatch);
        app(\App\Services\Warehouses\China\BatchJourney::class)->transition($taxBatch->id, [
            'request_key' => (string) Str::uuid(), 'expected_status' => 'import_customs_processing',
            'next_status' => 'import_customs_cleared', 'occurred_at' => now()->toIso8601String(),
            'source' => 'partner_notification', 'reference' => 'QA-NO-DEPOSIT-TAX',
            'return_occurred_at' => now()->toIso8601String()], $actor);
        $this->assertSame('estimated', $tax->view($taxBatch)['status']);
        $taxBatch->forceFill(['status' => 'arrived_vn'])->save();
        $confirmation = [
            'customs_record_id' => $tax->view($taxBatch)['customs_record_id'], 'request_key' => (string) Str::uuid(),
            'tax_reconciled' => '1', 'tax_obligation' => 'fulfilled',
            'tax_version' => $savedTax['version'], 'cargo_token' => $savedTax['cargo_token']];
        $url = '/api/cn-batches/'.$taxBatch->id.'/import-tax/confirm';
        $this->postJson($url, $confirmation)->assertOk()->assertJsonPath('status', 'confirmed');
        $this->postJson($url, $confirmation)->assertOk();
        $this->postJson($url, [...$confirmation, 'request_key' => (string) Str::uuid()])->assertConflict();
        });
            $this->actor->role->update(['permissions' => [...$this->actor->role->permissions, 'payment_vouchers.create', 'payment_vouchers.read']]);
            $this->actingAs($this->actor->fresh(), 'api');
            $payments = app(\App\Services\Payments\PaymentVoucherService::class);
            $preview = $payments->preview(['package_ids' => [$vn->id]]);
            $this->assertSame(110440, (int) $preview['vas_total']);
            $this->assertSame(0, (int) $preview['deposit_applied']);
            $this->assertSame(0, (int) $preview['product_total']);
            $this->assertGreaterThan(0, $preview['import_duty_total']);
            $this->assertGreaterThan(0, $preview['import_vat_total']);
            $this->assertGreaterThan(0, $preview['weight_shipping_total']);
            $voucher = $payments->create(['package_ids' => [$vn->id], 'request_uuid' => (string) Str::uuid(),
                'delivery_method' => 'pickup_at_warehouse', 'vn_warehouse_id' => $vn->receipt->vn_warehouse_id,
                'payment_method_expected' => 'cash', 'customs_tax_quote_hash' => $preview['customs_tax_quote_hash'],
                'storage_quote_hash' => $preview['storage_quote_hash']]);
            $this->assertSame((int) $preview['total_amount'], (int) $voucher->total_amount);
            $this->assertSame(110440, (int) $voucher->items()->where('item_type', 'vas_fee')->sum('amount'));
        }

    }

    public static function newServiceMeasurementKinds(): array
    {
        return [
            'shock_only' => [['SHOCK_PROTECTION'], 'WOOD_PACKING_KG'],
            'wood_kg_only' => [['WOOD_PACKING'], 'WOOD_PACKING_KG'],
            'wood_m3_only' => [['WOOD_PACKING'], 'WOOD_PACKING_M3'],
            'both_kg' => [['SHOCK_PROTECTION', 'WOOD_PACKING'], 'WOOD_PACKING_KG'],
            'both_m3' => [['SHOCK_PROTECTION', 'WOOD_PACKING'], 'WOOD_PACKING_M3'],
        ];
    }

    public static function vas03PackingConfigurations(): array
    {
        return self::packingConfigurations() + ['split packages' => [['SHOCK_PROTECTION', 'WOOD_PACKING'], true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vas03PackingConfigurations')]
    public function test_vas03_new_customer_prefers_initial_tariffs_and_completes_physical_work(array $codes, bool $split = false): void
    {
        config(['consignment.enabled' => true]);
        $factory = app(ValueAddedService::class);
        $rates = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/vas-base-increment-proposals.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['SHOCK_PROTECTION' => ['SHOCK_PROTECTION_KG'], 'WOOD_PACKING' => ['WOOD_PACKING_KG', 'WOOD_PACKING_M3']] as $code => $methods) {
            $service = DB::table('fee_services')->where('code', $code)->value('id');
            DB::table('fee_services')->where('id', $service)->update(['is_active' => true]);
            FeeRateCard::where('service_id', $service)->where('status', 'published')->update(['status' => 'retired']);
            $version = (int) FeeRateCard::where('service_id', $service)->max('version');
            foreach ($methods as $method) {
                $rules = array_replace($rates[$method], ['measurement_basis' => 'initial']);
                FeeRateCard::create(['service_id'=>$service, 'name'=>'VAS03 QA '.$method, 'version'=>++$version,
                    'status'=>'published', 'calculation_method'=>'quantity_rules','quantity_rules'=>json_encode($rules,JSON_THROW_ON_ERROR),
                    'approved_at'=>now()->subMinute(), 'effective_from'=>now()->subDay()]);
            }
        }
        $offers = collect(\App\Services\Orders\ValueAddedCatalogue::enrollmentOffers($factory->catalogue()))->keyBy('code');
        $this->assertCount(2, $offers);
        $input = $this->input();
        $input['terms_version'] = \App\Services\Orders\ValueAddedCatalogue::ENROLLMENT_TERMS;
        if ($split) {
            foreach ($input['items'] as &$item) {
                $item['trackings'][0]['code'] = 'VAS03-'.Str::uuid();
            }
            unset($item);
        }
        $input['services'] = array_map(fn ($code) => [
            'service_id'=>$offers[$code]['service_id'], 'rate_card_id'=>$offers[$code]['rate_card_id'],
            'offer_fingerprint'=>$offers[$code]['offer_fingerprint'], 'scope'=>'items', 'item_ids'=>[],
            'item_positions'=>$split ? [array_search($code, $codes, true)] : [0,1,2], 'consent_evidence'=>'QA đã đọc và chấp thuận biểu phí đăng ký.',
        ], $codes);
        if ($codes) {
            $stale = $input;
            $stale['services'][0]['offer_fingerprint'] = str_repeat('1', 64);
            $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$this->account->password)]);
            $this->postJson('/customer-portal/consignments', $stale)->assertConflict();
            $this->postJson('/customer-portal/consignments', array_replace($input, ['terms_version' => 'consignment-v1']))->assertConflict();
        }
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $requests = OrderServiceRequest::where('order_id', $order->id)->get()->keyBy(fn ($r) => $r->price_snapshot['code']);
        $this->assertCount(count($codes), $requests);
        $this->assertSame($input['terms_version'], $order->consignmentDetail->terms_version);
        foreach ($codes as $code) {
            $card = $requests[$code]->price_snapshot;
            $this->assertSame($offers[$code]['offer_fingerprint'], \App\Services\Finance\FinancialCommandService::hash($card));
            $this->assertSame('initial', $card['rules']['measurement_basis']);
            $this->assertSame((int) $this->account->id,(int) $requests[$code]->requested_by_account_id);
        }
        if ($split) {
            $items = $order->items()->orderBy('id')->pluck('id');
            $packages = $items->map(fn ($id) => $this->package($order, [$id => 5]));
            $this->assertSame((int) $packages[0]->id, (int) $requests['SHOCK_PROTECTION']->tasks()->sole()->cn_package_id);
            $this->assertSame((int) $packages[1]->id, (int) $requests['WOOD_PACKING']->tasks()->sole()->cn_package_id);
            $this->assertFalse(OrderServiceTask::where('cn_package_id', $packages[2]->id)->exists());
            return;
        }
        $tracking = $order->orderTrackings()->sole();
        $p = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(),5));
        $p->update(['order_tracking_id'=>$tracking->id, 'tracking_number'=>$tracking->tracking_number,
            'weight'=>'5','actual_length'=>'5','actual_width'=>'5','actual_height'=>'5']);
        $this->verify($p);
        $receiving = app(ConsignmentReceiving::class);
        $warehouse = $order->consignmentDetail;
        $warehouse->update(['warehouse_snapshot'=>[...$warehouse->warehouse_snapshot,'finance_hold'=>true]]);
        config(['consignment.pilot.enabled'=>true, 'consignment.pilot.staff_id'=>$this->actor->id,
            'consignment.pilot.customer_id'=>$this->customer->id,'consignment.pilot.cn_warehouse_id'=>$this->cn]);
        \App\Models\AuditLog::create(['action'=>\App\Services\Orders\ConsignmentPilot::WAREHOUSE_WORK_APPROVED,
            'entity_type'=>'CnPackage','entity_id'=>$p->id,'created_at'=>now(),'after_data'=>[
            'order_id'=>$order->id,'warehouse_id'=>$this->cn,'actor_id'=>$this->actor->id,'warehouse_work_only'=>true,
            'approval_reference'=>'VAS03 QA scoped warehouse work']]);
        $this->assertEquals(5, CnPackageMeasurement::where('cn_package_id',$p->id)->where('stage','initial')->sole()->weight_kg);
        $expectedFees = ['SHOCK_PROTECTION'=>49280,'WOOD_PACKING'=>84000];
        foreach ($codes as $code) {
            $task = $requests[$code]->tasks()->sole();
            $proof = ['quantity'=>1,'evidence'=>['vas03-qa-proof'],'note'=>'VAS03 QA thực hiện đúng biểu phí đã chấp thuận.'];
            $done = $factory->recordHeldWarehouseWork($task->id,$this->actor->id,$proof);
            $this->assertSame('completed',$done->status);
            $this->assertSame($expectedFees[$code],$done->amount_vnd);
            $this->assertSame('initial',$done->calculation_snapshot['measurement_stage']);
            $this->assertSame($proof['evidence'],$done->evidence);
            $this->assertSame($done->id,$factory->recordHeldWarehouseWork($task->id,$this->actor->id,$proof)->id);
            $this->assertNull(app(\App\Services\Fees\ConsignmentPriceConsent::class)->adminView($order->fresh(),$requests[$code],$done,$this->actor->id));
        }
        if (in_array('WOOD_PACKING',$codes,true)) {
            try {
                $receiving->finish($p->id,$this->actor->id);
                $this->fail('Cần số đo sau đóng gỗ.');
            } catch (HttpException $exception) {
                $this->assertSame(422,$exception->getStatusCode());
            }
            $receiving->measure($p->id,$this->actor->id,['idempotency_key'=>(string) Str::uuid(),'stage'=>'after_wood',
                'service_task_id'=>$requests['WOOD_PACKING']->tasks()->sole()->id,'weight_kg'=>'6',
                'length_cm'=>'6','width_cm'=>'6','height_cm'=>'6','reason'=>'QA cân sau đóng gỗ']);
        }
        $this->assertSame('done',$receiving->finish($p->id,$this->actor->id)['status']);
        $this->assertSame(in_array('WOOD_PACKING',$codes,true) ? ['initial','after_wood','final'] : ['initial','final'],
            CnPackageMeasurement::where('cn_package_id',$p->id)->orderBy('id')->pluck('stage')->all());
        $this->assertSame(count($codes), \App\Models\AuditLog::where('action','vas_cost_calculated_finance_held')->where('entity_id',$order->id)->count());
        $this->assertDatabaseMissing('order_service_charges',['order_id'=>$order->id]);
        $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
        $this->assertTrue(\App\Services\Orders\ConsignmentPilot::financeHeld($order->fresh()));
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

    public function test_customer_consignment_delivery_address_is_owned_and_saved_as_an_independent_snapshot(): void
    {
        config(['consignment.enabled' => true]);
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $url = '/customer-portal/consignments';
        $input = $this->input();
        $legacy = $input;
        unset($legacy['customer_address_id']);
        $this->postJson($url, $legacy)->assertUnprocessable()->assertJsonValidationErrors('customer_address_id');
        $foreign = Customer::create(['code' => 'QA-'.Str::random(12), 'name' => 'QA other customer', 'phone' => '0900000001', 'status' => 'active']);
        $other = $this->address->replicate()->fill(['customer_id' => $foreign->id]);
        $other->save();
        $this->postJson($url, array_replace($input, ['customer_address_id' => $other->id]))->assertUnprocessable();
        $id = $this->postJson($url, $input)->assertOk()->json('order.id');
        $order = Order::findOrFail($id);
        $this->assertSame(0, $order->deliveryRequests()->count());
        $this->address->update(['full_address' => 'Edited QA address', 'is_default' => false]);
        $this->address->delete();
        $state = $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('delivery_address.full_address', 'QA fixture, Hà Nội')
            ->assertJsonPath('delivery_address.source_customer_address_id', $input['customer_address_id'])->json('progress');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('order.id', $id);
        $this->getJson($url.'?search='.urlencode($order->order_code))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('stats.total', 1)->assertJsonPath('data.0.progress.tracking_total', $state['tracking_total']);
        $legacy['idempotency_key'] = (string) Str::uuid();
        $legacy['items'] = $this->input()['items'];
        $old = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $legacy);
        $this->getJson($url.'/'.$old->id)->assertOk()->assertJsonPath('delivery_address', null);
    }

    public function test_purchase_warehouse_workspace_requires_received_packages_inside_the_actors_scope(): void
    {
        $this->actor->role->update(['permissions' => ['orders.read', 'cn_packages.read']]);
        $this->actingAs($this->actor, 'api');
        $other = \App\Models\CnWarehouse::create(['code' => 'QA-'.Str::random(10), 'name' => 'Other QA warehouse', 'status' => 'active']);
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn]]]);
        $order = Order::create([
            'order_code' => 'QA-PURCHASE-'.Str::uuid(),
            'customer_id' => $this->customer->id,
            'status' => 'receiving',
        ]);
        $this->assertNull($order->fresh()->service_order_kind);

        $list = '/api/consignment-operations?'.http_build_query(['kind' => 'purchase', 'search' => $order->order_code]);
        $detail = '/api/consignment-operations/orders/'.$order->id;
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($detail)->assertForbidden();

        $package = CnPackage::create([
            'order_id' => $order->id, 'warehouse_id' => $this->cn, 'tracking_number' => 'QA-'.Str::uuid(),
            'received_at' => now()->subMinute(), 'weight' => 5, 'status' => 'matched',
        ]);
        $this->getJson($list)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order->id);
        $this->getJson($detail)->assertOk()->assertJsonPath('order.cn_packages.0.id', $package->id);

        $order->forceFill(['service_order_kind' => 'purchase'])->save();
        $this->getJson($list)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($detail)->assertOk();

        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$other->id]]]);
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($detail)->assertForbidden();

        CnPackage::create([
            'order_id' => $order->id, 'warehouse_id' => $other->id, 'tracking_number' => 'QA-'.Str::uuid(),
            'received_at' => now()->subMinute(), 'weight' => 5, 'status' => 'matched',
        ]);
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($detail)->assertForbidden();

        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn, $other->id]]]);
        $this->getJson($list)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($detail)->assertOk()->assertJsonCount(2, 'order.cn_packages');
    }

    public function test_legacy_receiving_cannot_write_consignment_outside_actor_warehouse(): void
    {
        $order = $this->order();
        $item = $order->items()->firstOrFail();
        $tracking = app(\App\Services\Orders\ConsignmentTracking::class)->replace($order, [
            'reason' => 'QA khai báo vận đơn kiểm tra phân quyền kho.',
            'trackings' => [['tracking_number' => 'QA-ACCESS-'.Str::random(15), 'items' => [['order_item_id' => $item->id, 'quantity' => 5]]]],
        ], $this->account->id, null)[0];
        $this->actor->role->update(['permissions' => ['orders.read', 'orders.update', 'cn_packages.read', 'cn_packages.create', 'cn_packages.update', 'cn_packages.delete', 'cn_packages.inspect']]);
        $this->actor->update(['department' => 'china_warehouse']);
        $this->actingAs($this->actor, 'api');
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn + 1000000]]]);
        $before = CnPackage::count();
        try {
            app(\App\GraphQL\Resolvers\CnPackageResolver::class)->create(null, ['input' => [
                'warehouse_id' => $this->cn, 'receiver_user_id' => $this->actor->id,
                'tracking_number' => $tracking['tracking_number'], 'weight' => 5, 'received_at' => now()->subMinute()->toISOString(),
            ]]);
            $this->fail('An actor assigned to another warehouse received a consignment parcel.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame($before, CnPackage::count());
        $this->assertSame(0, $order->cnPackages()->count());
        $preview = app(\App\GraphQL\Resolvers\CnPackageResolver::class)->trackingInputValidation(null, ['tracking_number' => $tracking['tracking_number']]);
        $this->assertFalse($preview['valid']);
        $this->assertSame('CN_PACKAGE_WAREHOUSE_FORBIDDEN', $preview['code']);
        $this->assertArrayNotHasKey('order_code', $preview);
        $expectedInbound = app(\App\GraphQL\Resolvers\CnExpectedInboundResolver::class)->list(null, ['filter' => ['search' => $order->order_code]]);
        $this->assertSame(0, $expectedInbound['summary']['tracking_count']);

        $unmatched = CnPackage::create(['warehouse_id' => $this->cn, 'tracking_number' => 'UNMATCHED-'.Str::random(12),
            'weight' => 5, 'received_at' => now()->subMinute(), 'status' => 'unmatched', 'note' => 'QA handover']);
        try {
            app(\App\GraphQL\Resolvers\CnPackageResolver::class)->update(null, ['id' => $unmatched->id, 'input' => ['reconciliation' => [
                'original_tracking_number' => $unmatched->tracking_number, 'original_note' => 'QA handover',
                'verified_tracking_number' => $tracking['tracking_number'], 'reason' => 'QA verified handover',
            ]]]);
            $this->fail('Out-of-warehouse reconciliation linked a consignment.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertNull($unmatched->fresh()->order_id);
        $this->assertSame($unmatched->tracking_number, $unmatched->fresh()->tracking_number);

        $other = \App\Models\CnWarehouse::create(['code' => 'QA-'.Str::random(10), 'name' => 'Other QA warehouse', 'status' => 'active']);
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn, $other->id]]]);
        try {
            app(\App\GraphQL\Resolvers\CnPackageResolver::class)->create(null, ['input' => [
                'warehouse_id' => $other->id, 'receiver_user_id' => $this->actor->id,
                'tracking_number' => $tracking['tracking_number'], 'weight' => 5, 'received_at' => now()->subMinute()->toISOString(),
            ]]);
            $this->fail('Receiving ignored the declared consignment warehouse.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertSame(0, $order->cnPackages()->count());

        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn]]]);
        $package = app(\App\GraphQL\Resolvers\CnPackageResolver::class)->create(null, ['input' => [
            'warehouse_id' => $this->cn, 'receiver_user_id' => $this->actor->id,
            'tracking_number' => $tracking['tracking_number'], 'weight' => 5, 'received_at' => now()->subMinute()->toISOString(),
        ]]);
        $this->assertSame($order->id, $package->order_id);
        $this->assertTrue(app(\App\GraphQL\Resolvers\CnPackageResolver::class)->list()->whereKey($package->id)->exists());
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn + 1000000]]]);
        $resolver = app(\App\GraphQL\Resolvers\CnPackageResolver::class);
        $this->assertFalse($resolver->list()->whereKey($package->id)->exists(), 'The legacy list leaked an out-of-warehouse consignment.');
        try {
            $resolver->show(null, ['id' => $package->id]);
            $this->fail('The legacy detail leaked an out-of-warehouse consignment.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            $this->assertSame(CnPackage::class, $exception->getModel());
        }
        foreach (['show', 'inspectionReview'] as $method) {
            try {
                app(\App\GraphQL\Resolvers\CnTrackingPurchaseLinkResolver::class)->{$method}(null, ['package_id' => $package->id]);
                $this->fail('A legacy purchase/inspection view leaked an out-of-warehouse consignment.');
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
                $this->assertSame(CnPackage::class, $exception->getModel());
            }
        }
        $preview = $resolver->trackingInputValidation(null, ['tracking_number' => $tracking['tracking_number']]);
        $this->assertFalse($preview['valid']);
        $this->assertArrayNotHasKey('order_code', $preview);
        $this->assertSame([], $resolver->reconciliationOrders(null, ['search' => $order->order_code]));
        $this->postJson('/graphql', [
            'query' => 'mutation($input: CreateCnPackageInput!) { createCnPackage(input: $input) { id } }',
            'variables' => ['input' => ['warehouse_id' => (string) $this->cn, 'receiver_user_id' => (string) $this->actor->id,
                'tracking_number' => $tracking['tracking_number'], 'weight' => 5, 'status' => 'matched', 'received_at' => now()->subMinute()->format('Y-m-d H:i:s')]],
        ])->assertOk()->assertJsonPath('errors.0.extensions.status', 403)
            ->assertJsonPath('errors.0.extensions.code', 'CN_PACKAGE_WAREHOUSE_FORBIDDEN')
            ->assertJsonPath('errors.0.message', 'Bạn không được phân công kho này.')
            ->assertJsonPath('data.createCnPackage', null);
        foreach ([
            fn () => $resolver->update(null, ['id' => $package->id, 'input' => ['note' => 'Unauthorized update']]),
            fn () => $resolver->confirmItems(null, ['package_id' => $package->id, 'inspection_note' => 'Unauthorized inspection']),
            fn () => $resolver->delete(null, ['id' => $package->id]),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Out-of-warehouse consignment write was allowed.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertNotNull($package->fresh());
        $this->assertNull($package->fresh()->note);
        $this->assertSame(0, $package->packageItems()->count());
    }

    public static function customsBatchKinds(): array
    {
        return ['consignment' => [false], 'mixed_customers_purchase_and_consignment' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('customsBatchKinds')]
    public function test_customs_journey_through_real_dispatch_and_vietnam_receiving(bool $mixed): void
    {
        [$order, $package] = $this->depositReady();
        $this->customer->vipTier->update(['base_deposit_percent' => '0.00']);
        $deposit = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $deposit->quote($order);
        $deposit->confirmZeroDeposit($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        $this->actor->role->update(['permissions' => ['orders.read', 'orders.update', 'cn_packages.update', 'cn_batches.read', 'cn_batches.create',
            'cn_batches.update', 'cn_batches.dispatch', 'cn_batches.journey_read', 'cn_batches.journey_update', 'cn_batches.customs_export', 'cn_batches.customs_import']]);
        $actor = $this->actor->fresh();
        $this->actingAs($actor, 'api');
        $packages = collect([$package->fresh()]);
        $shipping = app(\App\Services\Orders\CrossBorderShipping::class);
        $offering = $shipping->offerings()->with('route')->where('route_id', $this->route)->where('service_id', $this->service)->firstOrFail();
        if ($mixed) {
            $customer = Customer::create(['code' => 'CUSTOMS-MIX-'.Str::random(12), 'name' => 'QA mixed purchase customer', 'phone' => '0900000092', 'status' => 'active']);
            $purchase = Order::create(['order_code' => 'CJ-PURCHASE-'.Str::random(12), 'customer_id' => $customer->id, 'status' => 'receiving', 'total_amount' => 50]);
            $item = $purchase->items()->create(['product_name' => 'QA mixed purchase item', 'quantity' => 1, 'price_cny' => 50]);
            $shipping->requestSelection($purchase, null, ['cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route], $actor->id);
            $tracking = \App\Models\OrderTracking::create(['order_id' => $purchase->id, 'tracking_number' => 'CUSTOMS-MIX-'.Str::upper(Str::random(12)), 'status' => 'shipped']);
            $tracking->trackingItems()->create(['order_item_id' => $item->id, 'quantity' => 1]);
            $purchasePackage = $this->package($purchase, [$item->id => 1]);
            $purchasePackage->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number,
                'weight' => 5, 'actual_length' => 10, 'actual_width' => 20, 'actual_height' => 30]);
            $packages->push($purchasePackage->fresh());
        }
        $resolver = app(\App\GraphQL\Resolvers\CnBatchResolver::class);
        $batch = $resolver->addPackages(null, ['input' => ['cn_package_ids' => $packages->pluck('id')->all(), 'cross_border_offering_id' => $offering->id]]);
        $review = $resolver->dispatchReview(null, ['id' => $batch->id]);
        $fields = ['destination_warehouse_id' => $batch->destination_warehouse_id, 'shipping_type' => 'normal', 'packaging_type' => 'carton',
            'transport_container_count' => $packages->count(), 'actual_batch_weight' => $packages->sum('weight'), 'package_material_weight' => 0,
            'actual_length' => 40, 'actual_width' => 40, 'actual_height' => 40, 'packing_confirmation_reason' => 'QA operations confirmed physical handover',
            'carrier_name' => 'QA customs carrier', 'departed_at' => now()->subMinute()->utc()->toDateTimeString(), 'expected_arrival_at' => now()->addDay()->utc()->toDateTimeString()];
        $revision = 0;
        foreach ([1, 2, 3] as $step) {
            $saved = $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => ['expected_revision' => $revision,
                'review_version' => $review['version'], 'reviewed_package_ids' => $packages->pluck('id')->all(),
                'review_checks' => ['reviewedList', 'reviewedIssues', 'reviewedRoute'], 'step' => $step, 'complete' => true, 'fields' => $fields]]);
            $revision = $saved['revision'];
        }
        $batch->forceFill(['tax_confirmation_required' => false])->save(); // Phase 01 historical fixture.
        $resolver->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => $revision]]);
        $this->assertTrue($batch->fresh()->journey_required);
        $this->assertSame('shipped', $order->fresh()->status);
        $before = DB::table('orders')->whereIn('id', $packages->pluck('order_id'))->orderBy('id')->get()->toJson();
        $beforeCosts = DB::table('partner_batch_costs')->where('cn_batch_id', $batch->id)->get()->toJson();
        foreach (\App\Services\Warehouses\China\BatchJourney::STEPS as $step) {
            app(\App\Services\Warehouses\China\BatchJourney::class)->transition($batch->id, ['request_key' => (string) Str::uuid(),
                'expected_status' => $batch->fresh()->journey_status, 'next_status' => $step, 'source' => 'partner_notification',
                'occurred_at' => now()->subSeconds(20)->toIso8601String()], $actor);
        }
        $this->assertSame($before, DB::table('orders')->whereIn('id', $packages->pluck('order_id'))->orderBy('id')->get()->toJson());
        $this->assertSame($beforeCosts, DB::table('partner_batch_costs')->where('cn_batch_id', $batch->id)->get()->toJson());
        $warehouse = app(\App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService::class);
        $receipt = $warehouse->startReceipt(['batch_code' => $batch->batch_code, 'vn_warehouse_id' => $batch->destination_warehouse_id,
            'actual_batch_weight' => $packages->sum('weight'), 'actual_container_count' => $packages->count(), 'outer_condition' => 'normal']);
        foreach ($packages as $pkg) $warehouse->scanPackage(['receipt_id' => $receipt->id, 'tracking_number' => $pkg->tracking_number,
            'actual_weight' => $pkg->weight, 'actual_length' => $pkg->actual_length, 'actual_width' => $pkg->actual_width, 'actual_height' => $pkg->actual_height, 'physical_condition' => 'normal']);
        $warehouse->confirmReceipt($receipt->id);
        $this->assertSame('arrived_vn', $batch->fresh()->status, $receipt->fresh()->toJson().' '.$receipt->packages()->get()->toJson());
        $this->assertSame($packages->count(), $receipt->packages()->whereNotNull('received_at')->count());
        $resolver->createVietnamInboundTask(null, ['input' => ['cn_batch_ids' => [$batch->id]]]);
        $this->assertSame('completed', $batch->fresh()->status);
        $this->assertSame(6, $batch->partnerTransportEvents()->whereNotNull('request_key')->count());
    }

    private function order(): Order
    {
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input());
        // These historical fixtures use standalone physical packages, without domestic allocations.
        $order->orderTrackings()->delete();
        return $order;
    }

    public function test_assembly_finishes_one_received_package_while_other_trackings_are_inbound(): void
    {
        $input = $this->input();
        foreach ($input['items'] as &$item) $item['trackings'][0]['code'] = 'QA-ASSEMBLY-'.Str::uuid();
        unset($item);
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $receiving = app(ConsignmentReceiving::class);
        $progress = app(ConsignmentReadiness::class);
        $trackings = $order->orderTrackings()->with('trackingItems')->get();
        foreach ($trackings as $index => $tracking) {
            $package = CnPackage::create(['order_id' => $order->id, 'order_tracking_id' => $tracking->id,
                'warehouse_id' => $this->cn, 'tracking_number' => $tracking->tracking_number, 'status' => 'matched',
                'received_at' => now()->subDays($trackings->count() - 1 - $index), 'weight' => 5,
                'actual_length' => 40, 'actual_width' => 30, 'actual_height' => 30]);
            $verified = $receiving->verify($package->id, $this->actor->id, ['evidence' => 'QA kiểm tra hàng thực tế tại kho.',
                'items' => $tracking->trackingItems->map(fn ($row) => $row->only(['order_item_id', 'quantity']))->all()]);
            $this->assertSame($index + 1, $verified['assembly']['tracking_complete']);
            $this->assertFalse($verified['ready_for_deposit']);
            $finished = $receiving->finish($package->id, $this->actor->id);
            $this->assertSame('done', $finished['status']);
            $this->assertEquals(5, $finished['final']->weight_kg);
            $this->assertSame($finished['final']->id, $receiving->finish($package->id, $this->actor->id)['final']->id);
            $this->assertSame(['initial', 'final'], CnPackageMeasurement::where('cn_package_id', $package->id)->orderBy('id')->pluck('stage')->all());
            $this->assertSame($index === 2, $progress->inspect($order)['assembly']['processed']);
        }
        $this->assertSame(0, OrderServiceTask::whereIn('cn_package_id', $order->cnPackages()->pluck('id'))->count());
        $this->assertSame($trackings->count(), $order->cnPackages()->get()->map(fn ($package) => $package->received_at->toDateString())->unique()->count());
    }

    public static function packingConfigurations(): array
    {
        return ['none' => [[]], 'wood' => [['WOOD_PACKING']], 'shock' => [['SHOCK_PROTECTION']],
            'both' => [['SHOCK_PROTECTION', 'WOOD_PACKING']]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('packingConfigurations')]
    public function test_assembly_uses_one_intake_and_one_final_measurement_per_package(array $services): void
    {
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input());
        $tracking = $order->orderTrackings()->sole();
        $requests = collect($services)->mapWithKeys(fn ($code) => [$code => $this->request($order, $code)]);
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $package->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number,
            'weight' => '5', 'actual_length' => '20', 'actual_width' => '30', 'actual_height' => '40']);
        $this->verify($package);
        $receiving = app(ConsignmentReceiving::class);
        $fees = app(ValueAddedService::class);
        $tasks = $requests->map(fn ($request) => $request->tasks()->sole());
        $proof = ['quantity' => 1, 'evidence' => ['qa-packing-proof'], 'note' => 'QA verified packing performed on the whole parcel.'];
        if ($tasks->isNotEmpty()) {
            try { $this->measure($package, 'final', '7'); $this->fail('Final measurement accepted before work.'); }
            catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
            if ($tasks->count() === 2) {
                try { $fees->complete($tasks['WOOD_PACKING']->id, $this->actor->id, $proof); $this->fail('Wood packing accepted before shock protection.'); }
                catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
            }
            foreach ($tasks as $task) $this->assertSame('completed', $fees->complete($task->id, $this->actor->id, $proof)->status);
            $this->assertSame('measure', $receiving->packageState($order, $package->id)['status']);
            $this->measure($package, 'final', '7');
        }
        $result = $receiving->finish($package->id, $this->actor->id);
        $this->assertSame('done', $result['status']);
        $this->assertEquals($tasks->isEmpty() ? 5 : 7, $result['final']->weight_kg);
        $this->assertCount(count($services), OrderServiceTask::where('cn_package_id', $package->id)->get());
        $history = CnPackageMeasurement::where('cn_package_id', $package->id)->orderBy('id')->get();
        $this->assertSame(['initial', 'final'], $history->pluck('stage')->all());
        $this->assertEquals(5, $history->first()->weight_kg);
    }

    public function test_first_physical_verification_records_counts_without_copying_tracking_declarations(): void
    {
        $order = $this->order();
        $item = $order->items()->firstOrFail();
        $package = $this->package($order, []);
        $this->assertSame(0, $package->packageItems()->count());
        $input = ['evidence' => 'QA nhân viên đã kiểm thực nhận 3 trong 5 sản phẩm khai báo.',
            'items' => [['order_item_id' => $item->id, 'quantity' => 3]]];
        $state = app(ConsignmentReceiving::class)->verify($package->id, $this->actor->id, $input);
        $this->assertSame(3, (int) $package->packageItems()->where('order_item_id', $item->id)->value('quantity'));
        $this->assertSame([3, 0, 0], array_column($state['items'], 'verified'));
        $this->assertFalse($state['received_all']);
        $replay = app(ConsignmentReceiving::class)->verify($package->id, $this->actor->id, $input);
        $this->assertSame(1, $package->packageItems()->count());
        $this->assertSame($state['items'], $replay['items']);
        $input['items'][0]['quantity'] = 5;
        try {
            app(ConsignmentReceiving::class)->verify($package->id, $this->actor->id, $input);
            $this->fail('A changed physical count silently replaced receipt history.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertSame(3, (int) $package->packageItems()->sum('quantity'));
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

    private function publishCard(string $code, bool $approved = false): FeeRateCard
    {
        $id = DB::table('fee_services')->where('code', $code)->value('id');
        DB::table('fee_services')->where('id', $id)->update(['is_active' => true]);
        $card = FeeRateCard::where('service_id', $id)->where('status', 'draft')->firstOrFail();
        $card->update(['status' => 'published', 'effective_from' => now()->subDay()]
            + ($approved ? ['approved_at' => now()->subMinute()] : []));

        return $card;
    }

    private function request(Order $order, string $code): OrderServiceRequest
    {
        $card = $this->publishCard($code);

        return app(ValueAddedService::class)->request($order->id, ['service_id' => $card->service_id, 'rate_card_id' => $card->id, 'scope' => 'order', 'item_ids' => [],
            'consent_evidence' => 'Khách QA đồng ý bảng giá và phạm vi toàn đơn.'], $this->account->id, null);
    }

    private function historicalInspection(Order $order): OrderServiceRequest
    {
        $serviceId = DB::table('fee_services')->where('code', 'INSPECTION')->value('id');
        $card = FeeRateCard::where('service_id', $serviceId)->where('status', 'published')->first()
            ?? $this->publishCard('INSPECTION');
        $name = DB::table('fee_services')->where('id', $serviceId)->value('name');
        $request = OrderServiceRequest::withoutEvents(fn () => OrderServiceRequest::create(['order_id' => $order->id, 'service_id' => $serviceId, 'active_slot' => 1,
            'rate_card_id' => $card->id, 'scope' => 'order', 'item_ids' => [], 'status' => 'requested',
            'price_snapshot' => ['service_id' => $serviceId, 'code' => 'INSPECTION', 'name' => $name,
                'rate_card_id' => $card->id, 'version' => $card->version,
                'rules' => json_decode($card->getRawOriginal('quantity_rules'), true, flags: JSON_THROW_ON_ERROR)],
            'requested_by_account_id' => $this->account->id, 'consent_evidence' => 'QA archived customer agreement.',
            'accepted_at' => now()->subDay()]));
        foreach ($order->cnPackages as $package) app(ValueAddedService::class)->mapPackage($package);
        return $request;
    }

    public function test_item_scoped_enrollment_and_mixed_package_require_current_customer_consent(): void
    {
        config(['consignment.enabled' => true]);
        $card = $this->publishCard('WOOD_PACKING', approved: true);
        $input = $this->input();
        $input['terms_version'] = \App\Services\Orders\ValueAddedCatalogue::ENROLLMENT_TERMS;
        $offer = collect(\App\Services\Orders\ValueAddedCatalogue::enrollmentOffers(app(ValueAddedService::class)->catalogue()))
            ->firstWhere('code', 'WOOD_PACKING');
        $input['services'] = [['service_id' => $card->service_id, 'rate_card_id' => $card->id,
            'offer_fingerprint' => $offer['offer_fingerprint'],
            'scope' => 'items', 'item_ids' => [], 'item_positions' => [0], 'consent_evidence' => 'QA chọn đóng gỗ cho sản phẩm A.']];
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        foreach ([['item_positions' => [0, 0]], ['item_positions' => [3]], ['item_ids' => [1]]] as $changes) {
            $rejected = $input;
            $rejected['services'][0] = array_replace($input['services'][0], $changes);
            $this->postJson('/customer-portal/consignments', $rejected)->assertUnprocessable();
        }
        $orderId = $this->postJson('/customer-portal/consignments', $input)->assertOk()->json('order.id');
        $order = Order::findOrFail($orderId);
        [$a, $b, $c] = $order->items()->orderBy('id')->pluck('id')->all();
        $request = OrderServiceRequest::where('order_id', $orderId)->sole();
        $this->assertSame([$a], $request->item_ids);
        $shock = $this->publishCard('SHOCK_PROTECTION');
        $suggestion = ['service_id' => $shock->service_id, 'rate_card_id' => $shock->id, 'reason' => 'QA kho ghi nhận cần bảo vệ thêm sản phẩm dễ vỡ.'];
        $proposalUrl = '/api/consignment-operations/orders/'.$orderId.'/service-proposal';
        $this->actingAs($this->actor, 'api');
        $this->postJson($proposalUrl, $suggestion)->assertConflict();
        $first = $this->package($order, [$a => 2, $b => 3]);
        $second = $this->package($order, [$a => 3, $b => 2]);
        $unselected = $this->package($order, [$c => 5]);
        $this->assertFalse($request->tasks()->where('cn_package_id', $unselected->id)->exists());
        $firstTask = $request->tasks()->where('cn_package_id', $first->id)->sole();
        $secondTask = $request->tasks()->where('cn_package_id', $second->id)->sole();
        $this->assertSame('incident', $firstTask->status);
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => []]]);
        $this->postJson($proposalUrl, $suggestion)->assertForbidden();
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn]]]);
        $noticeId = $this->postJson($proposalUrl, $suggestion)->assertOk()->assertJsonPath('created', true)->json('notification_id');
        $this->postJson($proposalUrl, $suggestion)->assertOk()->assertJsonPath('created', false)->assertJsonPath('notification_id', $noticeId);
        $this->assertDatabaseHas('customer_notifications', ['id' => $noticeId, 'customer_id' => $order->customer_id,
            'sent_by' => $this->actor->id, 'channel' => 'in_app', 'type' => 'vas_proposed']);
        $this->assertSame(1, OrderServiceRequest::where('order_id', $orderId)->count());
        $this->assertFalse(DB::table('order_service_charges')->where('order_id', $orderId)->exists());
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $details = '/customer-portal/orders/'.$order->id.'/value-added-services';
        $offer = 'services.0.tasks.0.parcel_scope_offer';
        $old = $this->getJson($details)->assertOk()->assertJsonPath($offer.'.items.1.selected', false)->json($offer.'.hash');
        $work = ['quantity' => 1, 'evidence' => ['qa-test-only'], 'note' => 'QA đã đóng gỗ theo phạm vi xác nhận.'];
        try {
            app(ValueAddedService::class)->complete($firstTask->id, $this->actor->id, $work);
            $this->fail('The warehouse completed mixed-package reinforcement without consent.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $first->packageItems()->where('order_item_id', $b)->sole()->update(['quantity' => 2]);
        $uri = '/customer-portal/value-added-tasks/'.$firstTask->id.'/parcel-consent';
        $this->postJson($uri, ['scope_hash' => $old, 'accepted' => true])->assertConflict();
        $hash = $this->getJson($details)->assertOk()->assertJsonPath($offer.'.items.1.quantity', 2)->json($offer.'.hash');
        $approval = ['scope_hash' => $hash, 'accepted' => true];
        $this->postJson('/customer-portal/value-added-tasks/'.$secondTask->id.'/parcel-consent', $approval)->assertConflict();
        $this->postJson($uri, ['scope_hash' => $hash, 'accepted' => false])->assertUnprocessable();
        $other = Customer::create(['code' => 'KG-'.Str::random(12), 'name' => 'Other QA', 'phone' => '0900000001', 'status' => 'active']);
        $otherAccount = CustomerAccount::create(['customer_id' => $other->id, 'email' => Str::uuid().'@consignment.test',
            'password' => 'test-password-123', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($otherAccount, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $otherAccount->password)]);
        $this->postJson($uri, $approval)->assertNotFound();
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $this->postJson($uri, $approval)->assertOk()->assertJsonPath('task.status', 'waiting')->assertJsonMissingPath('task.calculation_snapshot.parcel_consent');
        $this->postJson($uri, $approval)->assertOk()->assertJsonPath('task.status', 'waiting');
        $this->assertSame('incident', $secondTask->fresh()->status);
        $this->assertSame(1, DB::table('audit_logs')->where('entity_id', $orderId)->where('action', 'vas_parcel_scope_accepted')->count());
        $this->measure($first, 'initial');
        $done = app(ValueAddedService::class)->complete($firstTask->id, $this->actor->id, $work);
        $this->assertSame(100000, $done->amount_vnd);
        $this->assertSame($hash, $done->calculation_snapshot['parcel_consent']['hash']);
        $this->assertSame(1, DB::table('order_service_charges')->where('order_id', $orderId)->count());

        $this->getJson($details)->assertOk()->assertJsonPath('value_added_options.services.0.rate_card_id', $shock->id);
        $addition = ['service_id' => $shock->service_id, 'rate_card_id' => $shock->id, 'scope' => 'items',
            'item_ids' => [$a], 'consent_evidence' => 'QA chấp thuận bọc chống sốc theo bảng giá hiện hành.'];
        $this->postJson($details, $addition)->assertConflict();
        $addition['item_ids'] = [$c];
        $newId = $this->postJson($details, $addition)->assertOk()->assertJsonPath('scope', 'items')->json('id');
        $newRequest = OrderServiceRequest::findOrFail($newId);
        $this->assertSame($this->account->id, $newRequest->requested_by_account_id);
        $this->assertSame($unselected->id, $newRequest->tasks()->sole()->cn_package_id);
        $this->assertSame('waiting', $newRequest->tasks()->sole()->status);
        $this->assertSame(1, DB::table('order_service_charges')->where('order_id', $orderId)->count());
    }

    public function test_intake_preserves_tracking_allocations_without_purchase_obligation_and_replays_safely(): void
    {
        $input = $this->input();
        $input['items'][0]['trackings'][0]['quantity'] = 2;
        $input['items'][0]['trackings'][] = ['code' => '00QA-'.Str::uuid(), 'quantity' => 3];
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $replay = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $this->assertSame($order->id, $replay->id);
        $this->assertSame('consignment', $order->service_order_kind);
        $this->assertFalse((bool) $order->purchase_fee_eligible);
        $this->assertSame(0, $order->product_total_vnd);
        $this->assertSame(2, $order->orderTrackings()->count());
        $this->assertSame(3, $order->orderTrackings()->where('tracking_number', $input['items'][1]['trackings'][0]['code'])->firstOrFail()->trackingItems()->count());
        $this->assertSame(0, $order->cnPackages()->count());
        $this->assertSame(0, $order->paymentVouchers()->count());
        $this->assertSame(3, $order->items()->count());
        $this->assertSame('1000.5000', DB::table('consignment_item_declarations')->where('order_id', $order->id)->value('declared_value'));
        $input['items'][0]['quantity'] = 6;
        $input['items'][0]['trackings'][0]['quantity'] = 3;
        $this->expectException(HttpException::class);
        app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
    }

    public function test_intake_api_rejects_missing_or_incomplete_tracking_allocations(): void
    {
        config(['consignment.enabled' => true]);
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $input = $this->input();
        $count = Order::count();
        unset($input['items'][0]['trackings']);
        $this->postJson('/customer-portal/consignments', $input)->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.trackings');
        $input['items'][0]['trackings'] = [['code' => '00QA'.Str::random(8), 'quantity' => 4]];
        $this->postJson('/customer-portal/consignments', $input)->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.trackings');
        $this->assertSame($count, Order::count());
    }

    public function test_retired_inspection_is_visible_in_history_but_cannot_be_selected_or_published(): void
    {
        config(['consignment.enabled' => true]);
        $inspection = $this->publishCard('INSPECTION');
        $wood = $this->publishCard('WOOD_PACKING');
        $shock = $this->publishCard('SHOCK_PROTECTION');
        $selection = fn (FeeRateCard $card) => ['service_id' => $card->service_id, 'rate_card_id' => $card->id,
            'scope' => 'order', 'item_ids' => [], 'consent_evidence' => 'QA đồng ý dịch vụ theo biểu phí.'];
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        foreach (['consignments/options' => 'services', 'purchase-checkout/options' => 'value_added_services'] as $route => $key) {
            $result = $this->getJson('/customer-portal/'.$route)->assertOk();
            $this->assertEqualsCanonicalizing(['WOOD_PACKING', 'SHOCK_PROTECTION'], array_column($result->json($key), 'code'));
        }
        $plain = $this->postJson('/customer-portal/consignments', $this->input())->assertOk()->json('order.id');
        $this->assertDatabaseMissing('order_service_requests', ['order_id' => $plain]);
        $this->postJson('/customer-portal/orders/'.$plain.'/value-added-services', $selection($inspection))->assertUnprocessable();
        $count = Order::count();
        $this->postJson('/customer-portal/consignments', $this->input() + ['services' => [$selection($inspection)]])->assertUnprocessable();
        $this->assertSame($count, Order::count());
        $both = $this->postJson('/customer-portal/consignments', $this->input() + ['services' => [$selection($wood), $selection($shock)]])
            ->assertOk()->json('order.id');
        $this->assertEqualsCanonicalizing([$wood->service_id, $shock->service_id], OrderServiceRequest::where('order_id', $both)->pluck('service_id')->all());
        $this->assertDatabaseMissing('order_service_charges', ['order_id' => $both]);

        $this->actor->role->update(['permissions' => ['all']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $this->getJson('/api/value-added-rates')->assertOk()->assertJsonCount(2, 'services');
        $this->getJson('/api/value-added-rates?history=1')->assertOk()->assertJsonPath('services.0.code', 'INSPECTION')
            ->assertJsonPath('services.0.is_active', false)->assertJsonPath('cards.0.id', $inspection->id);
        $this->postJson('/api/value-added-rates/save', ['service_id' => $inspection->service_id, 'name' => 'QA blocked',
            'effective_from' => now()->addDay()->toIso8601String(),
            'rules' => json_decode($inspection->getRawOriginal('quantity_rules'), true, flags: JSON_THROW_ON_ERROR)])->assertUnprocessable();
        $this->postJson('/api/value-added-rates/'.$inspection->id.'/transition', ['action' => 'publish'])->assertUnprocessable();
        $this->assertSame('published', $inspection->fresh()->status);
    }

    public function test_intake_tracking_conflict_rolls_back_order_and_earlier_allocations(): void
    {
        $owned = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input());
        $existing = $owned->orderTrackings()->sole();
        $other = Customer::create(['code' => 'KG-'.Str::random(12), 'name' => 'Other QA owner', 'phone' => '0900000001', 'status' => 'active']);
        $account = CustomerAccount::create(['customer_id' => $other->id, 'email' => Str::uuid().'@consignment.test',
            'password' => 'test-password-123', 'status' => 'active', 'email_verified_at' => now()]);
        config(['consignment.enabled' => true]);
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
        $input = $this->input();
        $otherAddress = $this->address->replicate()->fill(['customer_id' => $other->id]);
        $otherAddress->save();
        $input['customer_address_id'] = $otherAddress->id;
        $newCode = $input['items'][0]['trackings'][0]['code'];
        $input['items'][1]['trackings'][0]['code'] = strtolower($existing->tracking_number);

        $this->postJson('/customer-portal/consignments', $input)->assertConflict();
        $this->assertDatabaseMissing('order_trackings', ['tracking_number' => $newCode]);
        $this->assertDatabaseMissing('orders', ['customer_id' => $other->id]);
        $this->assertSame($owned->id, $existing->fresh()->order_id);
        $this->assertSame(3, $existing->trackingItems()->count());
    }

    public function test_intake_multipart_persists_one_private_image_and_declaration_fields(): void
    {
        config(['consignment.enabled' => true]);
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $input = $this->input();
        $input['items'][0]['sku'] = '00023';
        $input['items'][0]['category'] = 'Đồ gia dụng';
        $input['items'][0]['color'] = 'Xanh';
        $rate = $this->publishCard('WOOD_PACKING');
        $input['services'] = [['service_id' => $rate->service_id, 'rate_card_id' => $rate->id, 'scope' => 'items',
            'item_ids' => [], 'item_positions' => [0], 'consent_evidence' => 'QA đồng ý kiểm đếm theo bảng giá.']];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+i42kAAAAASUVORK5CYII=');
        $image = \Illuminate\Http\UploadedFile::fake()->createWithContent('item.png', $png);
        $request = ['declaration' => json_encode($input, JSON_THROW_ON_ERROR), 'images' => [$image]];
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data'];
        $id = $this->post('/customer-portal/consignments', $request, $headers)->assertOk()->json('order.id');
        $item = Order::findOrFail($id)->items()->orderBy('id')->firstOrFail();
        $detail = $this->getJson('/customer-portal/consignments/'.$id)->assertOk();
        $declared = collect($detail->json('declared_items'))->firstWhere('order_item_id', $item->id);
        $this->assertSame('00023', $declared['sku']);
        $this->assertSame('Đồ gia dụng', $declared['category']);
        $this->assertTrue($declared['has_image']);
        $this->assertArrayNotHasKey('image_path', $declared);
        $receipt = $this->get('/customer-portal/consignments/'.$id.'?image_item='.$item->id)->assertOk();
        $receipt->assertHeader('Content-Type', 'image/png');
        $this->assertSame($png, $receipt->streamedContent());

        $this->actor->role->update(['permissions' => ['all']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $code = strtoupper($input['items'][0]['trackings'][0]['code']);
        $this->postJson('/graphql', ['query' => <<<'GRAPHQL'
            query($code:String!, $warehouse:ID!) {
              trackingWorkspace(filter:{kind:"cn",order_kind:"consignment",search:$code,warehouse_id:$warehouse}) {
                total items { code order_kind warehouse quantity receiving_blocked capabilities { can_edit } }
              }
              cnExpectedInboundTrackings(filter:{search:$code},first:10,page:1) {
                data { tracking_number can_receive order { order_kind customer { code } } warehouse { id } }
              }
              cnPackageTrackingValidation(tracking_number:$code) {
                valid matched consignment { customer_code products { sku category color has_image quantity services } }
              }
            }
            GRAPHQL, 'variables' => ['code' => $code, 'warehouse' => (string) $this->cn]])
            ->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.trackingWorkspace.total', 1)
            ->assertJsonPath('data.trackingWorkspace.items.0.code', $code)
            ->assertJsonPath('data.trackingWorkspace.items.0.order_kind', 'consignment')
            ->assertJsonPath('data.trackingWorkspace.items.0.quantity', 15)
            ->assertJsonPath('data.trackingWorkspace.items.0.capabilities.can_edit', false)
            ->assertJsonPath('data.cnExpectedInboundTrackings.data.0.can_receive', true)
            ->assertJsonPath('data.cnExpectedInboundTrackings.data.0.warehouse.id', (string) $this->cn)
            ->assertJsonPath('data.cnPackageTrackingValidation.matched', true)
            ->assertJsonPath('data.cnPackageTrackingValidation.consignment.customer_code', $this->customer->code)
            ->assertJsonPath('data.cnPackageTrackingValidation.consignment.products.0.sku', '00023')
            ->assertJsonPath('data.cnPackageTrackingValidation.consignment.products.0.category', 'Đồ gia dụng')
            ->assertJsonPath('data.cnPackageTrackingValidation.consignment.products.0.color', 'Xanh')
            ->assertJsonPath('data.cnPackageTrackingValidation.consignment.products.0.has_image', true)
            ->assertJsonPath('data.cnPackageTrackingValidation.consignment.products.0.quantity', 5)
            ->assertJsonCount(1, 'data.cnPackageTrackingValidation.consignment.products.0.services')
            ->assertJsonCount(0, 'data.cnPackageTrackingValidation.consignment.products.1.services');
        $this->assertDatabaseMissing('cn_packages', ['order_id' => $id]);
    }

    public function test_intake_pilot_tracking_is_visible_only_to_pilot_staff_and_cannot_enter_receiving(): void
    {
        $input = $this->input();
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $order->update(['order_code' => 'KG-UAT-'.Str::random(12)]);
        $tracking = $order->orderTrackings()->sole();
        $allocations = $tracking->trackingItems()->get(['order_item_id', 'quantity'])->toArray();
        app(\App\Services\Orders\ConsignmentTracking::class)->register($order, [
            ['tracking_number' => $tracking->tracking_number, 'items' => $allocations],
        ], $this->account->id, null, true);
        $order->update(['status' => 'cancelled']);
        $this->assertSame('cancelled', $tracking->fresh()->status);

        $this->actor->role->update(['permissions' => ['all']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $query = <<<'GRAPHQL'
            query($code:String!) {
              trackingWorkspace(filter:{kind:"cn",search:$code}) { total items { receiving_blocked } milestones { status total } }
              cnExpectedInboundTrackings(filter:{search:$code},first:10,page:1) { data { id } }
              cnPackageTrackingValidation(tracking_number:$code) { valid matched }
            }
            GRAPHQL;
        $variables = ['code' => $tracking->tracking_number];
        config(['consignment.pilot.staff_id' => $this->actor->id]);
        $this->postJson('/graphql', compact('query', 'variables'))->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.trackingWorkspace.total', 1)
            ->assertJsonPath('data.trackingWorkspace.items.0.receiving_blocked', true)
            ->assertJsonPath('data.trackingWorkspace.milestones.0.total', 0)
            ->assertJsonCount(0, 'data.cnExpectedInboundTrackings.data')
            ->assertJsonPath('data.cnPackageTrackingValidation.valid', false)
            ->assertJsonPath('data.cnPackageTrackingValidation.matched', false);
        config(['consignment.pilot.staff_id' => null]);
        $this->postJson('/graphql', compact('query', 'variables'))->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.trackingWorkspace.total', 0);
        $this->assertDatabaseMissing('cn_packages', ['order_id' => $order->id]);
    }

    public function test_intake_scoped_customer_can_replace_archived_declaration_and_receive_without_finance(): void
    {
        $input = $this->input();
        $archived = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $archived->update(['order_code' => 'KG-UAT-'.Str::random(12), 'status' => 'cancelled']);
        $archived->consignmentDetail()->update(['warehouse_snapshot' => json_encode(['pilot' => true], JSON_THROW_ON_ERROR)]);
        $archived->orderTrackings()->update(['status' => 'cancelled']);
        $code = $archived->orderTrackings()->sole()->tracking_number;

        $wood = DB::table('fee_services')->where('code', 'WOOD_PACKING')->value('id');
        DB::table('fee_services')->where('id', $wood)->update(['is_active' => true]);
        $rate = FeeRateCard::where('service_id', $wood)->where('status', 'draft')->firstOrFail();
        $rate->update(['name' => \App\Services\Orders\ConsignmentPilot::RATE_PREFIX.' QA']);
        $rate->refresh();
        config(['consignment.enabled' => false, 'consignment.pilot' => [
            'enabled' => true, 'account_id' => $this->account->id, 'customer_id' => $this->customer->id,
            'staff_id' => $this->actor->id, 'cn_warehouse_id' => $this->cn,
            'vn_warehouse_id' => $archived->consignmentDetail->vn_warehouse_id,
            'route_id' => $this->route, 'service_ids' => [$this->service],
            'rate_cards' => ['WOOD_PACKING' => $rate->id],
            'rate_rule_hashes' => [$rate->id => hash('sha256', $rate->getRawOriginal('quantity_rules'))],
        ]]);
        // Exercise Main admission semantics while all real reads and writes still use QA.
        $admission = \Mockery::mock(new \App\Services\Orders\ConsignmentPilot());
        $admission->shouldReceive('mainDevelopmentInstance')->andReturnTrue();
        $this->app->instance(\App\Services\Orders\ConsignmentPilot::class, $admission);
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $input['idempotency_key'] = (string) Str::uuid();
        $input['items'][0]['unit_cny'] = '100';
        $input['items'][1]['unit_cny'] = '2.45';
        $input['services'] = [['service_id' => $rate->service_id, 'rate_card_id' => $rate->id, 'scope' => 'order',
            'item_ids' => [], 'consent_evidence' => 'QA chọn đóng gỗ khi nhận hàng.']];
        $this->postJson('/customer-portal/consignments', $input)->assertConflict();
        $input['reuse_archived_tracking'] = true;
        $id = $this->postJson('/customer-portal/consignments', $input)->assertOk()
            ->assertJsonPath('order.status', 'waiting_cn_warehouse')->json('order.id');
        $new = Order::findOrFail($id);
        $this->assertMatchesRegularExpression('/^KG-[0-9A-Z]{26}$/', $new->order_code);
        $this->assertSame('cancelled', $archived->fresh()->status);
        $this->assertSame(0, $archived->orderTrackings()->count());
        $this->assertSame('pending', $new->orderTrackings()->sole()->status);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $archived->id, 'action' => 'consignment_archived_tracking_released']);
        $this->assertDatabaseHas('orders', ['id' => $id, 'product_total_cny' => 0, 'product_total_vnd' => 0]);
        $this->assertDatabaseMissing('cn_packages', ['order_id' => $id]);
        $this->assertDatabaseMissing('order_service_charges', ['order_id' => $id]);
        $this->assertDatabaseHas('order_service_requests', ['order_id' => $id, 'rate_card_id' => $rate->id]);

        $this->actor->role->update(['permissions' => ['all']]);
        $this->actor->update(['department' => 'china_warehouse']);
        $this->actingAs($this->actor->fresh(), 'api');
        $admin = $this->getJson('/api/consignment-operations/orders/'.$id)->assertOk()
            ->assertJsonPath('can_edit_trackings', true)->assertJsonPath('finance_hold', true)
            ->assertJsonPath('declared_totals.0.amount', '1512.75')->assertJsonPath('declared_totals.1.currency', 'VND');
        $this->postJson('/graphql', ['query' => 'query($id:ID!){order(id:$id){service_order_kind consignment_declared_totals{currency amount}}}',
            'variables' => ['id' => (string) $id]])->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.order.consignment_declared_totals.1.amount', '577500');
        $tracking = $new->orderTrackings()->sole();
        $query = 'mutation($id:ID!,$input:ConsignmentTrackingReplaceInput!){replaceConsignmentTrackings(order_id:$id,input:$input)}';
        $variables = ['id' => (string) $id, 'input' => ['revision' => $admin->json('tracking_revision'), 'reason' => 'QA bổ sung tên hãng vận chuyển',
            'trackings' => [['id' => (string) $tracking->id, 'tracking_number' => $code, 'carrier' => 'QA carrier',
                'items' => $tracking->trackingItems()->get(['order_item_id', 'quantity'])->toArray()]]]];
        $this->postJson('/graphql', compact('query', 'variables'))->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.replaceConsignmentTrackings', true);
        $this->assertSame('QA carrier', $tracking->fresh()->carrier);
        $this->postJson('/graphql', compact('query', 'variables'))->assertOk()->assertJsonPath('errors.0.extensions.status', 409);
        $this->postJson('/api/consignment-operations/orders/'.$id.'/deposit-preview')->assertConflict();
        $warehouse = app(\App\GraphQL\Resolvers\CnPackageResolver::class);
        $this->assertTrue($warehouse->trackingInputValidation(null, ['tracking_number' => $code])['matched']);
        $package = $warehouse->create(null, ['input' => ['warehouse_id' => $this->cn, 'receiver_user_id' => $this->actor->id,
            'tracking_number' => $code, 'weight' => 5, 'received_at' => now()->subMinute()->toISOString()]]);
        $this->assertSame($id, $package->order_id);
        $this->assertSame('receiving', $new->fresh()->status);
        $this->postJson('/api/consignment-operations/packages/'.$package->id.'/verify', [
            'evidence' => 'QA đối chiếu đủ số lượng khai báo trên kiện thử.',
            'items' => $new->items()->get()->map(fn ($item) => ['order_item_id' => $item->id, 'quantity' => $item->quantity])->all(),
        ])->assertOk()->assertJsonPath('received_all', true)->assertJsonPath('ready_for_deposit', false);
        $this->assertDatabaseHas('order_service_tasks', ['cn_package_id' => $package->id, 'status' => 'waiting']);
        $this->getJson('/api/consignment-operations/orders/'.$id)->assertOk()->assertJsonPath('can_edit_trackings', false);
        $this->assertDatabaseMissing('payment_vouchers', ['order_id' => $id]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('heldWoodTariffs')]
    public function test_held_work_automatically_prices_approved_snapshot_without_billing(string $wood): void
    {
        $order = $this->order();
        $tariffs = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/vas-base-increment-proposals.json'), true, flags: JSON_THROW_ON_ERROR);
        $requests = [];
        foreach (['SHOCK_PROTECTION', 'WOOD_PACKING'] as $code) {
            $card = FeeRateCard::where('service_id', DB::table('fee_services')->where('code', $code)->value('id'))->where('status', 'draft')->firstOrFail();
            $card->update(['quantity_rules' => json_encode($tariffs[$code === 'WOOD_PACKING' ? $wood : 'SHOCK_PROTECTION_KG']),
                'status' => 'published', 'approved_at' => now()->subMinute(), 'effective_from' => now()->subDay()]);
            $requests[$code] = app(ValueAddedService::class)->request($order->id, ['service_id' => $card->service_id,
                'rate_card_id' => $card->id, 'scope' => 'order', 'item_ids' => [], 'consent_evidence' => 'QA accepted published price and one calculation method.'], $this->account->id, null);
        }
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $this->verify($package);
        $initial = $this->measure($package, 'initial', '2');
        $detail = $order->consignmentDetail;
        $detail->update(['warehouse_snapshot' => [...$detail->warehouse_snapshot, 'finance_hold' => true]]);
        config(['consignment.pilot.enabled' => true, 'consignment.pilot.staff_id' => $this->actor->id,
            'consignment.pilot.customer_id' => $this->customer->id, 'consignment.pilot.cn_warehouse_id' => $this->cn]);
        \App\Models\AuditLog::create(['action' => \App\Services\Orders\ConsignmentPilot::WAREHOUSE_WORK_APPROVED,
            'entity_type' => 'CnPackage', 'entity_id' => $package->id, 'created_at' => now(),
            'after_data' => ['order_id' => $order->id, 'warehouse_id' => $this->cn, 'actor_id' => $this->actor->id,
                'warehouse_work_only' => true, 'approval_reference' => 'QA calculation without collection']]);
        $engine = app(ValueAddedService::class);
        $measurement = $initial;
        foreach ($requests as $code => $request) {
            $task = $request->tasks()->sole();
            $proof = ['quantity' => 1, 'evidence' => ['qa-held-physical-proof'], 'note' => 'QA actual work'];
            $done = $engine->recordHeldWarehouseWork($task->id, $this->actor->id, $proof);
            $this->assertSame('completed', $done->status);
            $this->assertSame($code === 'SHOCK_PROTECTION' ? 33440 : ($wood === 'WOOD_PACKING_KG' ? 77000 : 70000), $done->amount_vnd);
            $this->assertSame($measurement->id, $done->calculation_snapshot['measurement_id']);
            $this->assertEquals($request->price_snapshot, $done->calculation_snapshot['price']);
            $this->assertTrue($done->calculation_snapshot['calculation_only_finance_held']);
            $this->assertFalse($done->calculation_snapshot['warehouse_only_finance_pending']);
            $this->assertEquals($done->toArray(), $engine->recordHeldWarehouseWork($task->id, $this->actor->id, $proof)->toArray());
            $this->assertSame('calculated', \App\Services\Fees\ValueAddedCustomerView::task($done, $request)['pricing']['status']);
            if ($code === 'SHOCK_PROTECTION') {
                $woodTask = $requests['WOOD_PACKING']->tasks()->sole();
                $this->assertStringContainsString('after_shock', implode(' ', $engine->pricingState($woodTask, $requests['WOOD_PACKING'])['reasons']));
                $measurement = app(ConsignmentReceiving::class)->measure($package->id, $this->actor->id, [
                    'idempotency_key' => (string) Str::uuid(), 'stage' => 'after_shock', 'service_task_id' => $task->id,
                    'weight_kg' => '3', 'length_cm' => '10', 'width_cm' => '20', 'height_cm' => '30', 'reason' => 'QA after shock']);
            }
        }
        $this->assertDatabaseMissing('order_service_charges', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('payment_vouchers', ['order_id' => $order->id]);
        $this->assertTrue(\App\Services\Orders\ConsignmentPilot::financeHeld($order->fresh()));
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order->fresh())['ready_for_dispatch']);
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'vas_cost_calculated_finance_held')->where('entity_id', $order->id)->count());
    }

    public static function heldWoodTariffs(): array
    {
        return [['WOOD_PACKING_KG'], ['WOOD_PACKING_M3']];
    }

    public function test_published_wood_max_and_supplement_price_existing_work_without_repeating_it(): void
    {
        $this->actor->role->update(['permissions' => ['all']]);
        $this->actor->update(['department' => 'china_warehouse']);
        $this->actingAs($this->actor->fresh(), 'api');
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input());
        $tracking = $order->orderTrackings()->sole();
        $requests = collect(['SHOCK_PROTECTION', 'WOOD_PACKING'])->mapWithKeys(fn ($code) => [$code => $this->request($order, $code)]);
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $package->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number,
            'weight' => 2, 'actual_length' => 10, 'actual_width' => 20, 'actual_height' => 30]);
        $this->verify($package);
        $detail = $order->consignmentDetail;
        $detail->update(['warehouse_snapshot' => [...$detail->warehouse_snapshot, 'finance_hold' => true]]);
        config(['consignment.pilot.enabled' => true, 'consignment.pilot.staff_id' => $this->actor->id,
            'consignment.pilot.customer_id' => $this->customer->id, 'consignment.pilot.cn_warehouse_id' => $this->cn]);
        \App\Models\AuditLog::create(['action' => \App\Services\Orders\ConsignmentPilot::WAREHOUSE_WORK_APPROVED,
            'entity_type' => 'CnPackage', 'entity_id' => $package->id, 'created_at' => now(), 'after_data' => [
                'order_id' => $order->id, 'warehouse_id' => $this->cn, 'actor_id' => $this->actor->id,
                'warehouse_work_only' => true, 'approval_reference' => 'QA approved existing work correction']]);
        $engine = app(ValueAddedService::class);
        $tasks = [];
        foreach ($requests as $code => $request) {
            $task = $request->tasks()->sole();
            $tasks[$code] = $engine->recordHeldWarehouseWork($task->id, $this->actor->id, ['quantity' => 1, 'evidence' => ['QA original photo'], 'note' => 'QA original work']);
        }
        $receiving = app(ConsignmentReceiving::class);
        $final = $this->measure($package, 'final', '5');
        $this->assertSame('done', $receiving->finish($package->id, $this->actor->id)['status']);
        foreach ($requests as $request) $this->postJson('/api/value-added-rates/'.$request->rate_card_id.'/transition', ['action' => 'retire'])->assertOk();
        $tariffs = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/vas-base-increment-proposals.json'), true, flags: JSON_THROW_ON_ERROR);
        $cards = [];
        foreach ($tariffs as $key => $rules) {
            $code = str_starts_with($key, 'WOOD') ? 'WOOD_PACKING' : 'SHOCK_PROTECTION';
            $id = DB::table('fee_services')->where('code', $code)->value('id');
            $card = FeeRateCard::create(['service_id' => $id, 'version' => FeeRateCard::where('service_id', $id)->max('version') + 1,
                'name' => 'QA '.$key, 'status' => 'draft', 'calculation_method' => 'quantity_rules', 'quantity_rules' => json_encode($rules), 'effective_from' => now()->subDay()]);
            $this->postJson('/api/value-added-rates/'.$card->id.'/transition', ['action' => 'publish'])->assertOk();
            $cards[$key] = $card;
        }
        $woodOffer = collect($engine->catalogue())->firstWhere('code', 'WOOD_PACKING');
        $this->assertCount(2, $woodOffer['paired_prices']);
        $this->assertCount(2, $woodOffer['rules']['components']);
        $duplicate = $this->postJson('/api/value-added-rates/save', ['service_id' => $cards['WOOD_PACKING_KG']->service_id,
            'name' => 'QA duplicate kg', 'effective_from' => now()->subDay()->toIso8601String(), 'rules' => $tariffs['WOOD_PACKING_KG']])->assertCreated()->json('id');
        $this->postJson('/api/value-added-rates/'.$duplicate.'/transition', ['action' => 'publish'])->assertConflict();
        foreach ($tasks as $code => $task) {
            $cardId = $code === 'WOOD_PACKING' ? $cards['WOOD_PACKING_KG']->id : $cards['SHOCK_PROTECTION_KG']->id;
            $updated = $engine->adoptPublishedHeldPrice($task->id, $this->actor->id, $cardId, 'QA OWNER MAX correction');
            $this->assertSame($task->evidence, $updated->evidence);
            $this->assertSame($task->note, $updated->note);
            $this->assertSame($task->performed_by, $updated->performed_by);
            $this->assertSame($task->calculation_snapshot['work_confirmed_at'], $updated->calculation_snapshot['work_confirmed_at']);
        }
        $this->assertSame(33440, $tasks['SHOCK_PROTECTION']->fresh()->amount_vnd);
        $this->assertNull($tasks['WOOD_PACKING']->fresh()->amount_vnd);
        $this->assertSame('done', $receiving->packageState($order->fresh(), $package->id)['status']);
        $input = ['idempotency_key' => (string) Str::uuid(), 'stage' => 'after_shock', 'service_task_id' => $tasks['SHOCK_PROTECTION']->id,
            'weight_kg' => '3', 'length_cm' => '100', 'width_cm' => '100', 'height_cm' => '20', 'reason' => 'QA historical measured evidence',
            'supplemental' => true, 'observed_at' => $tasks['SHOCK_PROTECTION']->calculation_snapshot['work_confirmed_at'],
            'measurement_evidence' => 'QA original measurement document with dimensions', 'confirmed_actual' => true];
        try { $receiving->measure($package->id, $this->actor->id, array_diff_key($input, ['measurement_evidence' => true])); $this->fail('Missing evidence accepted.'); }
        catch (HttpException $exception) { $this->assertSame(422, $exception->getStatusCode()); }
        $after = $receiving->measure($package->id, $this->actor->id, $input);
        $this->assertSame($after->id, $receiving->measure($package->id, $this->actor->id, $input)->id);
        $wood = $tasks['WOOD_PACKING']->fresh();
        $this->assertSame(255000, $wood->amount_vnd);
        $this->assertCount(2, $wood->calculation_snapshot['components']);
        $this->assertSame($after->id, $wood->calculation_snapshot['measurement_id']);
        $this->assertSame('done', $receiving->packageState($order->fresh(), $package->id)['status']);
        $this->assertSame($final->id, $receiving->packageState($order->fresh(), $package->id)['final']->id);
        $this->assertDatabaseMissing('order_service_charges', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('payment_vouchers', ['order_id' => $order->id]);
        config(['consignment.pilot.route_id' => $this->route, 'consignment.pilot.vn_warehouse_id' => (int) $detail->vn_warehouse_id,
            'consignment.pilot.service_ids' => [$this->service]]);
        $freight = app(\App\Services\Orders\ConsignmentEstimate::class)->forOrder($order->fresh(), app(ConsignmentReadiness::class)->inspect($order->fresh())['assembly']);
        $this->assertSame('estimated', $freight['status'], json_encode($freight));
        $this->assertSame('final', $freight['quote']['packages'][0]['measurement_stage']);
    }

    public function test_approved_pilot_warehouse_work_waits_for_cost_without_creating_finance(): void
    {
        $this->actor->role->update(['permissions' => ['all']]);
        $this->actor->update(['department' => 'china_warehouse']);
        $this->actingAs($this->actor, 'api');
        \Illuminate\Support\Facades\Storage::fake('local');
        $input = $this->input();
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $tracking = $order->orderTrackings()->sole();
        $requests = collect(['SHOCK_PROTECTION', 'WOOD_PACKING'])->mapWithKeys(fn ($code) => [$code => $this->request($order, $code)]);
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $package->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number,
            'weight' => '5', 'actual_length' => '20', 'actual_width' => '30', 'actual_height' => '40']);
        $this->verify($package);
        $detail = $order->consignmentDetail;
        $detail->update(['warehouse_snapshot' => [...$detail->warehouse_snapshot, 'finance_hold' => true]]);
        config(['consignment.pilot.enabled' => true, 'consignment.pilot.staff_id' => $this->actor->id,
            'consignment.pilot.customer_id' => $this->customer->id, 'consignment.pilot.cn_warehouse_id' => $this->cn]);
        $packageUrl = '/api/consignment-operations/packages/'.$package->id.'/measure';
        $orderUrl = '/api/consignment-operations/orders/'.$order->id;
        $tasks = $requests->map(fn ($request) => $request->tasks()->sole());
        $proofs = $tasks->map(function ($task) {
            return ['quantity' => 1, 'note' => 'QA verified actual reinforcement of the whole parcel.',
                'evidence' => ['service-evidence/'.$task->id.'/proof.jpg']];
        });
        $urls = $tasks->map(fn ($task) => '/api/consignment-operations/tasks/'.$task->id.'/complete');
        $this->getJson($orderUrl)->assertOk()->assertJsonPath('pilot_warehouse_work_packages', []);
        $this->postJson($urls['SHOCK_PROTECTION'], $proofs['SHOCK_PROTECTION'])->assertConflict();
        \App\Models\AuditLog::create([
            'user_id' => $this->actor->id, 'action' => \App\Services\Orders\ConsignmentPilot::WAREHOUSE_WORK_APPROVED,
            'entity_type' => 'CnPackage', 'entity_id' => $package->id, 'created_at' => now(),
            'after_data' => ['order_id' => $order->id, 'warehouse_id' => $this->cn, 'actor_id' => $this->actor->id,
                'warehouse_work_only' => true, 'approval_reference' => 'QA test authorization'],
        ]);
        $this->getJson($orderUrl)->assertOk()->assertJsonPath('pilot_warehouse_work_packages', [$package->id])
            ->assertJsonPath('finance_hold', true)->assertJsonPath('can_confirm_service_cost', false);
        $this->postJson($urls['SHOCK_PROTECTION'], $proofs['SHOCK_PROTECTION'])->assertUnprocessable();
        foreach ($proofs as $proof) {
            \Illuminate\Support\Facades\Storage::disk('local')->put($proof['evidence'][0], 'QA proof');
        }
        $this->postJson($urls['WOOD_PACKING'], $proofs['WOOD_PACKING'])->assertUnprocessable();
        $this->postJson($urls['SHOCK_PROTECTION'], $proofs['SHOCK_PROTECTION'] + ['confirmed_cost_vnd' => 500])->assertUnprocessable();
        $role = $this->actor->role;
        $role->update(['permissions' => ['orders.read']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $this->postJson($urls['SHOCK_PROTECTION'], $proofs['SHOCK_PROTECTION'])->assertForbidden();
        $role->update(['permissions' => ['all']]);
        $this->actingAs($this->actor->fresh(), 'api');
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn + 100]]]);
        $this->postJson($urls['SHOCK_PROTECTION'], $proofs['SHOCK_PROTECTION'])->assertForbidden();
        config(['cn_warehouse.batch_warehouse_assignments' => []]);

        $measure = ['idempotency_key' => (string) Str::uuid(), 'stage' => 'final', 'reason' => 'QA cân sau gia cố',
            'weight_kg' => '7', 'length_cm' => '22', 'width_cm' => '32', 'height_cm' => '42'];
        $this->postJson($packageUrl, $measure)->assertUnprocessable();
        foreach ($urls as $code => $url) {
            $result = $this->postJson($url, $proofs[$code])->assertOk()->assertJsonPath('status', 'in_progress')
                ->assertJsonPath('amount_vnd', null)->assertJsonPath('completed_at', null)
                ->assertJsonPath('calculation_snapshot.warehouse_only_finance_pending', true)
                ->assertJsonPath('performed_by', $this->actor->id);
            $work = $result->json('calculation_snapshot.work_confirmed_at');
            $this->postJson($url, $proofs[$code])->assertOk()->assertJsonPath('calculation_snapshot.work_confirmed_at', $work);
            $this->postJson($url, array_replace($proofs[$code], ['note' => 'Changed QA evidence note']))->assertConflict();
        }
        $final = $this->postJson($packageUrl, $measure)->assertOk()->assertJsonPath('stage', 'final')->json('id');
        $this->postJson($packageUrl, $measure)->assertOk()->assertJsonPath('id', $final);
        $this->postJson($packageUrl, ['operation' => 'finish'])->assertOk()->assertJsonPath('status', 'done');
        $this->assertSame(['initial', 'final'], CnPackageMeasurement::where('cn_package_id', $package->id)->orderBy('id')->pluck('stage')->all());
        $this->postJson($orderUrl.'/deposit-preview')->assertConflict();
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order)['ready_for_deposit']);
        try {
            app(\App\Services\Warehouses\China\ConsignmentDispatch::class)->assertBatchScope(new \App\Models\CnBatch, collect([$package]));
            $this->fail('Recording warehouse work must not release dispatch.');
        } catch (\App\Exceptions\CnPackageInputException $exception) {
            $this->assertSame('CONSIGNMENT_DISPATCH_BLOCKED', $exception->errorCode);
        }
        try {
            app(\App\Services\Orders\ConsignmentSettlement::class)->sourceVouchers([$order->id]);
            $this->fail('Recording warehouse work must not provide a settlement source.');
        } catch (\App\Exceptions\ConsignmentSettlementException $exception) {
            $this->assertStringContainsString(\App\Services\Orders\ConsignmentPilot::MESSAGE, $exception->getMessage());
        }
        $order->update(['status' => 'cancelled']);
        $this->postJson($urls['WOOD_PACKING'], $proofs['WOOD_PACKING'])->assertConflict();
        $order->update(['status' => 'receiving']);
        $this->assertDatabaseMissing('order_service_charges', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('payment_vouchers', ['order_id' => $order->id]);
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'vas_work_recorded')->where('entity_id', $order->id)->count());
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $this->getJson('/customer-portal/orders/'.$order->id.'/value-added-services')->assertOk()
            ->assertJsonPath('services.0.tasks.0.calculation_snapshot.warehouse_only_finance_pending', true)
            ->assertJsonPath('services.0.tasks.0.amount_vnd', null);
        $this->get('/customer-portal/value-added-tasks/'.$tasks['WOOD_PACKING']->id.'/evidence/0')->assertOk();
        $this->getJson('/customer-portal/consignments/'.$order->id)->assertOk()
            ->assertJsonPath('progress.packages.0.has_final_measurement', true)
            ->assertJsonPath('readiness.ready_for_deposit', false);
    }

    public function test_equal_total_with_missing_and_extra_sku_never_counts_as_complete(): void
    {
        $order = $this->order();
        $ids = $order->items()->pluck('id')->all();
        $package = $this->package($order, [$ids[0] => 5, $ids[1] => 10]);
        $state = $this->verify($package);
        $this->assertFalse($state['received_all']);
        $this->assertFalse($state['ready_for_deposit']);
        $this->assertSame([5, 10, 0], array_column($state['items'], 'verified'));
        $this->expectException(HttpException::class);
        app(ConsignmentReadiness::class)->assertWholeScope($order, [$package->id]);
    }

    public function test_receipt_needs_explicit_verification_final_measurements_and_whole_scope(): void
    {
        $order = $this->order();
        $ids = $order->items()->pluck('id')->all();
        $a = $this->package($order, [$ids[0] => 5, $ids[1] => 5]);
        $b = $this->package($order, [$ids[2] => 5]);
        $this->assertFalse($this->verify($a)['received_all']);
        $state = $this->verify($b);
        $this->assertTrue($state['received_all']);
        $this->assertFalse($state['ready_for_deposit']);
        foreach ([$a, $b] as $p) {
            $this->measure($p, 'initial');
            $this->measure($p, 'final');
        }
        $this->assertTrue(app(ConsignmentReadiness::class)->inspect($order)['ready_for_deposit']);
        app(ConsignmentReadiness::class)->assertWholeScope($order, [$a->id, $b->id]);
        $this->expectException(HttpException::class);
        app(ConsignmentReadiness::class)->assertWholeScope($order, [$a->id]);
    }

    public function test_shared_package_maps_once_and_locked_price_uses_initial_weight(): void
    {
        $order = $this->order();
        $request = $this->request($order, 'WOOD_PACKING');
        $ids = $order->items()->pluck('id')->all();
        $package = $this->package($order, array_fill_keys($ids, 5));
        $this->verify($package);
        $this->verify($package);
        $this->assertSame(1, OrderServiceTask::where('request_id', $request->id)->count());
        $this->measure($package, 'initial', '10');
        $this->measure($package, 'after_shock', '20');
        // Direct database alteration simulates an external tariff change; accepted snapshot remains authoritative.
        DB::table('fee_rate_cards')->where('id', $request->rate_card_id)->update(['quantity_rules' => json_encode(ConsignmentVasQaSeeder::rules()['SHOCK_PROTECTION'])]);
        $task = OrderServiceTask::where('request_id', $request->id)->firstOrFail();
        $input = ['quantity' => 1, 'evidence' => ['qa-evidence-before-after'], 'note' => 'Đã đóng gỗ theo yêu cầu QA'];
        $completed = app(ValueAddedService::class)->complete($task->id, $this->actor->id, $input);
        $this->assertSame(100000, $completed->amount_vnd);
        $this->assertNull($completed->confirmed_cost_vnd);
        $this->assertSame($completed->id, app(ValueAddedService::class)->complete($task->id, $this->actor->id, $input)->id);
        $this->measure($package, 'final', '25');
        $this->assertSame('10.000000000', CnPackageMeasurement::where('cn_package_id', $package->id)->where('stage', 'initial')->value('weight_kg'));
        $this->assertSame(25.0, $package->fresh()->weight);
    }

    public function test_basic_receipt_does_not_create_a_paid_inspection(): void
    {
        $order = $this->order();
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $this->verify($package);
        $this->assertSame(0, OrderServiceTask::where('cn_package_id', $package->id)->count());
        $this->assertFalse(DB::table('order_service_charges')->where('order_id', $order->id)->exists());
    }

    public function test_other_customer_cannot_accept_service_for_this_order(): void
    {
        $order = $this->order();
        $this->historicalInspection($order);
        $other = Customer::create(['code' => 'KG-'.Str::random(12), 'name' => 'Other', 'phone' => '0900000000', 'status' => 'active']);
        $account = CustomerAccount::create(['customer_id' => $other->id, 'email' => Str::uuid().'@consignment.test', 'password' => 'test-password-123', 'status' => 'active']);
        $request = OrderServiceRequest::where('order_id', $order->id)->firstOrFail();
        $this->expectException(HttpException::class);
        app(ValueAddedService::class)->cancel($request->id, $account->id, null, 'Không được hủy đơn khách khác');
    }

    public function test_customer_api_enforces_feature_gate_and_ownership(): void
    {
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $this->getJson('/customer-portal/consignments/options')->assertStatus(503);
        config(['consignment.enabled' => true]);
        $this->getJson('/customer-portal/consignments/options')->assertOk()->assertJsonPath('warehouses.0.customer_code', $this->customer->code);
        $order = $this->order();
        $this->getJson('/customer-portal/consignments/'.$order->id)->assertOk()->assertJsonPath('order.order_code', $order->order_code);
        $this->getJson('/customer-portal/orders/'.$order->id)->assertNotFound();
        $other = Customer::create(['code' => 'KG-'.Str::random(12), 'name' => 'Other', 'phone' => '0900000000', 'status' => 'active']);
        $foreign = Order::create(['order_code' => 'FOREIGN-'.Str::uuid(), 'customer_id' => $other->id]);
        $foreign->forceFill(['service_order_kind' => 'consignment'])->save();
        $this->getJson('/customer-portal/consignments/'.$foreign->id)->assertNotFound();
        $this->getJson('/customer-portal/consignments')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_customer_list_with_measured_packages_preserves_per_order_progress(): void
    {
        config(['consignment.enabled' => true]);
        $orders = [];
        foreach (['legacy', 'settlement_only'] as $kind) {
            $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input());
            if ($kind === 'legacy') {
                $detail = $order->consignmentDetail;
                $snapshot = $detail->warehouse_snapshot;
                unset($snapshot['payment_policy']);
                $detail->update(['warehouse_snapshot' => $snapshot]);
            }
            $tracking = $order->orderTrackings()->sole();
            $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
            $package->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number,
                'weight' => 5, 'actual_length' => 20, 'actual_width' => 30, 'actual_height' => 40]);
            $this->verify($package);
            if ($kind === 'legacy') app(ConsignmentReceiving::class)->finish($package->id, $this->actor->id);
            $orders[] = $order;
        }
        $readiness = app(ConsignmentReadiness::class);
        $page = $readiness->inspectPage(Order::whereIn('id', array_column($orders, 'id'))->get());
        foreach ($orders as $order) $this->assertEquals($readiness->inspect($order), $page[$order->id]);
        $this->assertSame(1, $page[$orders[0]->id]['assembly']['package_complete']);
        $this->assertSame(0, $page[$orders[1]->id]['assembly']['package_complete']);
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $this->getJson('/customer-portal/consignments')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('stats.total', 2);
        foreach ($orders as $order) {
            $this->getJson('/customer-portal/consignments?search='.$order->order_code)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $order->id)->assertJsonPath('stats.total', 2);
            $this->getJson('/customer-portal/consignments/'.$order->id)->assertOk()->assertJsonPath('order.id', $order->id);
        }
        $this->getJson('/customer-portal/consignments?status='.$orders[0]->fresh()->status)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/customer-portal/consignments?status=cancelled')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('stats.total', 2);
    }

    public function test_rate_api_validates_publishing_and_does_not_modify_purchase(): void
    {
        $role = Role::create(['name' => 'Vas rates QA', 'permissions' => ['purchase_fees.read', 'purchase_fees.update', 'purchase_fees.publish']]);
        $this->actor->update(['role_id' => $role->id]);
        $this->actingAs($this->actor->fresh(), 'api');
        $purchase = DB::table('fee_services')->where('code', 'PURCHASE')->first();
        $serviceId = DB::table('fee_services')->where('code', 'WOOD_PACKING')->value('id');
        $rules = ConsignmentVasQaSeeder::rules()['WOOD_PACKING'];
        $payload = ['service_id' => $serviceId, 'name' => 'QA wood v2', 'effective_from' => now()->subMinute()->toIso8601String(), 'rules' => $rules];
        $response = $this->postJson('/api/value-added-rates/save', $payload)->assertCreated();
        $id = $response->json('id');
        $this->postJson('/api/value-added-rates/'.$id.'/transition', ['action' => 'publish'])->assertOk()->assertJsonPath('status', 'published');
        $this->postJson('/api/value-added-rates/preview', ['card_id' => $id, 'quantities' => ['actual_kg' => '10', 'm3' => '0.1']])->assertOk()->assertJsonPath('amount_vnd', 150000);
        $this->postJson('/api/value-added-rates/save', $payload + ['id' => $id])->assertStatus(409);
        $second = $this->postJson('/api/value-added-rates/save', $payload)->assertCreated()->json('id');
        $this->postJson('/api/value-added-rates/'.$second.'/transition', ['action' => 'publish'])->assertStatus(409);
        $payload['rules']['components'][0]['bands'][1]['from'] = '9';
        $this->postJson('/api/value-added-rates/save', $payload)->assertUnprocessable();
        $this->assertEquals($purchase, DB::table('fee_services')->where('code', 'PURCHASE')->first());
    }

    public function test_warehouse_actor_without_permission_or_assignment_is_rejected(): void
    {
        $order = $this->order();
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn + 100000]]]);
        $this->expectException(HttpException::class);
        $this->verify($package);
    }


    public function test_new_consignment_uses_settlement_only_policy_without_creating_a_deposit(): void
    {
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input());
        $this->assertTrue(\App\Services\Payments\ConsignmentShippingDeposit::settlementOnly($order->consignmentDetail));
        $this->assertNull($order->consignmentDetail->shipping_deposit_voucher_id);
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions, 'payment_vouchers.create']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        foreach ([
            fn () => $engine->quote($order),
            fn () => $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(),
                'scope_hash' => str_repeat('a', 64), 'quote_hash' => str_repeat('b', 64)]),
        ] as $operation) {
            try { $operation(); $this->fail('New consignment deposit must be rejected.'); }
            catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        }
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
    }

    public function test_settlement_only_dispatch_and_settlement_keep_finance_hold_and_actual_goods_zero(): void
    {
        [$order, $package] = $this->depositReady();
        $detail = $order->consignmentDetail()->firstOrFail();
        $detail->update(['warehouse_snapshot' => [...$detail->warehouse_snapshot, 'payment_policy' => 'settlement_only_v1']]);
        $order->unsetRelation('consignmentDetail');
        $batch = \App\Models\CnBatch::create(['batch_code' => 'QA-NO-DEPOSIT-'.Str::random(12),
            'warehouse_id' => $this->cn, 'destination_warehouse_id' => $detail->vn_warehouse_id, 'status' => 'pending']);
        $batch->forceFill(['cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route])->save();
        $dispatch = app(\App\Services\Warehouses\China\ConsignmentDispatch::class);
        $dispatch->assertBatchScope($batch, collect([$package]));
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
        config(['cross_border.customer_billing_enabled' => true]);
        $settlement = app(\App\Services\Orders\ConsignmentSettlement::class);
        $vn = $this->receiveAtVietnam($package, 5, function ($taxBatch) {
        $taxBatch->forceFill(['tax_confirmation_required' => true, 'status' => 'exporting',
            'journey_status' => 'import_customs_processing', 'departed_at' => now()->subHour()])->save();
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions,
            'cn_batches.read', 'cn_batches.journey_read', 'cn_batches.journey_update', 'cn_batches.customs_import', 'cn_batches.tax_read']]);
        $actor = $this->actor->fresh();
        $this->actingAs($actor, 'api');
        $tax = app(\App\Services\Warehouses\China\ImportTaxEstimate::class);
        $view = $tax->view($taxBatch);
        $tax->save($taxBatch, $actor, ['request_key' => (string) Str::uuid(), 'version' => $view['version'],
            'cargo_token' => $view['cargo_token'], 'items' => array_map(fn ($row) => [
                'id' => $row['id'], 'customs_value' => '100000', 'duty_rate' => '10', 'vat_rate' => '10',
                'unsupported' => false, 'note' => 'QA synthetic tax basis'], $view['goods'])]);
        $savedTax = $tax->view($taxBatch);
        app(\App\Services\Warehouses\China\BatchJourney::class)->transition($taxBatch->id, [
            'request_key' => (string) Str::uuid(), 'expected_status' => 'import_customs_processing',
            'next_status' => 'import_customs_cleared', 'occurred_at' => now()->toIso8601String(),
            'source' => 'partner_notification', 'reference' => 'QA-NO-DEPOSIT-TAX',
            'return_occurred_at' => now()->toIso8601String()], $actor);
        $this->assertSame('estimated', $tax->view($taxBatch)['status']);
        $taxBatch->forceFill(['status' => 'arrived_vn'])->save();
        $confirmation = [
            'customs_record_id' => $tax->view($taxBatch)['customs_record_id'], 'request_key' => (string) Str::uuid(),
            'tax_reconciled' => '1', 'tax_obligation' => 'fulfilled',
            'tax_version' => $savedTax['version'], 'cargo_token' => $savedTax['cargo_token']];
        $url = '/api/cn-batches/'.$taxBatch->id.'/import-tax/confirm';
        $this->postJson($url, $confirmation)->assertOk()->assertJsonPath('status', 'confirmed');
        $this->postJson($url, $confirmation)->assertOk();
        $this->postJson($url, [...$confirmation, 'request_key' => (string) Str::uuid()])->assertConflict();
        });
        $settlement->assertPackages(collect([$vn]));
        $this->assertSame(0, $settlement->availableDeposits([$order->id]));
        $preview = app(\App\Services\Payments\PaymentVoucherService::class)->preview(['package_ids' => [$vn->id]]);
        $this->assertSame(0.0, (float) $preview['product_total']);
        $this->assertSame(0.0, (float) $preview['deposit_applied']);
        $this->assertGreaterThan(0, $preview['import_duty_total']);
        $this->assertGreaterThan(0, $preview['import_vat_total']);
        $this->assertGreaterThan(0, $preview['total_amount'] ?? $preview['gross_total']);
        $voucher = app(\App\Services\Payments\PaymentVoucherService::class)->create([
            'package_ids' => [$vn->id], 'request_uuid' => (string) Str::uuid(),
            'delivery_method' => 'pickup_at_warehouse', 'vn_warehouse_id' => $vn->receipt->vn_warehouse_id,
            'payment_method_expected' => 'cash', 'customs_tax_quote_hash' => $preview['customs_tax_quote_hash'],
            'storage_quote_hash' => $preview['storage_quote_hash'],
        ]);
        $this->assertSame((int) $preview['total_amount'], (int) $voucher->total_amount);
        $this->assertSame(0, (int) $voucher->deposit_applied);
        $this->assertSame(0, $voucher->items()->whereIn('item_type', ['order_amount', 'purchase_fee', 'deposit_applied'])->count());
        $this->assertGreaterThan(0, $voucher->items()->where('item_type', 'import_duty')->sum('amount'));
        $this->assertGreaterThan(0, $voucher->items()->where('item_type', 'import_vat')->sum('amount'));

        $detail->update(['warehouse_snapshot' => [...$detail->warehouse_snapshot, 'finance_hold' => true]]);
        try { $dispatch->assertBatchScope($batch, collect([$package])); $this->fail('Finance hold must gate dispatch.'); }
        catch (\App\Exceptions\CnPackageInputException $e) { $this->assertStringContainsString(\App\Services\Orders\ConsignmentPilot::MESSAGE, $e->getMessage()); }
        $this->expectException(HttpException::class);
        $settlement->assertPackages(collect([$vn]));
    }

    private function depositReady(?string $storageConsent = null, ?\Illuminate\Support\Carbon $receivedAt = null): array
    {
        $role = $this->actor->role;
        $role->update(['permissions' => ['orders.read', 'orders.update', 'cn_packages.update', 'payment_vouchers.create', 'payments.confirm', 'invoices.create']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $tier = \App\Models\VipTier::create(['code' => 'KGVIP-'.Str::random(8), 'name' => 'QA65', 'priority' => 9999, 'minimum_spend_vnd' => 0,
            'base_deposit_percent' => '65.00', 'deposit_policy_enabled' => true, 'is_active' => true]);
        $this->customer->forceFill(['vip_tier_id' => $tier->id])->save();
        \App\Models\PaymentAccount::where('is_default', true)->update(['is_default' => false]);
        \App\Models\PaymentAccount::create(['bank_name' => 'QA Bank', 'bank_code' => 'QA', 'account_number' => 'QA-NOT-LIVE', 'account_holder' => 'QA', 'is_default' => true, 'is_active' => true]);
        $rates = DB::table('shipping_rates')->where('cross_border_route_id', $this->route)->where('cross_border_service_id', $this->service)->pluck('id');
        DB::table('shipping_rates')->whereIn('id', $rates)->update(['calculation_method' => 'whole_weight']);
        DB::table('shipping_rate_details')->whereIn('rate_id', $rates)->update(['price' => '49000', 'price_per_kg' => '49000']);
        $input = $this->input();
        if ($storageConsent !== null) $input['storage_fee_consent_hash'] = $storageConsent;
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $legacy = $order->consignmentDetail;
        $snapshot = $legacy->warehouse_snapshot;
        unset($snapshot['payment_policy']);
        $legacy->update(['warehouse_snapshot' => $snapshot]);
        $order->unsetRelation('consignmentDetail');
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $tracking = $order->orderTrackings()->sole();
        $package->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number,
            'received_at' => $receivedAt ?? $package->received_at]);
        $this->measure($package, 'initial', '5');
        $this->verify($package);
        $this->measure($package, 'final', '5');
        app(ConsignmentReceiving::class)->finish($package->id, $this->actor->id);
        return [$order, $package];
    }

    public function test_final_basis_service_records_physical_work_then_prices_from_final_measurement_without_deadlock(): void
    {
        $order = $this->order();
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $this->verify($package);
        $this->measure($package, 'initial', '5');
        $serviceId = DB::table('fee_services')->where('code', 'WOOD_PACKING')->value('id');
        $card = FeeRateCard::where('service_id', $serviceId)->where('status', 'draft')->firstOrFail();
        $rules = ConsignmentVasQaSeeder::rules()['WOOD_PACKING'];
        $rules['measurement_basis'] = 'final';
        $rules['minimum_fee_vnd'] = '0';
        $rules['components'] = [['basis_unit' => 'actual_kg', 'method' => 'flat_tier', 'bands' => [['from' => '0', 'to' => null, 'unit_price_vnd' => '1000']]]];
        $card->update(['quantity_rules' => json_encode($rules)]);
        $request = $this->request($order, 'WOOD_PACKING');
        $task = $request->tasks()->firstOrFail();
        try { $this->measure($package, 'final', '7'); $this->fail('Unperformed work allowed final measurement'); }
        catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
        $input = ['quantity' => 1, 'evidence' => ['qa-verified-wood-before-and-after'], 'note' => 'QA physical wood packing completed; awaiting final weighing.', 'confirmed_cost_vnd' => 0];
        $engine = app(ValueAddedService::class);
        $work = $engine->complete($task->id, $this->actor->id, $input);
        $this->assertSame('in_progress', $work->status);
        $this->assertNotEmpty($work->calculation_snapshot['work_confirmed_at']);
        $this->assertNull($work->completed_at);
        $this->assertNull($work->amount_vnd);
        $this->assertSame(0, DB::table('order_service_charge_lines')->where('service_task_id', $task->id)->count());
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order)['ready_for_deposit']);
        $engine->complete($task->id, $this->actor->id, $input);
        try { $engine->complete($task->id, $this->actor->id, [...$input, 'note' => 'QA attempted rewrite']); $this->fail('Confirmed physical evidence rewritten'); }
        catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $final = $this->measure($package, 'final', '7');
        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertSame(7000, (int) $task->amount_vnd);
        $this->assertSame($final->id, $task->calculation_snapshot['measurement_id']);
        $this->assertSame(0, (int) $task->confirmed_cost_vnd);
        $this->assertStringNotContainsString('confirmed_cost', json_encode($task->calculation_snapshot));
        $this->assertTrue(app(ConsignmentReadiness::class)->inspect($order)['ready_for_deposit']);
        $engine->complete($task->id, $this->actor->id, $input);
        $this->assertSame(1, DB::table('order_service_charge_lines')->where('service_task_id', $task->id)->count());
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'vas_work_recorded')->where('entity_id', $order->id)->count());
        try { $this->measure($package, 'final', '8'); $this->fail('A changed final measurement left an old final-basis fee in place'); }
        catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $this->assertSame(7000, (int) $task->fresh()->amount_vnd);
        $this->assertSame(2, CnPackageMeasurement::where('cn_package_id', $package->id)->count());
        config(['consignment.enabled' => true]);
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        foreach (['/customer-portal/consignments/'.$order->id, '/customer-portal/orders/'.$order->id.'/value-added-services'] as $path) {
            $response = $this->getJson($path)->assertOk();
            $public = json_encode($response->json('services'));
            foreach (['confirmed_cost_vnd', 'request_hash', 'work_hash', 'work_request_hash', 'priced_by'] as $privateKey) {
                $this->assertStringNotContainsString('"'.$privateKey.'"', $public);
            }
            $this->assertSame(7000, $response->json('services.0.tasks.0.amount_vnd'));
            $this->assertSame($final->id, $response->json('services.0.tasks.0.calculation_snapshot.measurement_id'));
        }
        $this->actor->role->update(['permissions' => ['orders.read']]);
        $this->actingAs($this->actor->fresh(), 'api');
        try { $engine->complete($task->id, $this->actor->id, $input); $this->fail('Revoked operator replayed service completion'); }
        catch (HttpException $error) { $this->assertSame(403, $error->getStatusCode()); }
    }

    public function test_final_basis_services_preserve_physical_sequence_freeze_evidence_and_ignore_an_older_final(): void
    {
        $order = $this->order();
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $this->verify($package);
        $this->measure($package, 'initial', '5');
        $oldFinal = $this->measure($package, 'final', '5');
        $requests = [];
        foreach (['SHOCK_PROTECTION', 'WOOD_PACKING'] as $code) {
            $serviceId = DB::table('fee_services')->where('code', $code)->value('id');
            $card = FeeRateCard::where('service_id', $serviceId)->where('status', 'draft')->firstOrFail();
            $rules = ConsignmentVasQaSeeder::rules()[$code];
            $rules['measurement_basis'] = 'final';
            $card->update(['quantity_rules' => json_encode($rules)]);
            $requests[$code] = $this->request($order, $code)->tasks()->firstOrFail();
        }
        $input = ['quantity' => 1, 'evidence' => ['qa-existing-physical-proof'], 'note' => 'QA physical work confirmed before actual new final measurement.'];
        $engine = app(ValueAddedService::class);
        try { $engine->complete($requests['WOOD_PACKING']->id, $this->actor->id, $input); $this->fail('Wood work preceded required shock protection'); }
        catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
        foreach ($requests as $task) {
            $work = $engine->complete($task->id, $this->actor->id, $input);
            $this->assertSame('in_progress', $work->status);
            $this->assertSame($oldFinal->id, $work->calculation_snapshot['measurement_floor_id']);
            $this->assertNull($work->amount_vnd);
        }
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order)['ready_for_deposit']);
        $controller = app(\App\Http\Controllers\ConsignmentOperationsController::class);
        $target = $requests['WOOD_PACKING'];
        $remove = \Illuminate\Http\Request::create('/', 'POST', ['path' => 'service-evidence/'.$target->id.'/qa-proof.png']);
        $remove->setUserResolver(fn () => $this->actor);
        try { $controller->removeEvidence($remove, $target->id); $this->fail('Confirmed-work image could be removed'); }
        catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $final = $this->measure($package, 'final', '7');
        foreach ($requests as $task) {
            $task->refresh();
            $this->assertSame('completed', $task->status);
            $this->assertSame($final->id, $task->calculation_snapshot['measurement_id']);
            DB::table('order_service_tasks')->where('id', $task->id)->update(['completed_at' => $final->measured_at->copy()->addSecond()]);
        }
        $this->assertSame(105000, (int) DB::table('order_service_charge_lines')->whereIn('service_task_id', collect($requests)->pluck('id'))->sum('amount_vnd'));
        $this->assertTrue(app(ConsignmentReadiness::class)->inspect($order)['ready_for_deposit'], 'Pricing after the physical final must not require another measurement');
    }

    public function test_shipping_deposit_uses_retail_freight_and_vip_only_and_is_idempotent(): void
    {
        [$order] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $this->assertSame(245000, $quote['shipping_total_vnd']);
        $this->assertSame(159250, $quote['deposit_amount_vnd']);
        $input = ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']];
        $voucher = $engine->create($order->id, $input);
        $this->assertSame('shipping_deposit', $voucher->voucher_type);
        $this->assertSame($voucher->id, $engine->create($order->id, $input)->id);
        $this->assertSame(0, $order->fresh()->product_total_vnd);
        $this->assertSame('waiting_cn_warehouse', $order->fresh()->status);
        $this->assertSame(245000, $voucher->financial_snapshot['original_gross_vnd']);
        $this->assertSame(159250, (int) $voucher->remaining_amount);
        $this->assertSame(['international_freight'], array_values(array_unique(array_column($voucher->financial_snapshot['components'], 'component_type'))));
        $notification = \App\Models\CustomerNotification::where('payment_voucher_id', $voucher->id)->where('type', 'deposit_requested')->sole();
        $this->assertStringContainsString('vận chuyển', $notification->title);
    }

    public function test_deposit_confirmation_rejects_changed_price_or_vip_even_when_physical_scope_is_unchanged(): void
    {
        [$order] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $input = ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']];
        $this->customer->vipTier->update(['base_deposit_percent' => '75.00']);
        try { $engine->create($order->id, $input); $this->fail('Changed VIP policy must require a new confirmation.'); }
        catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $this->customer->vipTier->update(['base_deposit_percent' => '65.00']);
        $rates = DB::table('shipping_rates')->where('cross_border_route_id', $this->route)->where('cross_border_service_id', $this->service)->pluck('id');
        DB::table('shipping_rate_details')->whereIn('rate_id', $rates)->update(['price' => '50000', 'price_per_kg' => '50000']);
        $newQuote = $engine->quote($order);
        $this->assertSame($quote['scope_hash'], $newQuote['scope_hash']);
        $this->assertNotSame($quote['quote_hash'], $newQuote['quote_hash']);
        try { $engine->create($order->id, $input); $this->fail('Changed retail tariff must require a new confirmation.'); }
        catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
        $voucher = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $newQuote['scope_hash'], 'quote_hash' => $newQuote['quote_hash']]);
        $this->assertSame(162500, (int) $voucher->total_amount);
        $this->customer->vipTier->update(['base_deposit_percent' => '90.00']);
        $this->assertSame(162500, $engine->quote($order)['deposit_amount_vnd']);
    }

    public function test_declaration_amendment_is_versioned_owned_audited_and_replay_safe(): void
    {
        $order = $this->order();
        $input = ['idempotency_key' => (string) Str::uuid(), 'expected_version' => 1, 'reason' => 'Khách sửa số lượng trước khi gửi hàng.', 'accept_change' => true,
            'items' => $order->items->map(fn ($item) => ['id' => $item->id, 'product_name' => $item->product_name, 'quantity' => 7, 'unit_cny' => '114.3214', 'unit_vnd' => '38500'])->all()];
        $engine = app(\App\Services\Orders\ConsignmentAmendment::class);
        $engine->amend($order, $input, $this->account->id, null);
        $engine->amend($order, $input, $this->account->id, null);
        $this->assertSame(2, (int) \App\Models\OrderConsignmentDetail::where('order_id', $order->id)->value('declaration_version'));
        $this->assertSame([7, 7, 7], $order->items()->pluck('quantity')->all());
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'consignment_declaration_amended')->where('entity_id', $order->id)->count());
        $this->assertSame(0, (int) $order->fresh()->product_total_vnd);
        $input['idempotency_key'] = (string) Str::uuid();
        $this->expectException(HttpException::class);
        $engine->amend($order, $input, $this->account->id, null);
    }

    public function test_one_sku_can_span_trackings_and_received_tracking_stays_unchanged_when_adding_another(): void
    {
        $order = $this->order(); $item = $order->items()->firstOrFail();
        $tracking = app(\App\Services\Orders\ConsignmentTracking::class);
        $first = ['tracking_number' => 'QA-SF-'.Str::random(12), 'carrier' => 'QA carrier', 'items' => [['order_item_id' => $item->id, 'quantity' => 2]]];
        $saved = $tracking->replace($order, ['reason' => 'Khách khai báo vận đơn gửi hàng đợt đầu.', 'trackings' => [$first]], $this->account->id, null);
        $first['id'] = $saved[0]['id'];
        $package = $this->package($order, [$item->id => 2]);
        $package->update(['order_tracking_id' => $first['id']]);
        $second = ['tracking_number' => 'QA-SF-'.Str::random(12), 'items' => [['order_item_id' => $item->id, 'quantity' => 3]]];
        $result = $tracking->replace($order, ['reason' => 'Khách bổ sung vận đơn cho phần hàng còn lại.', 'trackings' => [$first, $second]], $this->account->id, null);
        $this->assertCount(2, $result);
        $this->assertSame([2, 3], array_map(fn ($row) => (int) $row['tracking_items'][0]['quantity'], $result));
        $this->assertSame($first['id'], $package->fresh()->order_tracking_id);
        $first['items'][0]['quantity'] = 1;
        $this->expectException(HttpException::class);
        $tracking->replace($order, ['reason' => 'Không được sửa dữ liệu vận đơn đã tiếp nhận.', 'trackings' => [$first, $second]], $this->account->id, null);
    }

    public function test_changed_sku_description_requires_receipt_verification_again_and_preserves_old_evidence(): void
    {
        $order = $this->order();
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $this->verify($package);
        $proof = DB::table('consignment_receipt_verifications')->where('cn_package_id', $package->id)->value('evidence');
        $items = $order->items()->get()->map(fn ($item) => ['id' => $item->id, 'product_name' => $item->product_name.' đã sửa mô tả', 'quantity' => $item->quantity])->all();
        app(\App\Services\Orders\ConsignmentAmendment::class)->amend($order, ['idempotency_key' => (string) Str::uuid(), 'expected_version' => 1,
            'reason' => 'Khách xác nhận sửa mô tả để kho kiểm tra lại SKU.', 'accept_change' => true, 'items' => $items], $this->account->id, null);
        $this->assertSame('needs_review', DB::table('consignment_receipt_verifications')->where('cn_package_id', $package->id)->value('status'));
        $this->assertSame($proof, DB::table('consignment_receipt_verifications')->where('cn_package_id', $package->id)->value('evidence'));
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($order)['received_all']);
        $this->verify($package);
        $this->assertTrue(app(ConsignmentReadiness::class)->inspect($order)['received_all']);
        $audit = \App\Models\AuditLog::where('action', 'consignment_declaration_amended')->where('entity_id', $order->id)->sole();
        $this->assertSame([$package->id], $audit->after_data['invalidated_verification_package_ids']);
        $this->assertCount(3, $audit->after_data['declarations']);
    }

    public function test_shipping_deposit_partial_overpayment_and_manual_replay_keep_purchase_state(): void
    {
        [$order] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $voucher = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        $payments = app(\App\Services\Payments\PaymentVoucherService::class);
        $firstInput = ['amount' => 100000, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()];
        $partial = $payments->confirmTransaction($voucher->id, $firstInput);
        $this->assertSame('partial_paid', $partial->status);
        $this->assertSame(59250, (int) $partial->remaining_amount);
        $payments->confirmTransaction($voucher->id, $firstInput);
        $this->assertSame(1, $voucher->transactions()->count());
        $paid = $payments->confirmTransaction($voucher->id, ['amount' => 70000, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);
        $this->assertSame('paid', $paid->status);
        $this->assertSame(0, (int) $paid->remaining_amount);
        $this->assertSame(10750, (int) \App\Models\CustomerBalanceLedger::where('payment_voucher_id', $voucher->id)->where('type', 'credit')->sum('amount'));
        $this->assertSame('waiting_cn_warehouse', $order->fresh()->status);
        $this->assertSame(0, (int) $order->fresh()->deposit_paid_amount_vnd);
    }

    public function test_shipping_deposit_auto_intent_and_signed_webhook_replay_do_not_purchase_or_invoice(): void
    {
        [$order] = $this->depositReady();
        $account = \App\Models\PaymentAccount::where('is_default', true)->sole();
        config(['sepay.enabled' => true, 'sepay.webhook_enabled' => true, 'sepay.deposit_auto_confirmation_enabled' => true, 'sepay.direct_voucher_payment_enabled' => false,
            'sepay.webhook_secret' => 'qa-consignment-webhook', 'sepay.timestamp_tolerance_seconds' => 300,
            'sepay.verified_accounts' => [['enabled' => true, 'payment_account_id' => $account->id, 'sepay_account_id' => 'qa-consignment-only',
                'bank_code' => $account->bank_code, 'account_number' => $account->account_number]]]);
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $voucher = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        $intent = \App\Models\CustomerPaymentIntent::where('payment_voucher_id', $voucher->id)->sole();
        $this->assertSame('shipping_deposit', $intent->metadata['purpose']);
        $this->assertSame($intent->reference, $voucher->fresh()->transfer_content);
        $payload = ['id' => 'KG-WH-'.Str::random(10), 'gateway' => $account->bank_code, 'accountNumber' => $account->account_number,
            'transactionDate' => now()->toIso8601String(), 'code' => $intent->reference, 'content' => $intent->reference,
            'transferType' => 'in', 'transferAmount' => 159250, 'referenceCode' => 'QA-NOT-LIVE'];
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $time = (string) now()->timestamp;
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SEPAY_TIMESTAMP' => $time,
            'HTTP_X_SEPAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $time.'.'.$raw, 'qa-consignment-webhook')];
        $this->call('POST', '/api/webhooks/sepay', [], [], [], $headers, $raw)->assertOk()->assertJsonPath('event_status', 'processed');
        $this->call('POST', '/api/webhooks/sepay', [], [], [], $headers, $raw)->assertOk()->assertJsonPath('event_status', 'processed');
        $this->assertSame(1, $voucher->transactions()->count());
        $this->assertSame('paid', $voucher->fresh()->status);
        $this->assertSame(0, $voucher->invoice()->count());
        $this->assertSame(0, (int) $order->fresh()->deposit_paid_amount_vnd);
        $this->assertSame('waiting_cn_warehouse', $order->fresh()->status);
    }

    public function test_wallet_pays_shipping_deposit_once_and_preserves_purchase_deposit_fields(): void
    {
        [$order] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $voucher = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        app(\App\Services\Payments\CustomerLedgerService::class)->credit($order->customer_id, 200000, 'deposit', 'QA TEST synthetic wallet funding');
        $finance = app(\App\Services\Payments\CustomerFinanceService::class);
        $key = (string) Str::uuid();
        $first = $finance->payVoucherFromWallet($order->customer_id, $voucher->id, $key);
        $again = $finance->payVoucherFromWallet($order->customer_id, $voucher->id, $key);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(40750, app(\App\Services\Payments\CustomerLedgerService::class)->balance($order->customer_id, true));
        $this->assertSame('paid', $voucher->fresh()->status);
        $this->assertSame(0, (int) $order->fresh()->deposit_paid_amount_vnd);
        $this->assertSame(1, $voucher->transactions()->count());
        $this->assertSame(0, $voucher->invoice()->count());
    }

    public function test_shipping_deposit_freezes_measurements_and_new_packages(): void
    {
        [$order, $package] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        $this->expectException(HttpException::class);
        $this->measure($package, 'final', '6');
    }

    public function test_batch_edit_cannot_replace_measurements_bound_to_shipping_deposit(): void
    {
        [$order, $package] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        $package->refresh();
        $before = $package->only(['weight', 'actual_length', 'actual_width', 'actual_height']);
        $batch = \App\Models\CnBatch::create(['batch_code' => 'QA-LOCK-'.Str::random(12), 'warehouse_id' => $this->cn, 'status' => 'pending']);
        $batch->packages()->attach($package->id);
        try {
            app(\App\GraphQL\Resolvers\CnBatchResolver::class)->update(null, ['id' => $batch->id, 'input' => [
                'note' => 'Must roll back with the invalid package edit',
                'packages' => [['id' => $package->id, 'tracking_number' => $package->tracking_number, 'weight' => 99]],
            ]]);
            $this->fail('Batch editing must not overwrite a funded parcel measurement.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
            $this->assertStringContainsString('phiếu cọc vận chuyển', $error->getMessage());
        }
        $this->assertSame($before, $package->fresh()->only(array_keys($before)));
        $this->assertNull($batch->fresh()->note);
        $this->assertCount(1, $batch->packages()->get());
    }

    public function test_zero_percent_vip_requires_locked_policy_and_never_creates_a_zero_voucher(): void
    {
        [$order, $package] = $this->depositReady();
        $this->customer->vipTier->update(['base_deposit_percent' => '0.00']);
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $this->assertSame(0, $quote['deposit_amount_vnd']);
        $batch = new \App\Models\CnBatch(['warehouse_id' => $this->cn, 'destination_warehouse_id' => \App\Models\OrderConsignmentDetail::where('order_id', $order->id)->value('vn_warehouse_id')]);
        $batch->forceFill(['cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route]);
        $dispatch = app(\App\Services\Warehouses\China\ConsignmentDispatch::class);
        try { $dispatch->assertBatchScope($batch, collect([$package])); $this->fail('An unlocked zero percent policy must not authorize dispatch.'); }
        catch (\App\Exceptions\CnPackageInputException $error) { $this->assertSame(422, $error->status); }
        $input = ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']];
        $engine->confirmZeroDeposit($order->id, $input);
        $engine->confirmZeroDeposit($order->id, $input);
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'shipping_zero_deposit_confirmed')->where('entity_id', $order->id)->count());
        $dispatch->assertBatchScope($batch, collect([$package]));
        $this->customer->vipTier->update(['base_deposit_percent' => '80.00']);
        $this->assertSame(0, $engine->quote($order)['deposit_amount_vnd']);
        $vn = new \App\Models\VnPackage(['cn_package_id' => $package->id]);
        $vn->setRelation('cnPackage', $package);
        app(\App\Services\Orders\ConsignmentSettlement::class)->assertPackages(collect([$vn]));
        $this->expectException(HttpException::class);
        $this->measure($package, 'final', '6');
    }

    public function test_consignment_departure_requires_real_dispatch_and_records_milestone_once(): void
    {
        [$order, $package] = $this->depositReady();
        $this->customer->vipTier->update(['base_deposit_percent' => '0.00']);
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $engine->confirmZeroDeposit($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        $detail = \App\Models\OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
        $batch = \App\Models\CnBatch::create(['batch_code' => 'QA-DEPART-'.Str::random(12), 'warehouse_id' => $this->cn,
            'destination_warehouse_id' => $detail->vn_warehouse_id, 'status' => 'pending']);
        $batch->forceFill(['cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route])->save();
        $batch->packages()->attach($package->id);
        $dispatch = app(\App\Services\Warehouses\China\ConsignmentDispatch::class);
        try { $dispatch->recordDeparture($batch, collect([$package])); $this->fail('Pending batch cannot advance order milestone.'); }
        catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $this->assertNotSame('shipped', $order->fresh()->status);
        $batch->update(['status' => 'exporting', 'handed_over_at' => now()]);
        $dispatch->recordDeparture($batch, collect([$package]));
        $dispatch->recordDeparture($batch, collect([$package]));
        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'consignment_departed')->where('entity_id', $order->id)->count());
        $this->assertSame(0, (int) $order->fresh()->product_total_vnd);
    }

    public function test_batch_move_checks_staff_scope_and_rolls_back_incompatible_destination(): void
    {
        [$order, $package] = $this->depositReady();
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions, 'cn_batches.read', 'cn_batches.update']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $this->customer->vipTier->update(['base_deposit_percent' => '0.00']);
        $deposit = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $deposit->quote($order);
        $deposit->confirmZeroDeposit($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        $offer = app(\App\Services\Orders\CrossBorderShipping::class)->offerings()->where('route_id', $this->route)->where('service_id', $this->service)->firstOrFail();
        $createBatch = function () use ($offer) {
            $batch = new \App\Models\CnBatch(['batch_code' => 'QA-MOVE-'.Str::random(12), 'warehouse_id' => $this->cn,
                'destination_warehouse_id' => $offer->route->vn_warehouse_id, 'status' => 'pending', 'shipping_type' => 'normal']);
            $batch->forceFill(['cross_border_route_id' => $this->route, 'cross_border_service_id' => $this->service,
                'logistics_partner_id' => $offer->partner_id])->save();
            return $batch;
        };
        $source = $createBatch();
        $target = $createBatch();
        $source->packages()->attach($package->id);
        $other = \App\Models\VnWarehouse::create(['code' => 'QA-MOVE-'.Str::random(8), 'name' => 'Alternate QA', 'status' => 'active']);
        $target->update(['destination_warehouse_id' => $other->id]);
        $request = fn () => $this->postJson('/graphql', ['query' => 'mutation($source:ID!,$code:String!,$order:String!){moveConsignmentBatchGroup(from_batch_id:$source,destination_code:$code,order_code:$order,reason:"QA test whole order reassignment"){id total_packages}}',
            'variables' => ['source' => (string) $source->id, 'code' => $target->batch_code, 'order' => $order->order_code]])->assertOk();
        $request()->assertJsonPath('errors.0.extensions.code', 'CONSIGNMENT_DISPATCH_BLOCKED');
        $this->assertSame([$package->id], $source->packages()->get()->modelKeys());
        $this->assertCount(0, $target->packages()->get());
        $target->update(['destination_warehouse_id' => $offer->route->vn_warehouse_id]);
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => []]]);
        $this->assertNotEmpty($request()->json('errors'));
        $this->assertSame([$package->id], $source->packages()->get()->modelKeys());
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn]]]);
        $request()->assertJsonMissingPath('errors')->assertJsonPath('data.moveConsignmentBatchGroup.id', (string) $target->id);
        $this->assertCount(0, $source->packages()->get());
        $this->assertSame([$package->id], $target->packages()->get()->modelKeys());
        $this->assertSame(1, $target->fresh()->total_packages);
        $this->assertNotEmpty($request()->json('errors'));
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'cn_batch_consignment_group_moved')->where('entity_id', $source->id)->count());
    }

    public function test_unpaid_shipping_deposit_cancellation_closes_pending_intents_and_allows_new_version(): void
    {
        [$order] = $this->depositReady();
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions, 'payment_vouchers.update']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $voucher = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        $original = $voucher->financial_snapshot;
        $intent = \App\Models\CustomerPaymentIntent::create(['customer_id' => $order->customer_id, 'payment_voucher_id' => $voucher->id,
            'payment_account_id' => $voucher->payment_account_id, 'type' => 'voucher_payment', 'provider' => 'sepay', 'reference' => 'VT'.Str::upper(Str::random(24)),
            'amount_vnd' => 159250, 'idempotency_key' => (string) Str::uuid(), 'status' => 'pending', 'expires_at' => now()->addHour(), 'metadata' => []]);
        app(\App\Services\Payments\PaymentVoucherService::class)->cancel($voucher->id, 'QA TEST customer requests a corrected declaration before paying.');
        $this->assertSame('cancelled', $intent->fresh()->status);
        $items = $order->items()->get()->map(fn ($item) => ['id' => $item->id, 'product_name' => $item->product_name, 'quantity' => $item->quantity,
            'unit_cny' => '240', 'unit_vnd' => '38500'])->all();
        app(\App\Services\Orders\ConsignmentAmendment::class)->amend($order, ['idempotency_key' => (string) Str::uuid(),
            'expected_version' => 1, 'reason' => 'Khách sửa giá trị khai báo trước thanh toán.', 'accept_change' => true, 'items' => $items], $this->account->id, null);
        $new = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        $this->assertNotSame($voucher->id, $new->id);
        $this->assertSame($original, $voucher->fresh()->financial_snapshot);
        $this->assertSame(2, (int) \App\Models\OrderConsignmentDetail::where('order_id', $order->id)->value('confirmed_scope_version'));
        $this->assertSame(159250, (int) $new->total_amount);
    }

    public function test_shipping_fee_reduction_keeps_original_voucher_and_uses_exact_source_component(): void
    {
        [$order] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $voucher = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        app(\App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($voucher->id,
            ['amount' => 159250, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);
        $voucher->refresh();
        $original = $voucher->financial_snapshot;
        $key = array_key_first($original['components']);
        $policy = app(\App\Services\Finance\LogisticsAdjustmentPolicy::class)->preview($order,
            [['voucher_id' => $voucher->id, 'component_key' => $key, 'amount_vnd' => 100000]]);
        $allocations = app(\App\Services\Finance\PaymentAllocationService::class);
        $preview = $allocations->previewCredit($voucher, $policy['items']);
        $this->assertSame(14250, $preview['excess_vnd']);
        $this->assertSame(245000, $voucher->financial_snapshot['original_gross_vnd']);
        $case = \App\Models\SupportCase::create(['code' => 'KG-SUP-'.Str::random(12), 'type' => 'refund', 'category' => 'payment', 'title' => 'QA logistics reduction',
            'description' => 'QA source scoped fee reduction', 'customer_id' => $order->customer_id, 'order_id' => $order->id,
            'status' => 'verifying', 'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64)]);
        $evidence = $case->attachments()->create(['path' => 'qa/finance.pdf', 'name' => 'QA finance evidence', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $document = \App\Models\FinancialAdjustment::create(['adjustment_code' => 'KG-DC-'.Str::random(12), 'customer_id' => $order->customer_id,
            'support_case_id' => $case->id, 'original_voucher_id' => $voucher->id, 'evidence_attachment_id' => $evidence->id,
            'adjustment_type' => 'credit', 'policy_reason' => 'logistics_fee_reduction', 'total_amount_vnd' => 100000,
            'reason' => 'QA approved adjustment fixture', 'status' => 'draft', 'created_by' => $this->actor->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b', 64), 'metadata' => []]);
        foreach ($policy['items'] as $line) $document->items()->create($line + ['reason' => 'QA posted source-scoped fixture']);
        $document->update(['status' => 'posted', 'posted_by' => $this->actor->id, 'posted_at' => now()]);
        $allocations->attachAdjustments($voucher);
        $allocations->attachAdjustments($voucher);
        $this->assertSame(14250, $allocations->position($voucher)['excess_vnd']);
        $this->assertSame(1, $document->items()->first()->application()->count());
        $this->assertSame($original, $voucher->fresh()->financial_snapshot);
        $this->assertSame(159250, (int) $voucher->fresh()->total_amount);
        $this->expectException(HttpException::class);
        app(\App\Services\Finance\LogisticsAdjustmentPolicy::class)->preview($order,
            [['voucher_id' => $voucher->id, 'component_key' => $key, 'amount_vnd' => 145001]]);
    }

    public function test_purchase_deposit_api_rejects_consignment_even_if_called_directly(): void
    {
        [$order] = $this->depositReady();
        $this->expectException(HttpException::class);
        app(\App\Services\Payments\PaymentVoucherService::class)->createDepositVoucher($order->id);
    }

    public function test_paid_shipping_advance_is_replaced_only_after_approved_refund_reconciliation(): void
    {
        [$order] = $this->depositReady();
        $this->actor->role->update(['permissions' => ['all']]);
        $actor = $this->actor->fresh();
        $reviewer = $actor->replicate();
        $reviewer->email = 'qa-advance-review-'.Str::uuid().'@example.test';
        $reviewer->save();
        $this->actingAs($actor, 'api');
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $voucher = $engine->create($order->id, [
            'idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash'],
        ]);
        $payment = app(\App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($voucher->id, [
            'amount' => 159250, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $transaction = $payment->transactions()->sole();
        $original = $voucher->fresh()->financial_snapshot;
        $case = \App\Models\SupportCase::create([
            'code' => 'KG-REVISION-'.Str::random(10), 'type' => 'support', 'category' => 'order_change',
            'title' => 'QA funded pre-dispatch declaration revision', 'description' => 'QA change of declaration before transport or services.',
            'customer_id' => $order->customer_id, 'order_id' => $order->id, 'status' => 'verifying', 'assigned_to' => $actor->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
        ]);
        $evidence = $case->attachments()->create(['path' => 'qa/advance-revision.pdf', 'name' => 'QA verified source basis',
            'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $context = app(\App\Services\Support\CaseInvestigationService::class)->inspect($case, $actor);
        foreach (app(\App\Services\Support\CaseProcedureService::class)->verificationSteps($case, $context['guidance']['stage']) as $step) {
            \App\Models\CaseWorkItem::create(['support_case_id' => $case->id, 'kind' => $step['kind'], 'department' => $step['department'],
                'idempotency_key' => (string) Str::uuid(), 'created_by' => $actor->id, 'title' => 'QA verified fulfillment and costs',
                'status' => 'completed', 'result' => 'QA measured parcel stays in warehouse. No transport or services started.',
                'details' => [], 'evidence_attachment_id' => $evidence->id]);
        }
        \App\Models\CaseResolution::create(['support_case_id' => $case->id, 'plan' => 'source_update', 'root_cause' => 'customer_request',
            'responsible_party' => 'customer', 'findings' => 'QA pre-dispatch case without performed work or storage obligation.',
            'proposed_by' => $actor->id, 'approved_by' => $reviewer->id, 'approved_at' => now(), 'version' => 2,
            'evidence_attachment_id' => $evidence->id]);
        DB::table('consignment_item_declarations')->where('order_id', $order->id)->update([
            'attributes' => DB::raw("JSON_REMOVE(attributes, '$.declared_unit_vnd')"),
        ]);
        $items = $order->items()->get()->map(fn ($item) => ['id' => $item->id, 'product_name' => $item->product_name,
            'quantity' => $item->quantity, 'declared_value' => '1300', 'declared_currency' => 'CNY'])->all();
        $change = ['operation' => 'amend', 'expected_version' => 1, 'items' => $items];
        $service = app(\App\Services\Support\ConsignmentChangePlan::class);
        $assertStillLocked = function () use ($service, $case, $actor, $change, $voucher, $order) {
            try {
                $service->freeze($case, $change, $actor);
                $this->fail('Funded scope released before reconciliation.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame($voucher->id, (int) \App\Models\OrderConsignmentDetail::where('order_id', $order->id)->value('shipping_deposit_voucher_id'));
        };
        $assertStillLocked();

        $adjustments = app(\App\Services\Finance\FinancialAdjustmentService::class);
        $logistics = [];
        foreach ($original['components'] as $key => $component) {
            $logistics[] = ['voucher_id' => $voucher->id, 'component_key' => $key, 'amount_vnd' => $component['amount_vnd']];
        }
        $document = $adjustments->propose($case, ['order_id' => $order->id, 'policy_reason' => 'logistics_fee_reduction', 'goods' => [],
            'logistics' => $logistics, 'reason' => 'QA full reduction on the original unconsumed transport advance.',
            'evidence_attachment_id' => $evidence->id, 'idempotency_key' => (string) Str::uuid()], $actor);
        $act = fn ($document, string $action, $staff) => $adjustments->act($case, $document, [
            'action' => $action, 'version' => $document->version, 'note' => 'QA verified original advance has no incurred costs.',
            'idempotency_key' => (string) Str::uuid(),
        ], $staff);
        $document = $act($document, 'submit', $actor);
        $document = $act($document, 'approve', $reviewer);
        $plans = app(\App\Services\Support\SupportPublicPlan::class);
        $accept = function (string $summary, array $payload = []) use ($plans, $case, $actor) {
            $plan = $plans->publish($case->fresh(), $payload + ['version' => $case->fresh()->version,
                'summary' => $summary, 'requires_acceptance' => true, 'idempotency_key' => (string) Str::uuid()], $actor);

            return $plans->decide($case, ['plan_id' => $plan['id'], 'decision' => 'accept',
                'idempotency_key' => (string) Str::uuid()], $this->account->id);
        };
        $accept('QA khách đồng ý giảm nghĩa vụ cọc cũ và đối soát khoản hoàn.');
        $document = $act($document, 'post', $actor);
        $refunds = app(\App\Services\Support\CaseRefundService::class);
        $refund = $refunds->propose($case, ['financial_adjustment_id' => $document->id, 'amount_vnd' => 159250,
            'reason' => 'QA return of paid advance after approved reduction.', 'payment_transaction_id' => $transaction->id,
            'settlement_method' => 'wallet', 'idempotency_key' => (string) Str::uuid()], $actor);
        $step = fn (string $action, $staff, array $extra = []) => $refunds->advance($case, $refund->id, $extra + [
            'action' => $action, 'note' => 'QA original source checked with no real funds.', 'basis_attachment_id' => $evidence->id,
            'idempotency_key' => (string) Str::uuid(),
        ], $staff);
        $step('review', $actor, ['reviewed_eligible_vnd' => 159250]);
        $step('approve', $reviewer);
        $accept('QA khách đồng ý hoàn đủ cọc vào số dư theo phiếu đã duyệt.');
        $step('execute', $actor);
        $assertStillLocked();
        $step('reconcile', $reviewer);
        $finalPlan = $accept('QA sửa khai báo sau khi hoàn và đối soát phiếu cọc cũ.', ['consignment_change' => $change]);
        $result = $service->execute($case, $actor, $finalPlan['id']);
        $this->assertSame($voucher->id, $result['previous_paid_advance']['voucher_id']);
        $again = $service->execute($case, $actor, $finalPlan['id']);
        $this->assertSame(\App\Services\Finance\FinancialCommandService::hash($result), \App\Services\Finance\FinancialCommandService::hash($again));
        $this->assertSame(1, $case->actions()->where('action', 'consignment_scope_change_executed')->count());
        $newQuote = $engine->quote($order);
        $newVoucher = $engine->create($order->id, [
            'idempotency_key' => (string) Str::uuid(), 'scope_hash' => $newQuote['scope_hash'], 'quote_hash' => $newQuote['quote_hash'],
        ]);
        $this->assertNotSame($voucher->id, $newVoucher->id);
        $this->assertSame($original, $voucher->fresh()->financial_snapshot);
        $this->assertSame(0, (int) $newVoucher->paid_amount);
        $this->assertSame(159250, app(\App\Services\Payments\CustomerLedgerService::class)->balance($order->customer_id, true));
        $beforeReversal = [
            'ledger' => \App\Models\CustomerBalanceLedger::where('customer_id', $order->customer_id)->count(),
            'old_voucher' => $voucher->fresh()->getAttributes(),
            'new_voucher' => $newVoucher->fresh()->getAttributes(),
            'audit' => $case->actions()->count(),
        ];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $step('request_reversal', $actor);
                $this->fail('Refund reversal would reopen the superseded advance.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame($beforeReversal['ledger'], \App\Models\CustomerBalanceLedger::where('customer_id', $order->customer_id)->count());
        $this->assertSame($beforeReversal['old_voucher'], $voucher->fresh()->getAttributes());
        $this->assertSame($beforeReversal['new_voucher'], $newVoucher->fresh()->getAttributes());
        $this->assertSame($beforeReversal['audit'], $case->actions()->count());
        $this->assertSame(159250, app(\App\Services\Payments\CustomerLedgerService::class)->balance($order->customer_id, true));

        app(\App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($newVoucher->id, [
            'amount' => $newQuote['deposit_amount_vnd'], 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $lockedVoucher = $newVoucher->fresh()->getAttributes();
        $preserve = ['operation' => 'amend', 'expected_version' => 2, 'preserve_advance' => true,
            'items' => array_map(fn ($item) => array_replace($item, ['declared_value' => '1400']), $items)];
        $unsafe = $preserve;
        $unsafe['items'][0]['product_name'] = 'QA sản phẩm ngoài phạm vi';
        try {
            $service->freeze($case, $unsafe, $actor);
            $this->fail('A paid advance was retained for different merchandise.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $preservePlan = $accept('QA cập nhật giá trị khai báo, bảo lưu phiếu cọc đã đối soát.', ['consignment_change' => $preserve]);
        $retained = $service->execute($case, $actor, $preservePlan['id']);
        $this->assertSame($newVoucher->id, $retained['preserved_advance']['voucher_id']);
        $this->assertEquals($lockedVoucher, $newVoucher->fresh()->getAttributes());
        $this->assertSame($newQuote['quote_hash'], $engine->quote($order)['quote_hash']);
        $this->assertSame([$newVoucher->id], app(\App\Services\Orders\ConsignmentSettlement::class)->sourceVouchers([$order->id])->modelKeys());
        $this->assertSame(1, DB::table('audit_logs')->where('entity_id', $order->id)->where('action', 'consignment_deposit_scope_preserved')->count());
        $approval = \App\Services\Finance\FinancialCommandService::hash($retained);
        $this->assertSame($approval, \App\Services\Finance\FinancialCommandService::hash($service->execute($case, $actor, $preservePlan['id'])));
        $service->assertApplied($case);
    }

    public function test_estimate_uses_official_retail_and_wood_pricing_without_creating_obligations(): void
    {
        [$order] = $this->depositReady();
        $wood = $this->publishCard('WOOD_PACKING');
        $inspection = $this->publishCard('INSPECTION');
        $counts = [Order::count(), \App\Models\PaymentVoucher::count(), OrderServiceRequest::count()];
        $input = ['cn_warehouse_id' => $this->cn, 'route_id' => $this->route, 'transport_service_id' => $this->service,
                'service_ids' => [$wood->service_id], 'packages' => [
                    ['weight_kg' => '5', 'length_cm' => '10', 'width_cm' => '20', 'height_cm' => '30', 'item_quantity' => 8],
                    ['weight_kg' => '5', 'length_cm' => '10', 'width_cm' => '20', 'height_cm' => '30', 'item_quantity' => 7],
                ]];
        $service = app(\App\Services\Orders\ConsignmentEstimate::class);
        $estimate = $service->calculate($this->customer->fresh(), $input);
        $this->assertTrue($estimate['is_estimate']);
        $this->assertSame(490000, $estimate['shipping_total_vnd']);
        $expected = 100000;
        $this->assertSame($expected, $estimate['services_total_vnd']);
        $this->assertSame(490000 + $expected, $estimate['estimated_total_vnd']);
        $this->assertSame($counts, [Order::count(), \App\Models\PaymentVoucher::count(), OrderServiceRequest::count()]);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Dịch vụ/bảng giá không còn khả dụng.');
        $service->calculate($this->customer->fresh(), array_replace($input, ['service_ids' => [$inspection->service_id]]));
    }

    public function test_storage_is_per_package_snapshotted_and_reminders_do_not_charge_or_dispose(): void
    {
        config(['consignment.storage.cn' => ['version' => 'qa-storage-v1', 'free_days' => 15, 'warning_days' => 2]]);
        $order = $this->order();
        $package = $this->package($order, [$order->items()->first()->id => 1]);
        $package->update(['received_at' => now()->subDays(16)]);
        config(['consignment.storage.cn.free_days' => 999]);
        $storage = app(\App\Services\Orders\ConsignmentStorage::class);
        $row = $storage->inspect($order)[0];
        $this->assertSame(16, $row['storage_days']);
        $this->assertSame('overdue', $row['state']);
        $this->assertSame(15, $row['policy']['free_days']);
        $this->assertNull($row['fee_vnd']);
        $this->actor->role->update(['permissions' => ['orders.read', 'support_cases.create']]);
        $actor = $this->actor->fresh();
        $storage->remind($order, $actor);
        $storage->remind($order, $actor);
        $this->assertSame(1, \App\Models\SupportCase::where('order_id', $order->id)->where('source_key', 'like', 'consignment:%')->count());
        $this->assertSame(1, \App\Models\CustomerNotification::where('order_id', $order->id)->where('idempotency_key', 'like', '%:storage:%')->count());
        $this->assertSame('matched', $package->fresh()->status);
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
    }

    public function test_accepted_storage_fee_is_capped_scoped_and_issued_once_on_settlement(): void
    {
        config(['cross_border.customer_billing_enabled' => true,
            'consignment.storage.cn' => ['version' => 'free-qa', 'free_days' => 2, 'warning_days' => 1],
            'consignment.storage.vn' => ['version' => 'free-qa', 'free_days' => 1, 'warning_days' => 1],
            'consignment.storage_fee.cn' => ['version' => 'fee-qa-cn', 'published' => true, 'daily_vnd' => 1000, 'max_billable_days' => 2],
            'consignment.storage_fee.vn' => ['version' => 'fee-qa-vn', 'published' => true, 'daily_vnd' => 500, 'max_billable_days' => 10],
        ]);
        $storage = app(\App\Services\Orders\ConsignmentStorage::class);
        $consent = $storage->consentHash($storage->policySnapshot());
        $this->assertNotNull($consent);
        $legacy = $this->order();
        $legacyPack = $this->package($legacy, []);
        $legacyPack->update(['received_at' => now()->subDays(10)]);
        $this->assertNull($storage->inspect($legacy)[0]['fee_vnd']);
        try {
            app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $this->input() + ['storage_fee_consent_hash' => str_repeat('f', 64)]);
            $this->fail('A stale storage consent was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        [$order, $cn] = $this->depositReady($consent, now()->subDays(10));
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $deposit = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        $payments = app(\App\Services\Payments\PaymentVoucherService::class);
        $payments->confirmTransaction($deposit->id, ['amount' => 159250, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);

        $destination = DB::table('cross_border_routes')->where('id', $this->route)->value('vn_warehouse_id');
        $partner = DB::table('partner_service_offerings')->where('route_id', $this->route)->where('service_id', $this->service)->value('partner_id');
        $batch = new \App\Models\CnBatch;
        $batch->forceFill(['tax_confirmation_required' => false, 'batch_code' => 'STORAGE-QA-'.Str::random(10), 'warehouse_id' => $this->cn, 'destination_warehouse_id' => $destination,
            'shipping_type' => 'normal', 'status' => 'arrived_vn', 'cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route,
            'logistics_partner_id' => $partner, 'total_packages' => 1, 'handed_over_at' => now()->subDays(4)])->save();
        $batch->packages()->attach($cn->id);
        $cn->forceFill(['service_locked_at' => now()])->save();
        $receipt = \App\Models\VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $destination,
            'batch_code' => $batch->batch_code, 'status' => 'confirmed', 'received_at' => now()->subDays(3),
            'confirmed_at' => now()->subDays(3), 'total_expected_packages' => 1]);
        $vn = \App\Models\VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $cn->id,
            'tracking_number_snapshot' => $cn->tracking_number, 'actual_weight' => 5, 'actual_length' => 10, 'actual_width' => 20, 'actual_height' => 30,
            'inspection_status' => 'inspected', 'payment_status' => 'unpaid', 'delivery_status' => 'inspected', 'received_at' => now()->subDays(3)]);
        config(['consignment.storage_fee.cn.daily_vnd' => 90000]);

        $input = ['package_ids' => [$vn->id], 'request_uuid' => (string) Str::uuid(), 'delivery_method' => 'pickup_at_warehouse',
            'vn_warehouse_id' => $destination, 'payment_method_expected' => 'cash'];
        $preview = $payments->preview($input);
        $this->assertSame(3000, $preview['storage_total']);
        $this->assertSame([2000, 1000], array_column($preview['storage_items'], 'amount_vnd'));
        $this->assertSame(0, $deposit->items()->where('item_type', 'storage_fee')->count());
        try {
            $payments->create($input + ['storage_quote_hash' => str_repeat('f', 64)]);
            $this->fail('The storage fee was issued with a stale checkout.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $input['storage_quote_hash'] = $preview['storage_quote_hash'];
        $settlement = $payments->create($input);
        $this->assertSame($settlement->id, $payments->create($input)->id);
        $this->assertSame(2, $settlement->items()->where('item_type', 'storage_fee')->count());
        $this->assertSame(88750, (int) $settlement->total_amount);
        $this->assertSame(3000, (int) $settlement->financial_position['component_obligation_vnd']['storage_fee']);
        $this->travel(3)->days();
        $this->assertSame(1000, $storage->inspect($order)[1]['fee_vnd']);
    }

    public function test_overdue_parcel_contact_is_scoped_and_replayed_without_financial_or_physical_changes(): void
    {
        config(['consignment.storage.cn' => ['version' => 'qa-storage-v1', 'free_days' => 15, 'warning_days' => 2]]);
        $order = $this->order();
        $package = $this->package($order, []);
        $package->update(['received_at' => now()->subDays(16)]);
        $this->actor->role->update(['permissions' => ['orders.read', 'support_cases.create', 'cn_packages.read']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $url = '/api/consignment-operations/orders/'.$order->id.'/storage-unclaimed';
        $input = ['site' => 'cn', 'cn_package_id' => $package->id, 'contacted_at' => now()->subHour()->toISOString(),
            'channel' => 'phone', 'outcome' => 'no_response', 'note' => 'QA liên hệ tổng hợp, khách chưa phản hồi.',
            'idempotency_key' => (string) Str::uuid()];
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn + 1000000]]]);
        $this->postJson($url, $input)->assertForbidden();
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->cn]]]);
        $id = $this->postJson($url, $input)->assertOk()->json('id');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($url, array_replace($input, ['outcome' => 'declined']))->assertConflict();
        $this->postJson($url, array_replace($input, ['idempotency_key' => (string) Str::uuid(), 'outcome' => 'needs_follow_up']))
            ->assertOk()->assertJsonPath('id', $id);
        $case = \App\Models\SupportCase::findOrFail($id);
        $this->assertSame(2, $case->actions()->where('action', 'storage_contact_logged')->where('internal', true)->count());
        $this->assertSame('matched', $package->fresh()->status);
        $this->assertSame(0, \App\Models\PaymentVoucher::where('order_id', $order->id)->count());
    }

    public function test_storage_closes_only_on_confirmed_warehouse_handover(): void
    {
        config(['consignment.storage.cn' => ['version' => 'qa-storage-v1', 'free_days' => 15, 'warning_days' => 2]]);
        $order = $this->order();
        $package = $this->package($order, [$order->items()->first()->id => 1]);
        $package->update(['received_at' => now()->subDays(20)]);
        $batch = \App\Models\CnBatch::create(['batch_code' => 'QA-STORAGE-'.Str::random(12), 'warehouse_id' => $this->cn,
            'status' => 'pending', 'departed_at' => now()->subDays(4)]);
        $batch->packages()->attach($package->id);
        $storage = app(\App\Services\Orders\ConsignmentStorage::class);
        $this->assertSame('overdue', $storage->inspect($order)[0]['state']);
        $this->assertSame(20, $storage->inspect($order)[0]['storage_days']);
        $batch->update(['status' => 'exporting', 'handed_over_at' => now()->subDay()]);
        $row = $storage->inspect($order)[0];
        $this->assertSame('departed', $row['state']);
        $this->assertSame(19, $row['storage_days']);
    }

    public function test_customer_accepted_support_plan_splits_only_unreceived_items_and_replays_once(): void
    {
        $this->actor->role->update(['permissions' => ['all']]);
        $actor = $this->actor->fresh();
        $this->actingAs($actor, 'api');
        $input = $this->input();
        $input['items'][] = ['product_name' => 'QA SKU không được shop giao', 'quantity' => 5, 'unit_cny' => '28', 'unit_vnd' => '38500',
            'trackings' => [['code' => 'QA-TRACK-'.Str::uuid(), 'quantity' => 5]]];
        $order = app(ConsignmentIntake::class)->create($this->customer->id, $this->account->id, $input);
        $ids = $order->items()->orderBy('id')->pluck('id')->all();
        // This case exercises the supported historical state before an SKU has any tracking allocation.
        DB::table('order_tracking_items')->whereIn('order_item_id', [$ids[2], $ids[3]])->delete();
        $order->orderTrackings()->whereDoesntHave('trackingItems')->update(['status' => 'cancelled']);
        $card = $this->publishCard('WOOD_PACKING');
        $unshippedService = app(ValueAddedService::class)->request($order->id, ['service_id' => $card->service_id, 'rate_card_id' => $card->id,
            'scope' => 'items', 'item_ids' => [$ids[3]], 'consent_evidence' => 'QA khách chọn đóng gỗ cho SKU chưa được shop gửi.'], $this->account->id, null);
        $package = $this->package($order, [$ids[0] => 5, $ids[1] => 5]);
        $tracking = $order->orderTrackings()->where('status', '!=', 'cancelled')->sole();
        $package->update(['order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number]);
        $this->verify($package);
        $case = \App\Models\SupportCase::create(['code' => 'KG-SC-'.Str::random(10), 'type' => 'support', 'category' => 'order_change',
            'title' => 'QA split of unreceived declaration', 'description' => 'QA TEST customer requests split after one shop has not shipped',
            'customer_id' => $order->customer_id, 'order_id' => $order->id, 'status' => 'verifying', 'assigned_to' => $actor->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64)]);
        $evidence = $case->attachments()->create(['path' => 'qa/split.pdf', 'name' => 'QA verified split basis', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $context = app(\App\Services\Support\CaseInvestigationService::class)->inspect($case, $actor);
        foreach (app(\App\Services\Support\CaseProcedureService::class)->verificationSteps($case, $context['guidance']['stage']) as $step) {
            \App\Models\CaseWorkItem::create(['support_case_id' => $case->id, 'kind' => $step['kind'], 'department' => $step['department'],
                'idempotency_key' => (string) Str::uuid(), 'created_by' => $actor->id,
                'title' => 'QA verified source basis', 'status' => 'completed', 'result' => 'QA TEST source verified before split', 'details' => [], 'evidence_attachment_id' => $evidence->id]);
        }
        \App\Models\CaseResolution::create(['support_case_id' => $case->id, 'plan' => 'source_update', 'root_cause' => 'customer_request', 'responsible_party' => 'customer',
            'findings' => 'QA verified unreceived items and customer split request', 'proposed_by' => $actor->id, 'approved_by' => $actor->id,
            'approved_at' => now(), 'version' => 2, 'evidence_attachment_id' => $evidence->id]);
        $plans = app(\App\Services\Support\SupportPublicPlan::class);
        $changes = app(\App\Services\Support\ConsignmentChangePlan::class);
        $exclude = ['operation' => 'exclude', 'expected_version' => 1, 'exclude_item_ids' => [$ids[3]], 'shop_confirmed_non_delivery' => true];
        try {
            $changes->freeze($case, array_replace($exclude, ['exclude_item_ids' => [$ids[0]]]), $actor);
            $this->fail('A physically received product was excluded.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $exclusionPlan = $plans->publish($case->fresh(), ['version' => $case->fresh()->version, 'idempotency_key' => (string) Str::uuid(),
            'summary' => 'Shop xác nhận không giao SKU đã chọn, đề nghị loại khỏi phạm vi nhận hàng.', 'requires_acceptance' => true,
            'consignment_change' => $exclude], $actor);
        try {
            $changes->execute($case, $actor, $exclusionPlan['id']);
            $this->fail('An exclusion was executed without customer consent.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $plans->decide($case, ['plan_id' => $exclusionPlan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()], $this->account->id);
        $exclusion = $changes->execute($case, $actor, $exclusionPlan['id']);
        $this->assertNull($exclusion['child_order_id']);
        $this->assertSame(0, $order->items()->findOrFail($ids[3])->quantity);
        $this->assertDatabaseHas('consignment_item_declarations', ['order_id' => $order->id, 'order_item_id' => $ids[3], 'declared_value' => '140']);
        $this->assertSame('cancelled', $unshippedService->fresh()->status);
        $this->assertNotContains($ids[3], array_column(app(ConsignmentReadiness::class)->inspect($order)['items'], 'id'));
        $this->assertSame($exclusion['result_item_hash'], $changes->execute($case, $actor, $exclusionPlan['id'])['result_item_hash']);
        $changes->assertApplied($case);
        try {
            $package->packageItems()->create(['order_item_id' => $ids[3], 'quantity' => 1]);
            $this->fail('An excluded SKU was silently assigned to a parcel.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $plan = $plans->publish($case->fresh(), ['version' => $case->fresh()->version, 'idempotency_key' => (string) Str::uuid(),
            'summary' => 'Khách đồng ý chuyển sản phẩm C chưa gửi sang đơn ký gửi riêng.', 'requires_acceptance' => true,
            'consignment_change' => ['operation' => 'split', 'expected_version' => 2, 'split_item_ids' => [$ids[2]], 'transfer_services' => false]], $actor);
        $this->assertSame('waiting', $plan['state']);
        try { $changes->execute($case, $actor, $plan['id']); $this->fail('Customer consent is mandatory'); }
        catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
        $plans->decide($case, ['plan_id' => $plan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()], $this->account->id);
        $result = $changes->execute($case, $actor, $plan['id']);
        $again = $changes->execute($case, $actor, $plan['id']);
        $this->assertSame($result['child_order_id'], $again['child_order_id']);
        $this->assertSame(2, $order->items()->where('quantity', '>', 0)->count());
        $child = Order::findOrFail($result['child_order_id']);
        $this->assertSame([$ids[2]], $child->items()->pluck('id')->all());
        $this->assertSame(1, $order->cnPackages()->count());
        $this->assertSame(0, $child->cnPackages()->count());
        $this->assertSame('consignment', $child->service_order_kind);
        $this->assertSame(0, (int) $child->product_total_vnd);
        $readiness = app(ConsignmentReadiness::class)->inspect($order);
        $this->assertTrue($readiness['received_all'], implode(' ', $readiness['reasons']));
        $this->assertFalse(app(ConsignmentReadiness::class)->inspect($child)['received_all']);
        $changes->assertApplied($case);
        $this->assertSame(2, $case->actions()->where('action', 'consignment_scope_change_executed')->count());

        $service = $this->historicalInspection($order);
        $task = $service->tasks()->where('cn_package_id', $package->id)->sole();
        app(ValueAddedService::class)->complete($task->id, $actor->id, [
            'quantity' => 10, 'evidence' => ['qa-count-proof'], 'note' => 'QA đã ghi nhận kiểm đếm đủ.',
        ]);
        $lockedWork = $task->fresh()->getAttributes();
        DB::table('consignment_item_declarations')->where('order_id', $order->id)->update([
            'attributes' => DB::raw("JSON_REMOVE(attributes, '$.declared_unit_vnd')"),
        ]);
        $amendment = ['operation' => 'amend', 'expected_version' => 3, 'items' => $order->items()->where('quantity', '>', 0)->orderBy('id')->get()
            ->map(fn ($item) => $item->only(['id', 'product_name', 'quantity']) + ['declared_value' => '200.50', 'declared_currency' => 'USD'])->all()];
        $unsafe = $amendment;
        $unsafe['items'][0]['quantity']++;
        try {
            $changes->freeze($case, $unsafe, $actor);
            $this->fail('A declaration amendment changed a SKU quantity after recorded work.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $plan = $plans->publish($case->fresh(), ['version' => $case->fresh()->version, 'idempotency_key' => (string) Str::uuid(),
            'summary' => 'Sửa giá trị khai báo của hai sản phẩm đã nhận đủ, giữ nguyên kiểm đếm.',
            'requires_acceptance' => true, 'consignment_change' => $amendment], $actor);
        $this->assertTrue($plan['consignment_change']['values_only']);
        $this->assertSame('200.50', $plan['consignment_change']['items'][0]['declared_value']);
        $plans->decide($case, ['plan_id' => $plan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()], $this->account->id);
        $changes->execute($case, $actor, $plan['id']);
        $changes->assertApplied($case);
        $this->assertEquals($lockedWork, $task->fresh()->getAttributes());
        $this->assertSame(1, DB::table('order_service_charge_lines')->where('service_task_id', $task->id)->count());
        $this->assertDatabaseHas('consignment_item_declarations', ['order_id' => $order->id, 'order_item_id' => $ids[0],
            'declared_value' => '200.50', 'declared_currency' => 'USD']);
        $this->assertDatabaseHas('order_consignment_details', ['order_id' => $order->id, 'declaration_version' => 4]);
    }

    public function test_flat_tier_and_minimum_inspection_are_allocated_once_across_packages(): void
    {
        $pricing = app(\App\Services\Fees\InspectionPricing::class);
        $rules = ['combination' => 'sum', 'rounding_method' => 'HALF_UP', 'rounding_step' => '1', 'measurement_basis' => 'initial',
            'volumetric_divisor' => '6000', 'minimum_fee_vnd' => '1000', 'fixed_fee_vnd' => '100',
            'components' => [['basis_unit' => 'item', 'method' => 'flat_tier', 'bands' => [['from' => '0', 'to' => null, 'unit_price_vnd' => '200']]]]];
        $first = $pricing->calculate($rules, ['item' => '1'], 0, 3);
        $second = $pricing->calculate($rules, ['item' => '2'], 1, 3);
        $this->assertSame(333, $first['amount_vnd']);
        $this->assertSame(667, $second['amount_vnd']);
        $this->assertSame(1000, $first['amount_vnd'] + $second['amount_vnd']);
        $this->assertSame('cumulative_proportion_half_up', $second['scope_allocation']['method']);
    }

    public function test_vas_report_distinguishes_confirmed_zero_cost_from_missing_cost_and_keeps_adjustment_service_source(): void
    {
        $order = $this->order();
        $package = $this->package($order, array_fill_keys($order->items()->pluck('id')->all(), 5));
        $request = $this->historicalInspection($order);
        app(ValueAddedService::class)->mapPackage($package);
        $task = $request->tasks()->firstOrFail();
        app(ValueAddedService::class)->complete($task->id, $this->actor->id, ['quantity' => 15, 'evidence' => ['QA verified inspection report'],
            'note' => 'QA report fixture with explicitly confirmed zero cost.', 'confirmed_cost_vnd' => 0]);
        $billing = app(\App\Services\Fees\ServiceChargeBilling::class);
        $charges = $billing->forPackages([$package->id]);
        $fee = $charges['vas_total'];
        $voucher = \App\Models\PaymentVoucher::create(['voucher_code' => 'QA-VAS-RPT-'.Str::random(10), 'order_id' => $order->id, 'customer_id' => $order->customer_id,
            'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'subtotal' => $fee, 'total_amount' => $fee, 'paid_amount' => 0]);
        $billing->bill($voucher, $charges['vas_lines']);
        $allocations = app(\App\Services\Finance\PaymentAllocationService::class);
        $allocations->initialize($voucher);
        $dates = ['dateFrom' => now('Asia/Bangkok')->toDateString(), 'dateTo' => now('Asia/Bangkok')->toDateString(), 'customerId' => $order->customer_id, 'includeDemo' => true];
        $scope = new \App\Services\Reports\FinancialReportScope($dates);
        $report = app(\App\Services\Reports\ValueAddedReporting::class);
        $known = $report->totals($scope);
        $this->assertSame($fee, $known['vasRevenue']);
        $this->assertSame(0, $known['vasConfirmedCost']);
        $this->assertSame($fee, $known['vasContribution']);
        $this->assertSame(100.0, $known['vasCostCoverage']);
        $componentKey = array_key_first($voucher->fresh()->financial_snapshot['components']);
        $policy = app(\App\Services\Finance\LogisticsAdjustmentPolicy::class)->preview($order, [['voucher_id' => $voucher->id, 'component_key' => $componentKey, 'amount_vnd' => 1000]]);
        $case = \App\Models\SupportCase::create(['code' => 'QA-RPT-'.Str::random(10), 'type' => 'refund', 'category' => 'payment', 'title' => 'QA report adjustment',
            'description' => 'QA TEST source linked service credit', 'customer_id' => $order->customer_id, 'order_id' => $order->id, 'status' => 'verifying',
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64)]);
        $proof = $case->attachments()->create(['path' => 'qa/report.pdf', 'name' => 'QA report basis', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $document = \App\Models\FinancialAdjustment::create(['adjustment_code' => 'QA-RPT-'.Str::random(10), 'customer_id' => $order->customer_id,
            'support_case_id' => $case->id, 'original_voucher_id' => $voucher->id, 'evidence_attachment_id' => $proof->id, 'adjustment_type' => 'credit',
            'policy_reason' => 'logistics_fee_reduction', 'total_amount_vnd' => 1000, 'reason' => 'QA TEST posted report fixture', 'status' => 'draft',
            'created_by' => $this->actor->id, 'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b', 64), 'metadata' => []]);
        foreach ($policy['items'] as $line) $document->items()->create($line + ['reason' => 'QA TEST source linked reporting fixture']);
        $document->update(['status' => 'posted', 'posted_by' => $this->actor->id, 'posted_at' => now()]);
        $allocations->attachAdjustments($voucher);
        $allocations->refresh($voucher);
        $groups = $report->groups($scope);
        $this->assertSame('INSPECTION', $groups[0]['label']);
        $this->assertSame($fee - 1000, $groups[0]['amount']);
        $unknown = \App\Models\PaymentVoucher::create(['voucher_code' => 'QA-VAS-OLD-'.Str::random(10), 'customer_id' => $order->customer_id,
            'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'subtotal' => 100, 'total_amount' => 100, 'paid_amount' => 0]);
        $unknown->items()->create(['item_type' => 'vas_fee', 'description' => 'QA historical fee with missing cost source', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100]);
        $incomplete = $report->totals($scope);
        $this->assertSame($fee - 900, $incomplete['vasRevenue']);
        $this->assertNull($incomplete['vasConfirmedCost']);
        $this->assertNull($incomplete['vasContribution']);
        $this->assertSame(50.0, $incomplete['vasCostCoverage']);
        $filtered = $report->totals(new \App\Services\Reports\FinancialReportScope($dates + ['vasServiceCode' => 'INSPECTION', 'orderKind' => 'consignment']));
        $this->assertSame($fee - 1000, $filtered['vasRevenue']);
        $this->assertSame(0, $filtered['vasConfirmedCost']);
    }

    public function test_settlement_uses_only_bound_shipping_advance_and_rejects_scope_or_metadata_drift(): void
    {
        [$order, $package] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $deposit = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        app(\App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($deposit->id,
            ['amount' => 159250, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);
        $settlement = app(\App\Services\Orders\ConsignmentSettlement::class);
        $vn = new \App\Models\VnPackage(['cn_package_id' => $package->id]);
        $vn->setRelation('cnPackage', $package);
        $settlement->assertPackages(collect([$vn]));
        $this->assertSame(159250, $settlement->availableDeposits([$order->id]));
        // An unbound old/stray voucher must never become a funding source for this consignment.
        $stray = $deposit->fresh()->replicate();
        $stray->voucher_code = 'QA-STRAY-'.Str::random(12);
        $stray->request_uuid = (string) Str::uuid();
        $stray->save();
        $this->assertSame([$deposit->id], $settlement->sourceVouchers([$order->id])->modelKeys());
        $detail = \App\Models\OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
        $original = $detail->getAttributes();
        foreach ([['shipping_deposit_voucher_id' => $stray->id], ['shipping_deposit_voucher_id' => null], ['confirmed_scope_hash' => str_repeat('0', 64)]] as $corruption) {
            DB::table('order_consignment_details')->where('id', $detail->id)->update($corruption);
            try { $settlement->assertPackages(collect([$vn])); $this->fail('Invalid bound advance accepted.'); }
            catch (\App\Exceptions\ConsignmentSettlementException $error) {
                $this->assertSame(409, $error->getStatusCode());
                $this->assertTrue($error->isClientSafe());
                $this->assertSame('CONSIGNMENT_SETTLEMENT_BLOCKED', $error->getExtensions()['code']);
            }
            DB::table('order_consignment_details')->where('id', $detail->id)->update($original);
        }
        $item = $deposit->items()->firstOrFail();
        $metadata = $item->metadata;
        DB::table('payment_voucher_items')->where('id', $item->id)->update(['metadata' => json_encode([...$metadata, 'scope_hash' => str_repeat('0', 64)])]);
        try { $settlement->availableDeposits([$order->id]); $this->fail('Mismatched advance metadata accepted.'); }
        catch (\App\Exceptions\ConsignmentSettlementException $error) { $this->assertSame(409, $error->getStatusCode()); }
        DB::table('payment_voucher_items')->where('id', $item->id)->update(['metadata' => json_encode($metadata)]);
        try { $settlement->assertPackages(collect([$vn, $vn])); $this->fail('Duplicate/partial package scope accepted.'); }
        catch (\App\Exceptions\ConsignmentSettlementException $error) {
            $this->assertSame(422, $error->getStatusCode());
            $this->assertStringContainsString('toàn bộ kiện', $error->getMessage());
        }
        $settlement->assertPackages(collect([$vn]));
    }

    private function receiveAtVietnam(CnPackage $package, int $weight, ?callable $beforeReceipt = null): \App\Models\VnPackage
    {
        $destination = DB::table('cross_border_routes')->where('id', $this->route)->value('vn_warehouse_id');
        $partner = DB::table('partner_service_offerings')->where('route_id', $this->route)->where('service_id', $this->service)->value('partner_id');
        $batch = new \App\Models\CnBatch;
        $batch->forceFill(['tax_confirmation_required' => false, 'batch_code' => 'KG-VN-'.Str::random(10), 'warehouse_id' => $this->cn, 'destination_warehouse_id' => $destination,
            'shipping_type' => 'normal', 'status' => 'arrived_vn', 'cross_border_service_id' => $this->service, 'cross_border_route_id' => $this->route,
            'logistics_partner_id' => $partner, 'total_packages' => 1])->save();
        $batch->packages()->attach($package->id);
        $package->forceFill(['service_locked_at' => now()])->save();
        if ($beforeReceipt) $beforeReceipt($batch);
        $receipt = \App\Models\VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $destination, 'batch_code' => $batch->batch_code,
            'status' => 'confirmed', 'received_at' => now(), 'confirmed_at' => now(), 'total_expected_packages' => 1]);
        return \App\Models\VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $package->id,
            'tracking_number_snapshot' => $package->tracking_number, 'actual_weight' => $weight, 'actual_length' => 10, 'actual_width' => 20, 'actual_height' => 30,
            'inspection_status' => 'inspected', 'payment_status' => 'unpaid', 'delivery_status' => 'inspected', 'received_at' => now()]);
    }

    public function test_shipping_advance_above_final_freight_credits_only_the_unused_source_once(): void
    {
        config(['cross_border.customer_billing_enabled' => true]);
        [$order, $package] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $quote = $engine->quote($order);
        $deposit = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
        $payments = app(\App\Services\Payments\PaymentVoucherService::class);
        $payment = $payments->confirmTransaction($deposit->id, ['amount' => 159250, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);
        $transaction = $payment->transactions()->sole();
        $receipt = $this->receiveAtVietnam($package, 2);
        $request = ['package_ids' => [$receipt->id], 'request_uuid' => (string) Str::uuid(), 'delivery_method' => 'pickup_at_warehouse',
            'vn_warehouse_id' => $receipt->receipt->vn_warehouse_id, 'payment_method_expected' => 'cash'];
        $previewRequest = [
            'query' => 'query($input:PreviewPaymentVoucherInput!){previewPaymentVoucher(input:$input){deposit_applied shipping_deposit_credit total_amount}}',
            'variables' => ['input' => ['package_ids' => [(string) $receipt->id]]],
        ];
        $this->assertNotNull($this->postJson('/graphql', $previewRequest)->assertOk()->json('errors.0.message'));
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions, 'payment_vouchers.read']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $previewResponse = $this->postJson('/graphql', $previewRequest)->assertOk();
        $this->assertNull($previewResponse->json('errors.0.message'), $previewResponse->json('errors.0.message') ?? '');
        $preview = $previewResponse->json('data.previewPaymentVoucher');
        $this->assertEquals(['deposit_applied' => 98000, 'shipping_deposit_credit' => 61250, 'total_amount' => 0], $preview);
        $settlement = $payments->create($request);
        $this->assertSame(98000, (int) $settlement->subtotal);
        $this->assertSame(98000, (int) $settlement->deposit_applied);
        $this->assertSame(0, (int) $settlement->total_amount);
        $this->assertSame(61250, $settlement->financial_snapshot['shipping_deposit_credit_vnd']);
        $this->assertSame(98000, $settlement->financial_position['prepaid_vnd']);
        $this->assertSame([], app(\App\Services\Finance\PaymentAllocationService::class)->availableRows($deposit->fresh()));
        $this->assertSame($settlement->id, $payments->create($request)->id);
        $ledger = \App\Models\CustomerBalanceLedger::where('payment_voucher_id', $settlement->id)->where('type', 'credit')->sole();
        $this->assertSame($transaction->id, $ledger->transaction_id);
        $this->assertSame(61250, (int) $ledger->amount);
        $this->assertSame(61250, app(\App\Services\Payments\CustomerLedgerService::class)->balance($order->customer_id));
        $source = \App\Models\PaymentAllocation::where('payment_voucher_id', $deposit->id)
            ->where('allocation_snapshot->settlement_ledger_id', $ledger->id)->sole();
        $this->assertSame(-61250, $source->amount_vnd);
        $this->assertSame($transaction->id, $source->payment_transaction_id);
        $this->assertSame(159250, $deposit->fresh()->financial_position['transferred_vnd']);
        $this->assertSame(0, $settlement->financial_position['remaining_vnd']);
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $this->getJson('/customer-portal/finance/ledger')->assertOk()->assertJsonPath('data.0.id', $ledger->id)
            ->assertJsonPath('data.0.amount_vnd', 61250)->assertJsonPath('data.0.payment_voucher_id', $settlement->id);
    }

    public function test_vietnam_settlement_applies_shipping_deposit_once_without_goods_or_purchase_fee(): void
    {
        config(['cross_border.customer_billing_enabled' => true]);
        [$order, $package] = $this->depositReady();
        $engine = app(\App\Services\Payments\ConsignmentShippingDeposit::class);
        $deposit = $engine->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $engine->quote($order)['scope_hash'], 'quote_hash' => $engine->quote($order)['quote_hash']]);
        $payments = app(\App\Services\Payments\PaymentVoucherService::class);
        $payments->confirmTransaction($deposit->id, ['amount' => 159250, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);
        $vn = $this->receiveAtVietnam($package, 5);
        $destination = $vn->receipt->vn_warehouse_id;
        $settlement = $payments->create(['package_ids' => [$vn->id], 'request_uuid' => (string) Str::uuid(), 'delivery_method' => 'pickup_at_warehouse', 'vn_warehouse_id' => $destination, 'payment_method_expected' => 'cash']);
        $this->assertSame(85750, (int) $settlement->total_amount);
        $this->assertSame(159250, (int) $settlement->deposit_applied);
        $this->assertSame(0, $settlement->items()->whereIn('item_type', ['order_amount', 'purchase_fee'])->count());
        $this->assertSame(159250, (int) $settlement->financial_position['prepaid_vnd']);
        $delivery = app(\App\Services\Orders\ConsignmentDelivery::class);
        $this->assertSame([], $delivery->synchronize([$vn->id]));
        DB::table('vn_packages')->where('id', $vn->id)->update(['delivery_status' => 'delivered', 'payment_status' => 'paid']);
        $this->assertSame([], $delivery->synchronize([$vn->id]), 'A paid parcel flag cannot replace settled financial allocations.');
        DB::table('vn_packages')->where('id', $vn->id)->update(['delivery_status' => 'waiting_payment', 'payment_status' => 'unpaid']);
        $paid = $payments->confirmTransaction($settlement->id, ['amount' => 85750, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid()]);
        $this->assertSame(0, (int) $paid->remaining_amount);
        $this->assertSame(0, (int) array_sum(array_column(app(\App\Services\Finance\PaymentAllocationService::class)->availableRows($deposit->fresh()), 'available_vnd')));
        $this->assertSame('ready_for_delivery', $vn->fresh()->delivery_status);
        $this->assertSame([], $delivery->synchronize([$vn->id]), 'Payment alone is not delivery.');
        config(['payment_collection.pickup' => true]);
        $this->actor->role->update(['permissions' => [...$this->actor->role->permissions,
            'payment_collection.request', 'payment_collection.approve_pickup', 'payment_collection.handover_pickup']]);
        $this->actingAs($this->actor->fresh(), 'api');
        $collection = app(\App\Services\Payments\PaymentCollectionService::class);
        $collection->request($settlement->id, 'pickup');
        $authorization = $collection->decide($settlement->id, 'approve', 'QA all paid parcels, test pickup only');
        $collection->pickup($settlement->id, $authorization->pickup_code, 'QA recipient', 'QA synthetic handover evidence');
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertSame([], $delivery->synchronize([$vn->id]));
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'consignment_delivery_completed')->where('entity_id', $order->id)->count());
        $this->assertSame(1, \App\Models\CustomerNotification::where('idempotency_key', 'consignment:'.$order->id.':delivery-completed')->count());
    }

    public function test_partial_purchase_settlements_bill_only_the_selected_package_service_and_allocate_goods_cumulatively(): void
    {
        $this->actor->role->update(['permissions' => ['orders.read', 'orders.update', 'cn_packages.update', 'payment_vouchers.read', 'payment_vouchers.create', 'payments.confirm', 'invoices.create',
            'payment_collection.request', 'payment_collection.approve_pickup', 'payment_collection.handover_pickup']]);
        $this->actingAs($this->actor->fresh(), 'api');
        \App\Models\PaymentAccount::where('is_default', true)->update(['is_default' => false]);
        \App\Models\PaymentAccount::create(['bank_name' => 'QA', 'account_number' => 'QA-ONLY', 'account_holder' => 'QA', 'is_default' => true, 'is_active' => true]);
        $order = Order::create(['order_code' => 'VAS-PARTIAL-'.Str::random(10), 'customer_id' => $this->customer->id, 'status' => 'pending',
            'product_total_vnd' => 1000, 'product_total_cny' => '3.00', 'exchange_rate' => '333.3333', 'exchange_rate_locked_at' => now()]);
        $order->forceFill(['service_order_kind' => 'purchase', 'financial_policy_version' => 1])->save();
        $item = $order->items()->create(['product_name' => 'Partial QA', 'quantity' => 3, 'price_cny' => '1.00', 'subtotal_cny' => '3.00', 'subtotal_vnd' => 1000]);
        $purchase = $order->taobaoPurchaseOrders()->create([
            'external_order_code' => 'QA-'.Str::uuid(), 'status' => 'confirmed',
            'purchased_at' => now(), 'confirmed_at' => now(), 'confirmed_by' => $this->actor->id,
        ]);
        $purchase->items()->create(['order_item_id' => $item->id, 'quantity' => 3]);
        $request = $this->historicalInspection($order);
        $payments = app(\App\Services\Payments\PaymentVoucherService::class);
        $deposit = $payments->createDepositVoucher($order->id, 65);
        $payments->confirmTransaction($deposit->id, ['amount' => 650, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid(), 'note' => 'QA đã nhận tiền mặt theo chứng từ thử nghiệm.']);
        $order->update(['status' => 'waiting_cn_warehouse']);
        $packages = [$this->package($order, [$item->id => 1]), $this->package($order, [$item->id => 2])];
        foreach ($packages as $i => $package) {
            $this->measure($package, 'initial', '1');
            $task = OrderServiceTask::where('request_id', $request->id)->where('cn_package_id', $package->id)->firstOrFail();
            app(ValueAddedService::class)->complete($task->id, $this->actor->id, ['quantity' => $i + 1, 'evidence' => ['qa-receipt-photo'], 'note' => 'QA kiểm đếm thực tế']);
            $notification = \App\Models\CustomerNotification::where('idempotency_key', 'vas:'.$order->id.':service-completed:'.$task->id)->firstOrFail();
            $this->assertSame('vas_completed', $notification->type);
            $this->assertSame('in_app', $notification->channel);
            $this->assertSame('/tai-khoan/don-mua-ho/'.$order->id, $notification->action_url);
            app(ValueAddedService::class)->complete($task->id, $this->actor->id, ['quantity' => $i + 1, 'evidence' => ['qa-receipt-photo'], 'note' => 'QA kiểm đếm thực tế']);
            $this->assertSame(1, \App\Models\CustomerNotification::where('idempotency_key', $notification->idempotency_key)->count());
            $this->measure($package, 'final', '1');
        }
        $destination = \App\Models\VnWarehouse::create(['code' => 'VP-'.Str::random(8), 'name' => 'Partial QA', 'status' => 'active', 'address' => 'QA warehouse']);
        $rate = \App\Models\ShippingRate::create(['name' => 'Partial QA fixed', 'warehouse_id' => $destination->id, 'valid_from' => now()->subDay(), 'valid_to' => now()->addYear(), 'effective_from' => now()->subDay(), 'status' => 'active']);
        \App\Models\ShippingRateDetail::create(['rate_id' => $rate->id, 'shipping_rate_id' => $rate->id, 'weight_from' => 0, 'weight_to' => 99999, 'min_weight' => 0, 'max_weight' => 99999, 'price_per_kg' => 1000, 'price' => 1000, 'price_type' => 'fixed']);
        $batch = \App\Models\CnBatch::create(['batch_code' => 'PARTIAL-'.Str::random(10), 'warehouse_id' => $this->cn, 'destination_warehouse_id' => $destination->id, 'shipping_type' => 'normal', 'status' => 'arrived_vn']);
        $batch->forceFill(['tax_confirmation_required' => false])->save(); // Historical partial-settlement fixture.
        $receipt = \App\Models\VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $destination->id, 'batch_code' => $batch->batch_code, 'status' => 'confirmed', 'received_at' => now(), 'confirmed_at' => now(), 'total_expected_packages' => 2]);
        $vouchers = [];
        foreach ($packages as $package) {
            $vn = \App\Models\VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $package->id, 'tracking_number_snapshot' => $package->tracking_number, 'actual_weight' => 1, 'inspection_status' => 'inspected', 'payment_status' => 'unpaid', 'delivery_status' => 'inspected', 'received_at' => now()]);
            $response = $this->postJson('/graphql', ['query' => 'query($input: PreviewPaymentVoucherInput!){previewPaymentVoucher(input:$input){vas_total vas_items{id cn_package_id service_name amount_vnd} gross_total product_total}}',
                'variables' => ['input' => ['package_ids' => [(string) $vn->id]]]])->assertOk();
            $this->assertEmpty($response->json('errors'), json_encode($response->json(), JSON_UNESCAPED_UNICODE));
            $preview = $response->json('data.previewPaymentVoucher');
            $this->assertCount(1, $preview['vas_items']);
            $this->assertSame((string) $package->id, $preview['vas_items'][0]['cn_package_id']);
            $this->assertSame((float) $preview['vas_total'], (float) $preview['vas_items'][0]['amount_vnd']);
            $this->assertNotEmpty($preview['vas_items'][0]['service_name']);
            $vouchers[] = $payments->create(['package_ids' => [$vn->id], 'request_uuid' => (string) Str::uuid(), 'delivery_method' => 'pickup_at_warehouse', 'vn_warehouse_id' => $destination->id, 'payment_method_expected' => 'cash']);
        }
        $this->assertSame(333, (int) $vouchers[0]->items()->where('item_type', 'order_amount')->sum('amount'));
        $this->assertSame(667, (int) $vouchers[1]->items()->where('item_type', 'order_amount')->sum('amount'));
        $this->assertSame(3000, (int) $vouchers[0]->items()->where('item_type', 'vas_fee')->sum('amount'));
        $this->assertSame(6000, (int) $vouchers[1]->items()->where('item_type', 'vas_fee')->sum('amount'));
        $this->assertSame(333, (int) $vouchers[0]->deposit_applied);
        $this->assertSame(317, (int) $vouchers[1]->deposit_applied);
        $this->assertSame(2, \App\Models\OrderServiceChargeLine::where('service_charge_id', \App\Models\OrderServiceCharge::where('order_id', $order->id)->value('id'))->whereNotNull('active_voucher_item_id')->count());

        config(['payment_collection.pickup' => true]);
        $order->update(['status' => 'receiving']);
        $collection = app(\App\Services\Payments\PaymentCollectionService::class);
        foreach ($vouchers as $index => $voucher) {
            $payments->confirmTransaction($voucher->id, [
                'amount' => $voucher->remaining_amount, 'payment_method' => 'cash', 'idempotency_key' => (string) Str::uuid(),
                'note' => 'QA synthetic cash receipt for partial purchase.',
            ]);
            $this->assertSame('receiving', $order->fresh()->status, 'Payment cannot replace physical handover.');
            $collection->request($voucher->id, 'pickup');
            $authorization = $collection->decide($voucher->id, 'approve', 'QA verified parcel and handover scope.');
            $collection->pickup($voucher->id, $authorization->pickup_code, 'QA recipient', 'QA synthetic handover evidence');
            $this->assertSame($index === 0 ? 'receiving' : 'completed', $order->fresh()->status);
        }
        $delivered = \App\Models\VnPackage::whereIn('cn_package_id', array_map(fn ($package) => $package->id, $packages))->pluck('id')->all();
        $this->assertSame([], app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($delivered));
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'purchase_delivery_completed')->where('entity_id', $order->id)->count());
    }

    public function test_service_images_are_private_bounded_and_immutable_after_completion(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $order = $this->order();
        $service = $this->historicalInspection($order);
        $package = $this->package($order, [$order->items()->first()->id => 5]);
        app(ValueAddedService::class)->mapPackage($package);
        $task = OrderServiceTask::where('request_id', $service->id)->where('cn_package_id', $package->id)->firstOrFail();
        $controller = app(\App\Http\Controllers\ConsignmentOperationsController::class);
        $request = function (array $data = [], array $files = [], $user = null) {
            $request = \Illuminate\Http\Request::create('/', 'POST', $data, [], $files);
            $request->setUserResolver(fn () => $user ?? $this->actor);
            return $request;
        };
        $image = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
        $first = $controller->upload($request([], ['images' => [$image()]]), $task->id);
        $path = $first['paths'][0];
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($path);
        $this->assertFileDoesNotExist(storage_path('app/public/'.$path));
        $controller->removeEvidence($request(['path' => $path]), $task->id);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($path);
        $batch = $controller->upload($request([], ['images' => array_map(fn () => $image(), range(1, 12))]), $task->id);
        $next = $controller->upload($request([], ['images' => array_map(fn () => $image(), range(1, 8))]), $task->id);
        $this->assertSame(20, $next['total_images']);
        try {
            $controller->upload($request([], ['images' => [$image()]]), $task->id);
            $this->fail('Twenty-first image accepted.');
        } catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
        $this->assertCount(20, \Illuminate\Support\Facades\Storage::disk('local')->files('service-evidence/'.$task->id));
        config(['cn_warehouse.batch_warehouse_assignments.'.$this->actor->id => [$this->cn + 99999]]);
        try {
            $controller->upload($request([], ['images' => [$image()]]), $task->id);
            $this->fail('Foreign warehouse accepted.');
        } catch (HttpException $error) { $this->assertSame(403, $error->getStatusCode()); }
        config(['cn_warehouse.batch_warehouse_assignments.'.$this->actor->id => [$this->cn]]);
        try {
            $controller->removeEvidence($request(['path' => '../outside.png']), $task->id);
            $this->fail('Traversal accepted.');
        } catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
        $task->update(['status' => 'completed', 'evidence' => [$batch['paths'][0]]]);
        try {
            $controller->removeEvidence($request(['path' => $batch['paths'][0]]), $task->id);
            $this->fail('Completed evidence removed.');
        } catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $customerController = app(\App\Http\Controllers\CustomerValueAddedController::class);
        $owned = $request([], [], $this->account);
        $this->assertSame(200, $customerController->evidence($owned, $task->id, 0)->getStatusCode());
        $other = new CustomerAccount(['customer_id' => $this->customer->id + 99999]);
        try {
            $customerController->evidence($request([], [], $other), $task->id, 0);
            $this->fail('Other customer viewed private evidence.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $error) { $this->assertSame(Order::class, $error->getModel()); }
        $imageUrl = '/customer-portal/value-added-tasks/'.$task->id.'/evidence/0';
        $this->getJson($imageUrl)->assertUnauthorized();
        $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
        $imageResponse = $this->get($imageUrl)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', $imageResponse->headers->get('Cache-Control'));
        $this->getJson('/customer-portal/orders/'.$order->id.'/value-added-services')->assertOk()->assertJsonPath('services.0.tasks.0.evidence_urls.0', $imageUrl);
        $foreignCustomer = Customer::create(['code' => 'IMG-'.Str::random(10), 'name' => 'QA other owner', 'phone' => '0900000001', 'status' => 'active']);
        $foreignAccount = CustomerAccount::create(['customer_id' => $foreignCustomer->id, 'email' => Str::uuid().'@images.test', 'password' => 'test-password-123', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($foreignAccount, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $foreignAccount->password)]);
        $this->getJson($imageUrl)->assertNotFound();
        $this->getJson('/customer-portal/orders/'.$order->id.'/value-added-services')->assertNotFound();
        config(['consignment.enabled' => false]);
        $this->assertCount(1, $customerController->index($owned, $order->id)['services']);
        $this->assertSame($order->id, app(\App\Http\Controllers\ConsignmentController::class)->show($owned, $order->id)['order']['id']);
    }

    public function test_approved_unperformed_service_cancellation_preserves_history_and_allows_new_consent(): void
    {
        $this->actor->role->update(['permissions' => ['all']]);
        $actor = $this->actor->fresh(); $this->actingAs($actor, 'api');
        foreach ([['consignment', false], ['purchase', false], ['purchase', true]] as [$kind, $partial]) {
            if ($kind === 'consignment') $order = $this->order();
            else {
                $order = Order::create(['order_code' => 'QA-VAS-'.Str::random(10), 'customer_id' => $this->customer->id, 'service_order_kind' => 'purchase', 'status' => 'pending', 'financial_policy_version' => 1]);
                $order->items()->create(['product_name' => 'QA purchase SKU', 'quantity' => $partial ? 40 : 5, 'unit_price_cny' => 0, 'subtotal_cny' => 0]);
            }
            $service = $this->historicalInspection($order);
            $itemId = $order->items()->value('id');
            $package = $this->package($order, [$itemId => $partial ? 3 : 5]);
            app(ValueAddedService::class)->mapPackage($package);
            $task = $service->tasks()->firstOrFail();
            $completed = null;
            if ($partial) {
                $otherPackage = $this->package($order, [$itemId => 37]);
                $otherTask = $service->tasks()->where('cn_package_id', $otherPackage->id)->sole();
                $completed = app(ValueAddedService::class)->complete($otherTask->id, $actor->id, [
                    'quantity' => 37, 'evidence' => ['qa-evidence-only'], 'note' => 'QA kiểm đếm xong kiện khác.',
                ])->fresh();
                $this->assertGreaterThan(0, $completed->amount_vnd);
            }
            try { app(ValueAddedService::class)->cancel($service->id, null, $actor->id, 'Staff cannot cancel directly after arrival.'); $this->fail('Approval bypass'); }
            catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
            $task->update(['status' => 'incident', 'note' => 'QA warehouse cannot perform, no work done.']);
        $case = \App\Models\SupportCase::create(['code' => 'KG-SC-'.Str::random(10), 'type' => 'support', 'category' => 'order_change',
            'title' => 'QA unperformed service cancellation', 'description' => 'QA TEST warehouse confirms no work performed',
            'customer_id' => $order->customer_id, 'order_id' => $order->id, 'status' => 'verifying', 'assigned_to' => $actor->id,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64)]);
        $evidence = $case->attachments()->create(['path' => 'qa/split.pdf', 'name' => 'QA verified split basis', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
        $context = app(\App\Services\Support\CaseInvestigationService::class)->inspect($case, $actor);
        foreach (app(\App\Services\Support\CaseProcedureService::class)->verificationSteps($case, $context['guidance']['stage']) as $step) {
            \App\Models\CaseWorkItem::create(['support_case_id' => $case->id, 'kind' => $step['kind'], 'department' => $step['department'],
                'idempotency_key' => (string) Str::uuid(), 'created_by' => $actor->id,
                'title' => 'QA verified source basis', 'status' => 'completed', 'result' => 'QA TEST source verified before split', 'details' => [], 'evidence_attachment_id' => $evidence->id]);
        }
        \App\Models\CaseResolution::create(['support_case_id' => $case->id, 'plan' => 'source_update', 'root_cause' => 'customer_request', 'responsible_party' => 'customer',
            'findings' => 'QA verified no work performed and no service cost', 'proposed_by' => $actor->id, 'approved_by' => $actor->id,
            'approved_at' => now(), 'version' => 2, 'evidence_attachment_id' => $evidence->id]);

            $plans = app(\App\Services\Support\SupportPublicPlan::class);
            $changes = app(\App\Services\Support\ValueAddedChangePlan::class);
            $requestChange = ['request_id' => $service->id, 'no_work_performed' => true,
                'reason' => 'Khách và kho thống nhất không thực hiện dịch vụ này.',
                ...($partial ? ['task_ids' => [$task->id]] : [])];
            if ($completed) {
                foreach ([409 => $completed->id, 422 => $completed->id + 1000000] as $status => $invalidTask) {
                    try {
                        $changes->freeze($case, array_replace($requestChange, ['task_ids' => [$invalidTask]]), $actor);
                        $this->fail('A completed or unrelated package was allowed to be cancelled.');
                    } catch (HttpException $error) {
                        $this->assertSame($status, $error->getStatusCode());
                    }
                }
            }
            $plan = $plans->publish($case->fresh(), ['version' => $case->fresh()->version, 'idempotency_key' => (string) Str::uuid(),
                'summary' => 'Kho xác nhận chưa thực hiện kiểm đếm, chưa phát sinh chi phí. Đề nghị hủy đăng ký này.', 'requires_acceptance' => true,
                'vas_change' => $requestChange], $actor);
            try { $changes->execute($case, $actor, $plan['id']); $this->fail('Missing customer consent'); }
            catch (HttpException $error) { $this->assertSame(422, $error->getStatusCode()); }
            $plans->decide($case, ['plan_id' => $plan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()], $this->account->id);
            $result = $changes->execute($case, $actor, $plan['id']);
            $this->assertSame($result, $changes->execute($case, $actor, $plan['id']));
            if ($completed) {
                $this->assertSame([$package->id], $plan['vas_change']['package_ids']);
                $this->assertSame('requested', $service->fresh()->status);
                $this->assertSame('cancelled', $task->fresh()->status);
                $this->assertEquals($completed->getAttributes(), $completed->fresh()->getAttributes());
                $this->assertSame(1, DB::table('order_service_charge_lines')->where('service_task_id', $completed->id)->count());
                $this->assertSame(0, DB::table('order_service_charge_lines')->where('service_task_id', $task->id)->count());
                app(ValueAddedService::class)->mapPackage($package);
                $this->assertSame('cancelled', $task->fresh()->status);
                $changes->assertApplied($case);

                continue;
            }
            $this->assertSame('cancelled', $service->fresh()->status);
            $this->assertNull($service->fresh()->active_slot);
            $this->assertSame('cancelled', $task->fresh()->status);
            $changes->assertApplied($case);
            $wood = FeeRateCard::where('service_id', DB::table('fee_services')->where('code', 'WOOD_PACKING')->value('id'))
                ->where('status', 'published')->first() ?? $this->publishCard('WOOD_PACKING');
            $new = app(ValueAddedService::class)->request($order->id, ['service_id' => $wood->service_id, 'rate_card_id' => $wood->id,
                'scope' => 'order', 'item_ids' => [], 'consent_evidence' => 'Khách QA đồng ý đăng ký đóng gỗ.'], $this->account->id, null);
            $this->assertNotSame($service->id, $new->id);
            $this->assertSame(2, OrderServiceRequest::where('order_id', $order->id)->count());
            $this->assertSame('waiting', $new->tasks()->where('cn_package_id', $package->id)->value('status'));
            $this->assertSame('cancelled', $task->fresh()->status);
            $this->assertSame(0, DB::table('order_service_charge_lines')->whereIn('service_task_id', [$task->id, $new->tasks()->value('id')])->count());
            $this->assertSame(1, $case->actions()->where('action', 'vas_change_executed')->count());
            try { $service->fresh()->update(['consent_evidence' => 'Rewrite old consent']); $this->fail('Cancelled history changed'); }
            catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
            try { $new->replicate()->save(); $this->fail('Duplicate active service accepted'); }
            catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23000', $error->errorInfo[0]); }
            $nextPlan = $plans->publish($case->fresh(), ['version' => $case->fresh()->version, 'idempotency_key' => (string) Str::uuid(),
                'summary' => 'QA second plan must be rejected when warehouse source changes.', 'requires_acceptance' => true,
                'vas_change' => ['request_id' => $new->id, 'no_work_performed' => true, 'reason' => 'QA customer requests a second cancellation.']], $actor);
            $plans->decide($case, ['plan_id' => $nextPlan['id'], 'decision' => 'accept', 'idempotency_key' => (string) Str::uuid()], $this->account->id);
            $new->tasks()->firstOrFail()->update(['note' => 'QA source changed after customer decision']);
            try { $changes->execute($case, $actor, $nextPlan['id']); $this->fail('Stale plan executed'); }
            catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
            $this->assertSame('requested', $new->fresh()->status);
            $new->tasks()->firstOrFail()->update(['actual_quantity' => 1]);
            try { $changes->freeze($case, ['request_id' => $new->id, 'no_work_performed' => true, 'reason' => 'QA false no-work statement must fail'], $actor); $this->fail('Recorded work cancelled'); }
            catch (HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }

        }
    }

    public function test_consignment_creation_and_estimate_have_distinct_budgets_from_portal_reads(): void
    {
        $directory = storage_path('consignment-throttle-'.Str::uuid());
        mkdir($directory, 0700, true);
        try {
            foreach ([false, true] as $index => $atomic) {
                // Both drivers retain numeric throttles; the Atomic adapter inherits Laravel's signature/prefix.
                config(['consignment.enabled' => true, 'business.writes_enabled' => true, 'rate_limiting.enabled' => $atomic]);
                if ($atomic) $this->app->instance(\App\Services\RateLimiting\Admission::class, new \App\Services\RateLimiting\AtomicAdmission($directory, 'consignment-http-regression'));
                $this->actingAs($this->account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->account->password)]);
                for ($i = 0; $i < 12; $i++) $this->getJson('/customer-portal/consignments')->assertOk();
                for ($i = 0; $i < 10; $i++) $this->postJson('/customer-portal/consignments', $this->input())->assertOk();
                $this->postJson('/customer-portal/consignments', $this->input())->assertStatus(429);
                for ($i = 0; $i < 20; $i++) $this->postJson('/customer-portal/consignments/estimate', [])->assertUnprocessable();
                $this->postJson('/customer-portal/consignments/estimate', [])->assertStatus(429);
                $this->assertSame(10 * ($index + 1), Order::where('customer_id', $this->customer->id)->count());
            }
        } finally {
            $this->assertStringStartsWith(realpath(storage_path()).DIRECTORY_SEPARATOR, realpath($directory));
            \Illuminate\Support\Facades\File::deleteDirectory($directory);
        }
    }
}
