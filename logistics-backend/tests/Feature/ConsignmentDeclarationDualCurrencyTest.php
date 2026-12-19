<?php

namespace Tests\Feature;

use App\Models\CnPackage;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Orders\ConsignmentIntake;
use Database\Seeders\ConsignmentVasQaSeeder;
use Database\Seeders\CrossBorderFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ConsignmentDeclarationDualCurrencyTest extends TestCase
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
        config(['cross_border.enabled' => true, 'consignment.enabled' => true, 'business.writes_enabled' => true]);
        DB::table('cn_warehouses')->updateOrInsert(['code' => 'QC'], ['name' => 'Quang Chau', 'address' => 'Guangzhou', 'status' => 'active']);
        DB::table('vn_warehouses')->updateOrInsert(['code' => 'VN'], ['name' => 'Hà Nội', 'address' => 'Hà Nội', 'status' => 'active']);
        if (! DB::table('cross_border_routes')->where('code','QC-HN-01')->exists()) $this->seed(CrossBorderFoundationSeeder::class);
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
        $role = Role::create(['name' => 'Consignment FIN01 QA '.Str::random(8), 'permissions' => ['orders.read', 'orders.update', 'cn_packages.update']]);
        $this->actor = User::create(['name'=>'FIN01 QA','email'=>Str::uuid().'@fin01.test','password'=>'isolated-qa-password','role_id' => $role->id, 'status' => 'active']);
    }



    private function payload(): array
    {
        $a='DECL-QA-'.Str::uuid();
        $b='DECL-QA-'.Str::uuid();
        return [
            'idempotency_key'=>(string) Str::uuid(),'cn_warehouse_id'=>$this->cn,'customer_address_id'=>$this->address->id,
            'cross_border_service_id'=>$this->service,'cross_border_route_id'=>$this->route,
            'terms_version'=>'decl-qa','accept_terms'=>true,'consent_evidence'=>'Đồng ý dữ liệu thử trên QA.',
            'items'=>[
                ['product_name'=>'Khai báo QA A','quantity'=>3,'unit_cny'=>'10.125','unit_vnd'=>'38500',
                    'trackings'=>[['code'=>$a,'quantity'=>1],['code'=>$b,'quantity'=>2]]],
                ['product_name'=>'Khai báo QA B','quantity'=>1,'unit_cny'=>'0.25','unit_vnd'=>'600',
                    'trackings'=>[['code'=>$a,'quantity'=>1]]],
            ],
        ];
    }

    private function draft(?array $payload = null): Order
    {
        return app(ConsignmentIntake::class)->create($this->customer->id,$this->account->id,$payload ?? $this->payload());
    }

    private function cargo(Order $order): array
    {
        $batches=[];
        foreach ($order->orderTrackings()->orderBy('id')->get() as $tracking) {
            $package=CnPackage::create(['order_id'=>$order->id,'warehouse_id'=>$this->cn,'tracking_number'=>$tracking->tracking_number,
                'received_at'=>now(),'status'=>'matched']);
            $package->update(['order_tracking_id'=>$tracking->id]);
            $tracking->load('trackingItems');
            foreach ($tracking->trackingItems as $part) {
                $package->packageItems()->create(['order_item_id'=>$part->order_item_id,'quantity'=>$part->quantity]);
            }
            $batch=\App\Models\CnBatch::create(['batch_code'=>'DECL-QA-'.Str::random(8),'warehouse_id'=>$this->cn,
                'destination_warehouse_id'=>$order->consignmentDetail->vn_warehouse_id,'status'=>'exporting','total_packages'=>1,'total_weight'=>6]);
            $batch->forceFill(['journey_status'=>'import_customs_processing'])->save();
            \App\Models\CnBatchPackage::create(['cn_batch_id'=>$batch->id,'cn_package_id'=>$package->id]);
            $batches[]=$batch;
        }
        return $batches;
    }

    public function test_dual_totals_and_batch_allocations_are_independent_of_exchange_rate(): void
    {
        $order=$this->draft();
        $decl=app(\App\Services\Orders\ConsignmentDeclarationItems::class);
        $rows=$decl->list($order);
        $this->assertSame(['10.125','38500','30.375','115500'],array_values(array_intersect_key($rows[0],array_flip(['unit_cny','unit_vnd','total_cny','total_vnd']))));
        $this->assertSame(['30.625','116100'],array_column($decl->totals($order),'amount'));
        DB::table((new \App\Models\ExchangeRate)->getTable())->where('from_currency','CNY')->update(['rate'=>9999]);
        $this->assertSame(['30.625','116100'],array_column($decl->totals($order),'amount'));
        [$first,$second]=$this->cargo($order);
        $engine=app(\App\Services\Warehouses\China\ImportTaxEstimate::class);
        $one=$engine->view($first)['goods'];
        $two=$engine->view($second)['goods'];
        $this->assertSame(['10.125','0.25'],array_column($one,'total_cny'));
        $this->assertSame(['38500','600'],array_column($one,'total_vnd'));
        $this->assertSame('20.25',$two[0]['total_cny']);
        $this->assertSame('77000',$two[0]['total_vnd']);
        $this->assertNull($engine->view($first)['totals']);
        $this->assertSame('12200',\App\Services\Warehouses\China\ImportTaxEstimate::amounts(['customs_value'=>'100000','duty_rate'=>'2','vat_rate'=>'10'])['total']);
        $this->assertSame(0,(int)$order->fresh()->product_total_vnd);
        $this->assertFalse((bool)$order->fresh()->purchase_fee_eligible);
        $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
    }

    public function test_rejects_missing_or_invalid_dual_values(): void
    {
        foreach ([['unit_cny'=>null],['unit_vnd'=>null],['unit_vnd'=>'38.5'],['unit_cny'=>'-1'],['unit_cny'=>'1e3']] as $bad) {
            $payload=$this->payload();
            $payload['items'][0]=array_replace($payload['items'][0],$bad);
            try {
                $this->draft($payload);
                $this->fail('Expected invalid declaration');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('items.0.'.array_key_first($bad),$e->errors());
            }
        }
    }

    private function legacy(): Order
    {
        $p=$this->payload();
        $p['items']=[$p['items'][0]];
        $order=$this->draft($p);
        DB::table('consignment_item_declarations')->where('order_id',$order->id)
            ->update(['declared_value'=>'10.0000','attributes'=>json_encode(['sku'=>'QA-original'])]);
        return $order;
    }

    public function test_owner_supplement_keeps_original_cny_audits_once_and_respects_completed_customs(): void
    {
        $order=$this->legacy();
        $item=$order->items()->sole();
        $svc=app(\App\Services\Orders\ConsignmentDeclarationItems::class);
        $input=['vnd_supplement'=>[['order_item_id'=>$item->id,'unit_vnd'=>'38500']]];
        [$a,$b]=$this->cargo($order);
        $engine=app(\App\Services\Warehouses\China\ImportTaxEstimate::class);
        $oldToken=$engine->view($a)['cargo_token'];
        $this->assertSame('3.3333',$engine->view($a)['goods'][0]['total_cny']);
        $this->assertSame('6.6667',$engine->view($b)['goods'][0]['total_cny']);
        $this->assertNull($svc->list($order)[0]['total_vnd']);
        try {
            $svc->supplementVnd($order,$this->account->id+1_000_000,$input);
            $this->fail('An unrelated customer may not supplement');
        } catch (HttpException $e) { $this->assertSame(404,$e->getStatusCode()); }
        $this->actingAs($this->account,'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$this->account->password)])->putJson('/customer-portal/consignments/'.$order->id.'/declaration',$input)
            ->assertOk()->assertJsonPath('declared_items.0.total_vnd','115500')->assertJsonPath('declared_items.0.total_cny','10');
        $svc->supplementVnd($order,$this->account->id,$input);
        $this->assertSame(1,\App\Models\AuditLog::where('entity_type','Order')->where('entity_id',$order->id)
            ->where('action','consignment_declaration_vnd_supplemented')->count());
        $this->assertSame($oldToken,$engine->view($a)['cargo_token']);
        $this->assertSame('38500',$engine->view($a)['goods'][0]['total_vnd']);
        $this->assertDatabaseMissing('payment_vouchers',['order_id'=>$order->id]);
        $b->forceFill(['journey_status'=>'import_customs_cleared'])->save();
        $this->assertFalse($svc->vndSupplementAllowed($order));
        $this->putJson('/customer-portal/consignments/'.$order->id.'/declaration',$input)->assertStatus(409);
    }

    public function test_export_record_preserved_and_import_record_blocks_late_supplement(): void
    {
        $order=$this->legacy();
        [$batch]=$this->cargo($order);
        $service=app(\App\Services\Orders\ConsignmentDeclarationItems::class);
        $record=function (string $direction) use ($batch): int {
            $event=DB::table('partner_transport_events')->insertGetId(['cn_batch_id'=>$batch->id,
                'event_code'=>$direction.'_customs_cleared','occurred_at'=>now(),'source'=>'manual','event_key'=>(string) Str::uuid()]);
            return DB::table('batch_customs_records')->insertGetId(['cn_batch_id'=>$batch->id,'event_id'=>$event,
                'direction'=>$direction,'reference'=>'DECL-QA-'.$direction,'created_at'=>now(),'updated_at'=>now()]);
        };
        $export=$record('export');
        $before=(array)DB::table('batch_customs_records')->find($export);
        $this->assertTrue($service->vndSupplementAllowed($order));
        $orderItem=$order->items()->sole()->id;
        $service->supplementVnd($order,$this->account->id,['vnd_supplement'=>[['order_item_id'=>$orderItem,'unit_vnd'=>'38500']]]);
        $this->assertSame($before,(array)DB::table('batch_customs_records')->find($export));
        $record('import');
        $this->assertFalse($service->vndSupplementAllowed($order));
        $this->expectException(HttpException::class);
        $service->supplementVnd($order,$this->account->id,['vnd_supplement'=>[['order_item_id'=>$orderItem,'unit_vnd'=>'38500']]]);
    }

    public function test_prepare_browser_account_in_isolated_qa(): void
    {
        if (! getenv('DECL_LIVE_FIXTURE')) $this->markTestSkipped('Opt-in browser fixture');
        $work=dirname(__DIR__,4);
        $this->assertSame(realpath($work.'/mysql/data'),realpath(DB::selectOne('SELECT @@datadir path')->path));
        $legacy=$this->legacy();
        [$batch]=$this->cargo($legacy);
        $this->actor->role->update(['permissions'=>['all']]);
        $token=$this->actor->createToken('declaration-qa')->plainTextToken;
        DB::commit();
        file_put_contents($work.'/evidence/browser-private.json',json_encode(['email'=>$this->account->email,
            'customer'=>$this->customer->id,'order'=>$legacy->id,'batch'=>$batch->id,'token'=>$token],JSON_THROW_ON_ERROR));
    }

}
