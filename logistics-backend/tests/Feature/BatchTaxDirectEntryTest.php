<?php

namespace Tests\Feature;

use App\Models\{CnBatch, CnBatchPackage, CnPackage, Customer, Order, OrderTracking, Role, User, VnBatchReceipt, VnPackage};
use App\Services\Payments\VoucherImportTax;
use App\Services\Warehouses\China\BatchJourney;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BatchTaxDirectEntryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_direct_tax_draft_confirmation_and_exact_allocation(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $reference = CnBatch::whereNotNull('cross_border_service_id')->whereNotNull('logistics_partner_id')->firstOrFail();
        $batch = new CnBatch;
        $batch->forceFill([
            'batch_code' => 'DIRECT-QA-'.Str::random(12), 'warehouse_id' => $reference->warehouse_id,
            'destination_warehouse_id' => $reference->destination_warehouse_id, 'status' => 'exporting',
            'shipping_type' => 'normal', 'departed_at' => now()->subHour(), 'journey_status' => 'import_customs_processing',
            'journey_required' => true, 'tax_confirmation_required' => true,
            'cross_border_service_id' => $reference->cross_border_service_id, 'cross_border_route_id' => $reference->cross_border_route_id,
            'logistics_partner_id' => $reference->logistics_partner_id,
        ])->save();
        $adminRole = Role::create(['name' => 'Direct tax QA '.Str::random(6), 'permissions' => ['all']]);
        $actor = $this->staff($adminRole);
        $second = $this->staff($adminRole);
        $viewer = $this->staff(Role::create(['name' => 'Direct tax QA read '.Str::random(6), 'permissions' => ['cn_batches.read', 'cn_batches.tax_read']]));
        $this->actingAs($actor, 'api');
        $packages = $this->fixtures($batch);
        app(BatchJourney::class)->transition($batch->id, [
            'request_key' => (string) Str::uuid(), 'expected_status' => 'import_customs_processing',
            'next_status' => 'import_customs_cleared', 'occurred_at' => now()->toIso8601String(),
            'source' => 'partner_notification', 'reference' => 'QA tax document',
            'return_occurred_at' => now()->toIso8601String(),
        ], $actor);
        $batch->forceFill(['status' => 'arrived_vn'])->save();
        $url = '/api/cn-batches/'.$batch->id.'/import-tax';
        $receipt = VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $batch->destination_warehouse_id,
            'batch_code' => $batch->batch_code, 'status' => 'confirmed', 'total_expected_packages' => count($packages),
            'received_at' => now(), 'confirmed_at' => now()]);
        $vn = collect($packages)->map(fn ($package) => VnPackage::create([
            'cn_package_id' => $package->id, 'vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id,
            'tracking_number_snapshot' => $package->tracking_number, 'actual_weight' => 5, 'received_at' => now(),
            'inspection_status' => 'inspected', 'payment_status' => 'unpaid', 'delivery_status' => 'inspected',
        ]));
        $tax = app(VoucherImportTax::class);
        $this->assertFalse($tax->eligibility($vn)[$vn->first()->id]['eligible']);
        $data = $this->getJson($url)->assertOk()->json();
        $this->assertCount(60, $data['goods']);
        $this->assertCount(2, array_unique(array_column($data['goods'], 'customer_id')));
        $this->assertSame(['purchase','consignment'], array_values(array_unique(array_column($data['goods'], 'kind'))));
        $this->assertSame(10, $data['goods'][0]['quantity']);
        $ids = array_column($data['goods'], 'id');
        $draft = ['version' => $data['version'], 'cargo_token' => $data['cargo_token'], 'request_key' => (string) Str::uuid(),
            'items' => [['id'=>$ids[0], 'duty'=>'50000', 'vat'=>'44000'], ['id'=>$ids[1], 'duty'=>'0', 'vat'=>null],
                ['id'=>$ids[2], 'duty'=>'0', 'vat'=>'20000']]];
        $this->actingAs($viewer,'api')->postJson($url,$draft)->assertForbidden();
        $this->actingAs($actor,'api')->postJson($url,[...$draft, 'items'=>[['id'=>$ids[0],'duty'=>'-10']]])->assertUnprocessable();
        $this->postJson($url,[...$draft, 'items'=>[['id'=>$ids[0],'duty'=>'100.5']]])->assertUnprocessable();
        $this->postJson($url,[...$draft, 'items'=>[['id'=>$ids[0],'customs_value'=>'10000']]])->assertUnprocessable();
        $this->postJson($url,[...$draft, 'items'=>[['id'=>PHP_INT_MAX,'duty'=>'0']]])->assertUnprocessable();
        $this->postJson($url,$draft)->assertOk()->assertJsonPath('status','draft')->assertJsonPath('version',1);
        $this->postJson($url,$draft)->assertOk()->assertJsonPath('version',1);
        $this->actingAs($second,'api')->postJson($url,[...$draft,'request_key'=>(string) Str::uuid()])->assertConflict();
        $this->actingAs($actor,'api');
        $draftData = $this->getJson($url)->assertOk()->assertJsonPath('entry_method','direct_vnd')
            ->assertJsonPath('totals.batch.total','114000')->assertJsonPath('totals.batch.complete',2)
            ->assertJsonPath('saved.1.duty','0')->assertJsonPath('saved.1.vat',null)
            ->assertJsonPath('saved.3.duty',null)->assertJsonPath('saved.0.customs_value',null)->json();
        $this->assertFalse($tax->eligibility($vn)[$vn->first()->id]['eligible']);
        $confirmation = [
            'customs_record_id'=>$draftData['customs_record_id'], 'tax_version'=>1, 'cargo_token'=>$data['cargo_token'],
            'request_key'=>(string) Str::uuid(), 'tax_reconciled'=>true, 'tax_obligation'=>'fulfilled',
        ];
        $this->postJson($url.'/confirm',$confirmation)->assertConflict()->assertJsonPath('message','Còn 58 dòng sản phẩm chưa nhập đủ tiền thuế. Vui lòng hoàn thành trước khi xác nhận.');
        $full = [...$draft, 'version'=>1, 'request_key'=>(string) Str::uuid(),
            'items'=>array_map(fn ($id, $offset)=>['id'=>$id, 'duty'=>$offset===0?'50000':($offset===59?'7':'0'),
                'vat'=>$offset===0?'44000':($offset===2?'20000':'0')], $ids,array_keys($ids))];
        $this->postJson($url,$full)->assertOk()->assertJsonPath('status','estimated');
        $this->actingAs($viewer,'api')->postJson($url.'/confirm',[...$confirmation,'tax_version'=>2])->assertForbidden();
        $this->actingAs($actor,'api')->postJson($url.'/confirm',[...$confirmation,'tax_version'=>2])->assertOk();
        $this->postJson($url.'/confirm',[...$confirmation,'tax_version'=>2])->assertOk();
        $this->postJson($url,$full)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('status','confirmed')
            ->assertJsonPath('totals.batch.total','114007')->assertJsonPath('totals.batch.complete',60);
        $all = [];
        foreach ($vn as $i=>$package) {
            $lines = $tax->quote(collect([$package]), (int) $packages[$i]->order->customer_id, false);
            foreach ($lines as $line) {
                $this->assertSame((int) $packages[$i]->order->customer_id, $line['customer_id']);
                $all[]=$line;
            }
        }
        $this->assertCount(60,array_unique(array_column($all,'tax_item_id')));
        $this->assertSame(50007,array_sum(array_column($all,'duty')));
        $this->assertSame(64000,array_sum(array_column($all,'vat')));
        $this->assertSame(1, DB::table('audit_logs')->where('entity_type',CnBatch::class)->where('entity_id',$batch->id)->where('action','cn_batch_tax_confirmed')->count());
    }

    private function staff(Role $role): User
    {
        return User::create(['name'=>'QA Direct Tax','email'=>Str::random(22).'@qa.test','password'=>Str::random(40),'role_id'=>$role->id,'status'=>'active']);
    }

    private function fixtures(CnBatch $batch): array
    {
        $result=[];
        foreach (['purchase','consignment'] as $kind) {
            $customer=Customer::create(['name'=>'QA '.$kind,'code'=>strtoupper(Str::random(9)),'phone'=>'09'.random_int(10000000,99999999),'status'=>'active']);
            $order=Order::create(['order_code'=>'DT-'.Str::random(12),'customer_id'=>$customer->id,'status'=>'receiving','total_amount'=>0]);
            $order->forceFill(['service_order_kind'=>$kind])->save();
            $split=null;
            for ($p=0;$p<2;$p++) {
                $tracking=OrderTracking::create(['order_id'=>$order->id,'tracking_number'=>'DT'.Str::random(12),'status'=>'shipped']);
                $package=CnPackage::create(['warehouse_id'=>$batch->warehouse_id,'order_id'=>$order->id,'order_tracking_id'=>$tracking->id,
                    'tracking_number'=>$tracking->tracking_number,'weight'=>5,'received_at'=>now()->subDays(1),'status'=>'matched','package_condition'=>'intact']);
                CnBatchPackage::create(['cn_batch_id'=>$batch->id,'cn_package_id'=>$package->id]);
                for ($i=0;$i<15;$i++) {
                    $item=$i===0 && $split ? $split : $order->items()->create(['product_name'=>'QA sản phẩm '.$i,'quantity'=>20,'price_cny'=>$kind==='purchase'?10:0,'unit_price_vnd'=>$kind==='purchase'?50000:0]);
                    if ($i===0) $split=$item;
                    $package->packageItems()->create(['order_item_id'=>$item->id,'quantity'=>10]);
                }
                $result[]=$package;
            }
        }
        return $result;
    }
}
