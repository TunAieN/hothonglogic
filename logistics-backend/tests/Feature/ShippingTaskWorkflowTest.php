<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\DeliveryRequest;
use App\Models\ExportItem;
use App\Models\ExportSlip;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Models\PaymentVoucherPackage;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\ShippingTask;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Shipping\GhnClient;
use App\Services\Shipping\GhnService;
use App\Services\Shipping\ShippingTaskService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ShippingTaskWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_creation_assigns_authenticated_actor_and_preserves_prior_tasks_after_account_switch(): void
    {
        $this->assertApprovedMysqlTestConnection();
        [$staff,$warehouse,$order] = $this->shippingFixture();
        [$admin,,$secondOrder] = $this->shippingFixture($warehouse);
        $admin->role->update(['permissions'=>['all']]);
        $service=app(ShippingTaskService::class);
        $make=fn($order,$extra=[])=>$service->create($extra+['order_ids'=>[$order->id],'carrier_code'=>'ghn',
            'scheduled_delivery_date'=>now()->addDay()->toDateString(),'vn_warehouse_id'=>$warehouse->id]);
        Auth::login($staff);
        $first=$make($order,['delivery_staff_id'=>$admin->id,'employee_id'=>$admin->id,'assignee_id'=>$admin->id,'delivery_method'=>'door_delivery']);
        $this->assertEquals($staff->id,$first->delivery_staff_id);
        $this->assertEquals($staff->id,$first->created_by);
        $this->assertEquals($staff->id,$first->exportSlip->delivery_staff_id);
        $this->assertEquals($staff->id,$first->exportSlip->created_by);
        $this->assertSame($staff->name,$service->task($first->id)['delivery_staff_name']);
        $this->assertSame($staff->name,$service->slip($first->exportSlip->id)['creator_name']);
        $audit=\App\Models\AuditLog::where('action','create_shipping_task')->where('entity_id',$first->id)->firstOrFail();
        $this->assertEquals($staff->id,$audit->user_id);
        $this->assertEquals($staff->id,$audit->after_data['delivery_staff_id']);
        Auth::login($admin);
        $second=$make($secondOrder,['delivery_method'=>'warehouse_pickup']);
        $this->assertEquals($admin->id,$second->delivery_staff_id);
        $this->assertEquals($admin->id,$second->created_by);
        $this->assertEquals($staff->id,$first->fresh()->delivery_staff_id);
        $this->assertSame('warehouse_pickup',$second->delivery_method);
        $row=collect($service->tasks([],1,100)['data'])->firstWhere('id',(string)$second->id);
        $this->assertSame($admin->name,$row['delivery_staff_name']);
        Http::assertNothingSent();
    }

    public function test_graphql_creation_accepts_no_staff_id_and_rejects_expired_or_unauthorized_sessions(): void
    {
        $this->assertApprovedMysqlTestConnection();
        [$user,$warehouse,$order]=$this->shippingFixture();
        $input=['order_ids'=>[$order->id],'carrier_code'=>'ghn','scheduled_delivery_date'=>now()->addDay()->toDateString(),'vn_warehouse_id'=>$warehouse->id];
        $query='mutation($input:CreateShippingTaskInput!){createShippingTask(input:$input){task{id delivery_staff_id delivery_staff_name}}}';
        $this->postJson('/graphql',['query'=>$query,'variables'=>['input'=>$input]])->assertOk()->assertJsonStructure(['errors']);
        Sanctum::actingAs($user,['*'],'api');
        $user->role->update(['permissions'=>['shipping_tasks.read']]);
        $this->postJson('/graphql',['query'=>$query,'variables'=>['input'=>$input]])->assertOk()->assertJsonStructure(['errors']);
        $user->role->update(['permissions'=>['shipping_tasks.create','shipping_tasks.read']]);
        $user->unsetRelation('role');
        $this->postJson('/graphql',['query'=>$query,'variables'=>['input'=>$input]])->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.createShippingTask.task.delivery_staff_id',(string)$user->id);
    }

    public function test_creation_rechecks_active_actor_and_existing_warehouse_condition(): void
    {
        $this->assertApprovedMysqlTestConnection();
        [$user,$warehouse,$order,$package]=$this->shippingFixture();
        Auth::login($user);
        $input=['order_ids'=>[$order->id],'carrier_code'=>'ghn','scheduled_delivery_date'=>now()->addDay()->toDateString(),'vn_warehouse_id'=>$warehouse->id];
        $service=app(ShippingTaskService::class);
        $before=ShippingTask::count();
        User::whereKey($user->id)->update(['status'=>'inactive']);
        try{$service->create($input);$this->fail('Inactive actor created task');}
        catch(HttpException $error){$this->assertSame(403,$error->getStatusCode());}
        User::whereKey($user->id)->update(['status'=>'active']);
        $this->attachPreviewDelivery($user,$warehouse,$order,$package,35000);
        $other=VnWarehouse::create(['code'=>'OTHER-'.uniqid(),'name'=>'Other QA','address'=>'QA']);
        try{$service->create(array_replace($input,['vn_warehouse_id'=>$other->id,'ghn_service_id'=>200]));$this->fail('Forged warehouse accepted');}
        catch(HttpException $error){$this->assertStringContainsString('không khớp',$error->getMessage());}
        $this->assertSame($before,ShippingTask::count());
        Http::assertNothingSent();
    }

    public function test_dispatch_draft_creation_and_confirmation_do_not_accept_another_authenticated_actor(): void
    {
        $this->assertApprovedMysqlTestConnection();
        [$user]=$this->shippingFixture();
        [$other]=$this->shippingFixture();
        Auth::login($user);
        $drafts=app(\App\Services\Shipping\ShippingDispatchDraft::class);
        try{$drafts->issue(['delivery_staff_id'=>$other->id],$other->id);$this->fail('Spoofed draft actor accepted');}
        catch(HttpException $error){$this->assertSame(403,$error->getStatusCode());}
        try{$drafts->finish('not-read',$other->id,app(ShippingTaskService::class));$this->fail('Spoofed confirmation actor accepted');}
        catch(HttpException $error){$this->assertSame(403,$error->getStatusCode());}
        Auth::logout();
        try{$drafts->issue([],$user->id);$this->fail('Expired actor accepted');}
        catch(HttpException $error){$this->assertSame(401,$error->getStatusCode());}
        Http::assertNothingSent();
    }

    public function test_paid_order_is_removed_from_queue_and_generates_task_and_slip_atomically(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        $service = app(ShippingTaskService::class);

        $before = $service->queueOptions([(string) $order->id]);
        $this->assertCount(1, $before);
        $this->assertSame(1, $before[0]['package_count']);

        $task = $service->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
            'service_type' => 'standard',
            'delivery_method' => 'door_delivery',
            'estimated_shipping_fee' => 35000,
            'cod_amount' => 0,
        ]);

        $this->assertMatchesRegularExpression('/^NVX-\d{8}-\d{4,}$/', $task->task_code);
        $this->assertMatchesRegularExpression('/^PXH-\d{8}-\d{4,}$/', $task->exportSlip->export_code);
        $this->assertSame(1, $task->taskOrders->count());
        $this->assertSame(35000.0, (float) $task->estimated_shipping_fee);
        $this->assertSame(0.0, (float) $task->cod_amount);
        $this->assertDatabaseHas('shipping_task_orders', [
            'shipping_task_id' => $task->id,
            'order_id' => $order->id,
            'package_count' => 1,
        ]);
        $this->assertDatabaseHas('export_items', [
            'export_id' => $task->exportSlip->id,
            'vn_package_id' => $package->id,
        ]);
        $this->assertSame('export_task_created', $package->fresh()->delivery_status);
        $this->assertSame([], $service->queueOptions([(string) $order->id]));
    }

    public function test_same_paid_package_cannot_be_assigned_twice(): void
    {
        [$user, $warehouse, $order] = $this->shippingFixture();
        Auth::login($user);
        $service = app(ShippingTaskService::class);
        $taskCount = ShippingTask::query()->count();
        $slipCount = ExportSlip::query()->count();
        $itemCount = ExportItem::query()->count();
        $input = [
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
        ];

        $service->create($input);

        try {
            $service->create($input);
            $this->fail('Expected the second task creation to be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertSame($taskCount + 1, ShippingTask::query()->count());
        $this->assertSame($slipCount + 1, ExportSlip::query()->count());
        $this->assertSame($itemCount + 1, ExportItem::query()->count());
    }

    public function test_shipping_queue_serializes_payment_date_through_graphql(): void
    {
        [$user, , $order] = $this->shippingFixture();
        Sanctum::actingAs($user, ['*'], 'api');

        $response = $this->postJson('/graphql', [
            'query' => <<<'GRAPHQL'
                query ShippingQueueSerialization {
                  shippingQueueOrders(page: 1, first: 10) {
                    data { id payment_date settled_value }
                  }
                }
                GRAPHQL,
        ]);

        $response->assertOk()->assertJsonMissingPath('errors');
        $row = collect($response->json('data.shippingQueueOrders.data'))
            ->firstWhere('id', (string) $order->id);

        $this->assertNotNull($row);
        $this->assertIsString($row['payment_date']);
        $this->assertStringStartsWith(now()->format('Y-m-d'), $row['payment_date']);
        $this->assertSame(320000.0, (float) $row['settled_value']);
    }

    public function test_shipping_queue_uses_paid_voucher_gross_value_once_for_multiple_packages(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $packages = collect([$package]);
        foreach (range(2, 3) as $index) {
            $copy = $package->replicate();
            $copy->tracking_number_snapshot = $package->tracking_number_snapshot.'-'.$index;
            $copy->save();
            $packages->push($copy);
        }
        $this->attachVoucher($user, $warehouse, $order, $packages, 11819660, 551628, 11268032);
        Auth::login($user);

        $rows = app(ShippingTaskService::class)->queueOptions([(string) $order->id]);

        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]['package_count']);
        $this->assertSame(11819660.0, $rows[0]['settled_value']);
    }

    public function test_shipping_queue_returns_one_row_and_full_settled_value_for_one_order(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $this->attachVoucher($user, $warehouse, $order, collect([$package]), 11819660, 551628, 11268032);
        Auth::login($user);

        $rows = app(ShippingTaskService::class)->queueOptions([(string) $order->id]);

        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['package_count']);
        $this->assertSame(11819660.0, $rows[0]['settled_value']);
    }

    public function test_shipping_queue_returns_two_rows_for_two_selected_orders(): void
    {
        [$user, , $firstOrder] = $this->shippingFixture();
        [, , $secondOrder] = $this->shippingFixture();
        Auth::login($user);

        $rows = app(ShippingTaskService::class)->queueOptions([
            (string) $firstOrder->id,
            (string) $secondOrder->id,
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame(2, collect($rows)->sum('package_count'));
    }

    public function test_ghn_preview_matches_collected_fee_and_confirmation_creates_no_shipment(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        [$voucher, $request] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1031620);
        $this->mockGhnPreview(1031620);
        Auth::login($user);
        $service = app(ShippingTaskService::class);

        $preview = $service->ghnPreview(['order_ids' => [(string) $order->id]]);

        $this->assertSame('matched', $preview['fee_status']);
        $this->assertSame(0.0, $preview['fee_difference']);
        $this->assertSame(11819660.0, $preview['settled_value']);
        $shipmentCount = Shipment::query()->count();
        $task = $service->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDays(3)->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
            'service_type' => 'standard',
            'ghn_service_id' => 200,
            'ghn_service_type_id' => 2,
            'estimated_shipping_fee' => $preview['current_fee'],
            'cod_amount' => 0,
        ]);

        $this->assertNotNull($task->id);
        $this->assertSame($task->id, $request->fresh()->shipping_task_id);
        $this->assertSame(DeliveryRequest::STATUS_PROCESSING, $request->fresh()->status);
        $this->assertSame($shipmentCount, Shipment::query()->count());
        $this->assertSame(1031620.0, (float) $voucher->fresh()->items()->where('item_type', 'domestic_shipping')->sum('amount'));
    }

    public function test_ghn_preview_uses_order_goods_value_instead_of_paid_voucher_subtotal(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $order->update(['product_total_vnd' => 788040]);
        [$voucher] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1014119);
        $voucher->update(['subtotal' => 11802159]);
        $this->mockGhnPreview(1014119, 788040);
        Auth::login($user);

        $preview = app(ShippingTaskService::class)->ghnPreview(['order_ids' => [(string) $order->id]]);

        $this->assertSame(11802159.0, $preview['settled_value']);
        $this->assertSame(1014119.0, $preview['current_fee']);
        $this->assertSame(0.0, $preview['fee_difference']);
        $this->assertSame('matched', $preview['fee_status']);
    }

    public function test_task_detail_uses_paid_voucher_breakdown_and_delivery_snapshot_without_double_counting_ghn(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $order->update(['product_total_vnd' => 788040]);
        [$voucher] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1014119);
        PaymentVoucherItem::query()->create([
            'payment_voucher_id' => $voucher->id,
            'item_type' => 'order_amount',
            'description' => 'Giá trị hàng hóa',
            'quantity' => 1,
            'unit_price' => 788040,
            'amount' => 788040,
        ]);
        PaymentVoucherItem::query()->create([
            'payment_voucher_id' => $voucher->id,
            'item_type' => 'weight_fee',
            'description' => 'Cước Trung Quốc → Việt Nam',
            'quantity' => 1,
            'unit_price' => 10000000,
            'amount' => 10000000,
        ]);
        $voucher->update(['subtotal' => 11802159, 'paid_amount' => $voucher->total_amount]);
        PaymentTransaction::query()->create([
            'transaction_code' => 'GD-'.uniqid(),
            'payment_voucher_id' => $voucher->id,
            'amount' => $voucher->total_amount,
            'payment_method' => 'bank_transfer',
            'received_at' => now(),
            'confirmed_by' => $user->id,
            'status' => PaymentTransaction::STATUS_CONFIRMED,
        ]);
        Auth::login($user);

        $task = app(ShippingTaskService::class)->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDays(3)->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
            'service_type' => 'Hàng nhẹ',
            'delivery_method' => 'door_delivery',
            'estimated_shipping_fee' => 1014119,
            'cod_amount' => 0,
        ]);
        $detail = app(ShippingTaskService::class)->task($task->id);

        $this->assertSame(788040.0, $detail['financials']['product_total']);
        $this->assertSame(10000000.0, $detail['financials']['weight_shipping_total']);
        $this->assertSame(1014119.0, $detail['financials']['domestic_shipping_total']);
        $this->assertSame(0.0, $detail['financials']['surcharge_total']);
        $this->assertSame(11802159.0, $detail['financials']['settled_total']);
        $this->assertSame(0.0, $detail['financials']['remaining_amount']);
        $this->assertSame('paid', $detail['financials']['status']);
        $this->assertSame(11802159.0, $detail['orders'][0]['settled_total']);
        $this->assertSame(1014119.0, $detail['ghn']['collected_fee']);
        $this->assertSame(1014119.0, $detail['ghn']['current_fee']);
        $this->assertSame(0.0, $detail['ghn']['fee_difference']);
        $this->assertSame('+84987654321', $detail['delivery_address']['receiver_phone']);
        $this->assertSame('1A0607', $detail['delivery_address']['ward_code']);
        $this->assertFalse($detail['shipment']['exists']);

        $slipDetail = app(ShippingTaskService::class)->slip($task->exportSlip->id);
        $this->assertSame(788040.0, $slipDetail['financials']['product_total']);
        $this->assertSame(10000000.0, $slipDetail['financials']['weight_shipping_total']);
        $this->assertSame(1014119.0, $slipDetail['financials']['domestic_shipping_total']);
        $this->assertSame(0.0, $slipDetail['financials']['surcharge_total']);
        $this->assertSame(11802159.0, $slipDetail['financials']['settled_total']);
        $this->assertSame(0.0, $slipDetail['financials']['remaining_amount']);
        $this->assertSame('paid', $slipDetail['financials']['status']);
        $this->assertSame([$voucher->voucher_code], $slipDetail['payment']['voucher_codes']);
        $this->assertSame('+84987654321', $slipDetail['delivery_address']['receiver_phone']);
        $this->assertSame('1A0607', $slipDetail['delivery_address']['ward_code']);
        $this->assertSame(1014119.0, $slipDetail['ghn']['collected_fee']);
        $this->assertSame(1014119.0, $slipDetail['ghn']['current_fee']);
        $this->assertFalse($slipDetail['shipment']['exists']);

        Sanctum::actingAs($user, ['*'], 'api');
        $response = $this->postJson('/graphql', [
            'query' => <<<'GRAPHQL'
                query ShippingTaskDetail($id: ID!) {
                  shippingTask(id: $id) {
                    financials { product_total weight_shipping_total domestic_shipping_total surcharge_total settled_total remaining_amount status }
                    delivery_address { receiver_name receiver_phone district_code ward_code full_address }
                    ghn { mode service_name collected_fee current_fee fee_difference fee_status }
                    shipment { exists carrier_order_id tracking_number status }
                    orders { id settled_total }
                  }
                }
                GRAPHQL,
            'variables' => ['id' => (string) $task->id],
        ]);
        $response->assertOk()
            ->assertJsonPath('data.shippingTask.financials.settled_total', 11802159)
            ->assertJsonPath('data.shippingTask.orders.0.settled_total', 11802159)
            ->assertJsonPath('data.shippingTask.ghn.fee_difference', 0)
            ->assertJsonPath('data.shippingTask.shipment.exists', false);

        $slipResponse = $this->postJson('/graphql', [
            'query' => <<<'GRAPHQL'
                query ExportSlipDetail($id: ID!) {
                  exportSlip(id: $id) {
                    payment { voucher_codes settled_total remaining_amount }
                    financials { product_total weight_shipping_total domestic_shipping_total surcharge_total settled_total remaining_amount status }
                    delivery_address { receiver_name receiver_phone district_code ward_code full_address }
                    ghn { mode service_id service_name collected_fee current_fee fee_difference fee_status }
                    shipment { exists carrier_order_id tracking_number status }
                  }
                }
                GRAPHQL,
            'variables' => ['id' => (string) $task->exportSlip->id],
        ]);
        $slipResponse->assertOk()
            ->assertJsonPath('data.exportSlip.financials.settled_total', 11802159)
            ->assertJsonPath('data.exportSlip.delivery_address.ward_code', '1A0607')
            ->assertJsonPath('data.exportSlip.ghn.fee_difference', 0)
            ->assertJsonPath('data.exportSlip.shipment.exists', false);

        $task->update(['estimated_shipping_fee' => 1020000]);
        $changedFeeDetail = app(ShippingTaskService::class)->task($task->id);
        $this->assertSame(11802159.0, $changedFeeDetail['financials']['settled_total']);
        $this->assertSame(5881.0, $changedFeeDetail['ghn']['fee_difference']);
        $changedSlipDetail = app(ShippingTaskService::class)->slip($task->exportSlip->id);
        $this->assertSame(11802159.0, $changedSlipDetail['financials']['settled_total']);
        $this->assertSame(5881.0, $changedSlipDetail['ghn']['fee_difference']);
    }

    public function test_ghn_preview_warns_when_current_fee_increases_without_changing_voucher(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        [$voucher] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1031620);
        $this->mockGhnPreview(1050000);
        Auth::login($user);

        $preview = app(ShippingTaskService::class)->ghnPreview(['order_ids' => [(string) $order->id]]);

        $this->assertSame('increased', $preview['fee_status']);
        $this->assertSame(18380.0, $preview['fee_difference']);
        $this->assertSame(1031620.0, (float) $voucher->fresh()->items()->where('item_type', 'domestic_shipping')->sum('amount'));
    }

    public function test_ghn_preview_is_available_through_shipping_graphql(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1031620);
        $this->mockGhnPreview(1031620);
        Sanctum::actingAs($user, ['*'], 'api');

        $response = $this->postJson('/graphql', [
            'query' => <<<'GRAPHQL'
                query ShippingTaskGhnPreview($input: ShippingTaskGhnPreviewInput!) {
                  shippingTaskGhnPreview(input: $input) {
                    mode validation_status service_id service_name collected_fee current_fee
                    fee_difference fee_status cod_amount estimated_delivery_at
                    warehouse { id name }
                    address { receiver_name district_code ward_code }
                  }
                }
                GRAPHQL,
            'variables' => ['input' => ['order_ids' => [(string) $order->id]]],
        ]);

        $response->assertOk()->assertJsonMissingPath('errors');
        $response->assertJsonPath('data.shippingTaskGhnPreview.mode', 'preview');
        $response->assertJsonPath('data.shippingTaskGhnPreview.fee_status', 'matched');
        $response->assertJsonPath('data.shippingTaskGhnPreview.address.ward_code', '1A0607');
    }

    public function test_ghn_preview_rejects_legacy_package_without_receipt_even_with_a_voucher_warehouse(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1031620);
        $package->update(['vn_batch_receipt_id' => null, 'cn_batch_id' => null]);

        $ghn = Mockery::mock(GhnService::class);
        $ghn->shouldNotReceive('preview');
        $this->app->instance(GhnService::class, $ghn);
        Auth::login($user);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Chưa xác định kho xuất từ phiếu nhập Việt Nam');
        app(ShippingTaskService::class)->ghnPreview(['order_ids' => [(string) $order->id]]);
    }

    public function test_ghn_preview_rejects_delivery_address_without_ward_code_before_calling_ghn(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        [, $request] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 1031620);
        $request->address()->update(['ward_code' => null]);
        $ghn = Mockery::mock(GhnService::class);
        $ghn->shouldNotReceive('preview');
        $this->app->instance(GhnService::class, $ghn);
        Sanctum::actingAs($user, ['*'], 'api');

        $response = $this->postJson('/graphql', [
            'query' => 'query InvalidAddress($input: ShippingTaskGhnPreviewInput!) { shippingTaskGhnPreview(input: $input) { mode } }',
            'variables' => ['input' => ['order_ids' => [(string) $order->id]]],
        ]);

        $response->assertOk();
        $response->assertJsonPath('errors.0.message', 'Địa chỉ giao hàng chưa có mã GHN hợp lệ.');
    }

    public function test_shipping_queue_uses_full_value_when_voucher_has_no_deposit(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $this->attachVoucher($user, $warehouse, $order, collect([$package]), 5000000, 0, 5000000);
        Auth::login($user);

        $rows = app(ShippingTaskService::class)->queueOptions([(string) $order->id]);

        $this->assertSame(5000000.0, $rows[0]['settled_value']);
    }

    public function test_shipping_queue_excludes_voucher_with_remaining_debt(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        $voucher = $this->attachVoucher($user, $warehouse, $order, collect([$package]), 5000000, 0, 4000000);
        $voucher->update([
            'status' => PaymentVoucher::STATUS_PARTIAL_PAID,
            'remaining_amount' => 1000000,
        ]);
        Auth::login($user);

        $this->assertSame([], app(ShippingTaskService::class)->queueOptions([(string) $order->id]));
    }

    public function test_task_list_supports_real_stats_search_and_filters(): void
    {
        [$user, $warehouse, $order] = $this->shippingFixture();
        Auth::login($user);
        $service = app(ShippingTaskService::class);
        $task = $service->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
        ]);

        $result = $service->tasks([
            'search' => $task->task_code,
            'status' => ShippingTask::STATUS_CREATED,
            'carrier_code' => 'ghn',
            'delivery_staff_id' => (string) $user->id,
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'sort_field' => 'task_code',
            'sort_direction' => 'asc',
        ], 1, 10);

        $this->assertSame(1, $result['paginatorInfo']['total']);
        $this->assertSame($task->task_code, $result['data'][0]['task_code']);
        $this->assertSame($user->phone, $result['data'][0]['delivery_staff_phone']);
        $this->assertGreaterThanOrEqual(1, $result['stats']['total_tasks']);
    }

    public function test_task_status_transition_updates_slip_and_package(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        [, $request] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 38500);
        $service = app(ShippingTaskService::class);
        $task = $service->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
        ]);

        $this->assertSame('awaiting_handover', $service->task($task->id)['dispatch_phase']);
        $this->assertContains((string) $task->id, array_column($service->tasks(['status' => 'awaiting_handover'], 1, 100)['data'], 'id'));
        try {
            $service->updateStatus($task->id, 'in_transit');
            $this->fail('Expected a physical handover confirmation.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $this->assertSame('handed_over', $service->updateStatus($task->id, 'in_transit', warehouseConfirmed: true)['dispatch_phase']);
        try {
            $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
            $this->fail('Handed over tasks must stay reserved.');
        } catch (HttpException $error) {
            $this->assertNotNull($package->fresh()->exportItem);
        }
        $this->assertSame('in_transit', $service->updateStatus($task->id, 'start_delivery')['dispatch_phase']);
        $this->assertSame('completed', $service->updateStatus($task->id, 'completed')['status']);
        $this->assertSame('delivered', $task->exportSlip->fresh()->status);
        $this->assertSame('delivered', $package->fresh()->delivery_status);
        $request->address()->update(['receiver_name' => 'Cập nhật sau giao hàng']);
        $this->assertSame('Nguyễn Minh Anh', $service->task($task->id)['delivery_address']['receiver_name']);
    }

    public function test_prepaid_cancellation_can_be_repeated_and_keeps_every_export_in_history(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        [$voucher, $request] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 38500);
        $originalVoucher = $voucher->fresh()->getRawOriginal();
        $service = app(ShippingTaskService::class);
        $input = $this->redispatchInput($warehouse, $order) + ['delivery_method' => 'door_delivery', 'estimated_shipping_fee' => 38500];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $request->address()->update(['receiver_name' => 'Người nhận lượt '.$attempt]);
            $task = $service->create($input);
            if ($attempt === 2) {
                $service->updateStatus($task->id, 'preparing');
            }
            $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
            $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
            $this->assertSame('ready_for_delivery', $package->fresh()->delivery_status);
            $this->assertDatabaseMissing('export_items', ['vn_package_id' => $package->id]);
            $slip = $service->slip($task->exportSlip->id);
            $detail = $service->task($task->id);
            $this->assertSame('cancelled', $slip['packages'][0]['dispatch_status']);
            $this->assertSame('ready', $detail['dispatch_outcome'][0]['status']);
            $this->assertSame(1, $service->queue(['order_ids' => [$order->id]], 1, 10)['stats']['total_packages']);
            $this->assertNull($request->fresh()->shipping_task_id);
            $this->assertSame('Người nhận lượt '.$attempt, $detail['delivery_address']['receiver_name']);
            $this->assertSame($detail['delivery_address'], $slip['delivery_address']);
            $this->assertSame(38500.0, $detail['ghn']['collected_fee']);
            $this->assertSame(0.0, $detail['ghn']['fee_difference']);
            $this->assertSame($attempt, DB::table('collection_released_exports')->where('vn_package_id', $package->id)->count());
        }
        $history = $service->customerHistory($order);
        $this->assertSame(['Người nhận lượt 3', 'Người nhận lượt 2', 'Người nhận lượt 1'],
            array_column(array_column($history, 'delivery_address'), 'receiver_name'));
        $this->assertSame($originalVoucher, $voucher->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_released_cod_without_approval_is_in_attention_queue_with_reason(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        [$voucher, $request] = $this->attachPreviewDelivery($user, $warehouse, $order, $package, 12000);
        $service = app(ShippingTaskService::class);
        $task = $service->create($this->redispatchInput($warehouse, $order) + ['delivery_method' => 'door_delivery']);
        $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
        // Reproduce the persisted state after a VIP COD reservation is released.
        $voucher->update(['status' => 'waiting_payment', 'paid_amount' => 0]);
        $package->update(['payment_status' => 'unpaid', 'delivery_status' => 'waiting_payment']);
        $request->update(['status' => 'awaiting_payment', 'checkout_selection' => ['collection_method' => 'cod']]);
        DB::table('payment_collection_authorizations')->insert([
            'payment_voucher_id' => $voucher->id, 'customer_id' => $voucher->customer_id,
            'method' => 'cod', 'status' => 'requested', 'requested_vnd' => $voucher->total_amount,
            'approval_expires_at' => now()->subDay(), 'vip_cod_released_at' => now(),
        ]);
        $filter = ['search' => $package->tracking_number_snapshot];
        $waiting = $service->queue($filter, 1, 10);
        $this->assertSame(1, $waiting['stats']['total_packages']);
        $this->assertSame(0, $waiting['stats']['dispatchable_packages']);
        $this->assertFalse($waiting['data'][0]['packages'][0]['can_dispatch']);
        $this->assertSame([], $service->queueOptions([$order->id]));
        $attention = $service->queue($filter + ['dispatch_method' => 'attention'], 1, 10);
        $this->assertSame(1, $attention['stats']['total_packages']);
        $outcome = $service->cancellationOutcome($task->id)[0];
        $this->assertSame('blocked', $outcome['status']);
        $this->assertStringContainsString('Cần xét duyệt lại COD', $outcome['reason']);
        $this->assertSame($outcome['reason'], $attention['data'][0]['packages'][0]['dispatch_reason']);
        $this->assertDatabaseHas('payment_collection_authorizations', [
            'payment_voucher_id' => $voucher->id, 'status' => 'requested', 'approved_vnd' => null, 'shipping_task_id' => null,
        ]);
        $this->assertDatabaseMissing('export_items', ['vn_package_id' => $package->id]);
        Http::assertNothingSent();
    }

    public function test_legacy_cancelled_reservation_requires_evidence_that_the_package_remained_in_stock(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        $service = app(ShippingTaskService::class);
        $task = $service->create($this->redispatchInput($warehouse, $order));
        $task->update(['status' => 'cancelled']);
        $package->update(['delivery_status' => 'export_cancelled']);
        $audit = AuditLog::query()->where('entity_type', 'ShippingTask')->where('entity_id', $task->id)->firstOrFail();
        $audit->update(['after_data' => $audit->after_data + ['ghn_label' => [
            'snapshot' => true, 'shop_id' => 242498, 'order_code' => 'QA411-LEGACY', 'client_order_code' => 'QA411-CHECK', 'cod_vnd' => 0,
        ]]]);
        config([
            'services.ghn.mode' => 'test', 'services.ghn.staging_task_label_enabled' => true, 'services.ghn.staging_credentials_confirmed' => true,
            'services.ghn.test_base_url' => GhnClient::STAGING_URL, 'services.ghn.shop_id' => 242498, 'services.ghn.token' => 'qa-fixture',
        ]);
        $status = 'ready_to_pick';
        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$status) {
            $data = str_ends_with($request->url(), '/soc?order_code=QA411-LEGACY')
                ? ['order_code' => 'QA411-LEGACY', 'detail' => ['total' => 0]]
                : ['order_code' => 'QA411-LEGACY', 'client_order_code' => $status === 'cancel' ? '' : 'QA411-CHECK', 'shop_id' => 242498,
                    'cod_amount' => 0, 'payment_type_id' => 1, 'status' => $status];

            return Http::response(['code' => 200, 'data' => $data]);
        });
        foreach ([false => 422, true => 409] as $confirmed => $expected) {
            try {
                $service->updateStatus($task->id, 'cancelled', null, (bool) $confirmed, 'created_by_mistake');
                $this->fail('Thiếu xác nhận kho hoặc hãng vận chuyển vẫn phải giữ liên kết.');
            } catch (HttpException $exception) {
                $this->assertSame($expected, $exception->getStatusCode());
            }
            $this->assertDatabaseHas('export_items', ['export_id' => $task->exportSlip->id, 'vn_package_id' => $package->id]);
        }
        $status = 'cancel';
        $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertSame('ready_for_delivery', $package->fresh()->delivery_status);
        $this->assertDatabaseHas('collection_released_exports', ['export_id' => $task->exportSlip->id, 'vn_package_id' => $package->id]);
    }

    public function test_cancellation_graphql_requires_reason_and_stock_confirmation_without_warehouse_evidence(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Sanctum::actingAs($user, ['*'], 'api');
        $service = app(ShippingTaskService::class);
        $task = $service->create($this->redispatchInput($warehouse, $order));
        $query = 'mutation($id: ID!, $reason: String, $confirmed: Boolean, $note: String) {
            updateShippingTaskStatus(id: $id, status: "cancelled", reason: $reason, warehouse_confirmed: $confirmed, note: $note) { status }
        }';
        $call = fn (array $vars) => $this->postJson('/graphql', [
            'query' => $query, 'variables' => ['id' => (string) $task->id] + $vars,
        ])->assertOk();
        foreach ([['confirmed' => true], ['reason' => 'change_carrier'], ['reason' => 'other', 'confirmed' => true, 'note' => '  ']] as $invalid) {
            $this->assertNotEmpty($call($invalid)->json('errors'));
            $this->assertDatabaseHas('export_items', ['export_id' => $task->exportSlip->id, 'vn_package_id' => $package->id]);
        }
        $call(['confirmed' => true, 'reason' => 'change_carrier'])->assertJsonPath('data.updateShippingTaskStatus.status', 'cancelled');
        $history = collect($service->slip($task->exportSlip->id)['history'])->firstWhere('action', 'update_shipping_task_status');
        $this->assertSame('change_carrier', $history['reason']);
        $this->assertSame($user->name, $history['actor_name']);
        $this->assertNotNull($history['created_at']);
        $this->assertNull($history['evidence']);
        $this->assertNull($history['note']);
        $this->assertNotSame($task->id, $service->create($this->redispatchInput($warehouse, $order))->id);
    }

    #[DataProvider('ghnCancellationOutcomes')]
    public function test_task_cancellation_waits_for_confirmed_ghn_result(string $scenario, bool $released, int $cancelCalls): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        $voucher = $this->attachVoucher($user, $warehouse, $order, collect([$package]), 100000, 20000, 80000);
        $financial = $voucher->fresh()->getRawOriginal();
        $service = app(ShippingTaskService::class);
        $input = $this->redispatchInput($warehouse, $order);
        $task = $service->create($input);
        $audit = AuditLog::query()->where('entity_type', 'ShippingTask')->where('entity_id', $task->id)->firstOrFail();
        $audit->update(['after_data' => $audit->after_data + ['ghn_label' => [
            'snapshot' => true, 'shop_id' => 242498, 'order_code' => 'QA411-ACTIVE', 'client_order_code' => 'QA411-REF', 'cod_vnd' => 0,
        ]]]);
        config([
            'services.ghn.mode' => 'test', 'services.ghn.staging_task_label_enabled' => true, 'services.ghn.staging_credentials_confirmed' => true,
            'services.ghn.test_base_url' => GhnClient::STAGING_URL, 'services.ghn.shop_id' => 242498, 'services.ghn.token' => 'qa-fixture',
        ]);
        $carrier = $scenario === 'handed_over' ? 'picked' : 'ready_to_pick';
        $sent = 0;
        Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$carrier, &$sent, $scenario) {
            if ($request->method() === 'POST') {
                $this->assertStringEndsWith('/v2/switch-status/cancel', $request->url());
                $this->assertSame(['QA411-ACTIVE'], $request['order_codes']);
                $sent++;
                if (in_array($scenario, ['success', 'timeout_confirmed', 'wrong_client_reference'], true)) {
                    $carrier = 'cancel';
                }
                if (str_starts_with($scenario, 'timeout')) {
                    return (Http::failedConnection())($request);
                }

                return Http::response(['code' => 200, 'data' => [['order_code' => 'QA411-ACTIVE',
                    'result' => in_array($scenario, ['success', 'wrong_client_reference'], true)]]]);
            }

            $reference = $carrier === 'cancel' ? ($scenario === 'wrong_client_reference' ? 'OTHER-TASK' : '') : 'QA411-REF';
            return Http::response(['code' => 200, 'data' => [
                'order_code' => 'QA411-ACTIVE', 'client_order_code' => $reference, 'shop_id' => 242498,
                'cod_amount' => 0, 'payment_type_id' => 1, 'status' => $carrier,
            ]]);
        });
        try {
            $result = $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
            $this->assertTrue($released);
            $this->assertSame('cancelled', $result['status']);
            $service->updateStatus($task->id, 'cancelled', null, true, 'created_by_mistake');
            $newTask = $service->create($input);
            $this->assertNotSame($task->id, $newTask->id);
            $this->assertSame($newTask->exportSlip->id, $package->fresh()->exportItem->export_id);
        } catch (HttpException $exception) {
            $this->assertFalse($released, $exception->getMessage());
            $this->assertSame('created', $task->fresh()->status);
            $this->assertSame($task->exportSlip->id, $package->fresh()->exportItem->export_id);
        }
        $this->assertSame($cancelCalls, $sent);
        $this->assertSame($financial, $voucher->fresh()->getRawOriginal());
    }

    public static function ghnCancellationOutcomes(): array
    {
        return [
            'confirmed' => ['success', true, 1],
            'refused' => ['refused', false, 1],
            'timeout with remote confirmation' => ['timeout_confirmed', true, 1],
            'timeout still unresolved' => ['timeout_unknown', false, 1],
            'already handed over' => ['handed_over', false, 0],
            'different order reference after cancel' => ['wrong_client_reference', false, 1],
        ];
    }

    public function test_mixed_delivery_retries_in_place_and_reexports_only_the_checked_return(): void
    {
        [$user, $warehouse, $order, $delivered] = $this->shippingFixture();
        $user->role->update(['permissions' => [...$user->role->permissions, 'payment_collection.report_delivery', 'payment_collection.receive_return']]);
        $returned = $delivered->replicate();
        $returned->tracking_number_snapshot .= '-RETURN';
        $returned->save();
        Auth::login($user);
        $voucher = $this->attachVoucher($user, $warehouse, $order, collect([$delivered, $returned]), 100000, 20000, 80000);
        $voucherSnapshot = $voucher->fresh()->getRawOriginal();
        $transaction = PaymentTransaction::query()->create([
            'payment_voucher_id' => $voucher->id, 'transaction_code' => 'QA411-'.uniqid(), 'amount' => 80000,
            'payment_method' => 'bank_transfer', 'status' => PaymentTransaction::STATUS_CONFIRMED, 'received_at' => now(),
        ]);
        $invoice = Invoice::query()->create([
            'payment_voucher_id' => $voucher->id, 'customer_id' => $order->customer_id, 'invoice_code' => 'QA411-'.uniqid(),
            'total_amount' => 80000, 'paid_amount' => 80000, 'status' => Invoice::STATUS_ISSUED,
        ]);
        $invoiceSnapshot = $invoice->fresh()->getRawOriginal();
        $transactionSnapshot = $transaction->fresh()->getRawOriginal();
        $request = DeliveryRequest::query()->create([
            'customer_id' => $order->customer_id, 'order_id' => $order->id, 'payment_voucher_id' => $voucher->id,
            'delivery_method' => DeliveryRequest::METHOD_DELIVERY, 'status' => DeliveryRequest::STATUS_READY_TO_SHIP,
        ]);
        $request->address()->create(['receiver_name' => 'Người nhận ban đầu', 'receiver_phone' => '0900000000',
            'address_line' => 'Địa chỉ QA', 'full_address' => 'Địa chỉ QA']);
        $shipment = Shipment::query()->create(['delivery_request_id' => $request->id, 'carrier_code' => 'ghn', 'status' => 'pending']);
        $taskService = app(ShippingTaskService::class);
        $input = $this->redispatchInput($warehouse, $order);
        $task = $taskService->create($input);
        $user->refresh();
        Sanctum::actingAs($user, ['*'], 'api');
        $taskService->updateStatus($task->id, 'preparing');
        $taskService->updateStatus($task->id, 'in_transit', warehouseConfirmed: true);
        $update = fn ($action, $package, $evidence = '', $inspected = false) => $taskService->updatePackages($task->id, $action, [$package->id], $evidence, $inspected);
        $update('failure', $returned, 'Khách vắng mặt');
        $update('retry', $returned);
        $this->assertSame($task->exportSlip->id, $returned->fresh()->exportItem->export_id);
        $this->assertSame('in_transit', $shipment->fresh()->status);
        $update('failure', $returned, 'Không liên hệ được');
        $update('delivered', $delivered);
        $this->assertSame('delivery_failed', $task->fresh()->status);
        foreach ([fn () => $taskService->create($input), fn () => $taskService->updateStatus($task->id, 'cancelled'),
            fn () => $update('receive_return', $returned)] as $invalid) {
            try {
                $invalid();
                $this->fail('Kiện chưa có xác nhận kho vẫn phải giữ liên kết xuất.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Validation\ValidationException) {
                $this->assertNotNull($returned->fresh()->exportItem);
            }
        }
        $response = $this->postJson('/graphql', [
            'query' => 'mutation($id: ID!, $pkg: ID!) { updateShippingTaskPackages(id: $id, action: "receive_return", package_ids: [$pkg], evidence: "Kho đã nhận, kiểm tra đạt", inspection_passed: true) { status } }',
            'variables' => ['id' => (string) $task->id, 'pkg' => (string) $returned->id],
        ])->assertOk()->assertJsonPath('data.updateShippingTaskPackages.status', 'partially_delivered');
        $this->assertArrayNotHasKey('errors', $response->json());
        $update('receive_return', $returned, 'Gửi lại cùng xác nhận', true);
        $request->address()->update(['receiver_name' => 'Người nhận hàng hoàn']);
        $new = $taskService->create($input);
        $this->assertSame('Người nhận ban đầu', $taskService->task($task->id)['delivery_address']['receiver_name']);
        $this->assertSame('Người nhận hàng hoàn', $taskService->task($new->id)['delivery_address']['receiver_name']);
        $this->assertSame(['Người nhận ban đầu', 'Người nhận ban đầu'], collect($taskService->customerHistory($order))
            ->where('task_code', $task->task_code)->pluck('delivery_address.receiver_name')->values()->all());
        $this->assertSame([$returned->id], $new->exportSlip->items->pluck('vn_package_id')->all());
        $this->assertSame('partially_delivered', $shipment->fresh()->status);
        $this->assertSame('processing', $request->fresh()->status);
        $this->assertSame($voucherSnapshot, $voucher->fresh()->getRawOriginal());
        $this->assertSame([$invoiceSnapshot], Invoice::query()->where('payment_voucher_id', $voucher->id)->get()->map->getRawOriginal()->all());
        $this->assertSame([$transactionSnapshot], PaymentTransaction::query()->where('payment_voucher_id', $voucher->id)->get()->map->getRawOriginal()->all());
        $this->assertDatabaseHas('exports', ['id' => $new->exportSlip->id, 'invoice_id' => $invoice->id]);
        $this->assertSame(['delivered', 'return_received'], collect($taskService->slip($task->exportSlip->id)['packages'])->pluck('dispatch_status')->all());
    }

    private function redispatchInput(VnWarehouse $warehouse, Order $order): array
    {
        return [
            'order_ids' => [$order->id], 'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(), 'vn_warehouse_id' => $warehouse->id,
        ];
    }

    public function test_export_slip_list_supports_stats_search_filters_and_task_status(): void
    {
        [$user, $warehouse, $order] = $this->shippingFixture();
        Auth::login($user);
        $service = app(ShippingTaskService::class);
        $task = $service->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
        ]);
        $service->updateStatus($task->id, ShippingTask::STATUS_PREPARING);

        $result = $service->slips([
            'search' => $task->exportSlip->export_code,
            'status' => ShippingTask::STATUS_PREPARING,
            'carrier_code' => 'ghn',
            'delivery_staff_id' => (string) $user->id,
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'sort_direction' => 'asc',
        ], 1, 10);

        $this->assertSame(1, $result['paginatorInfo']['total']);
        $this->assertSame($task->exportSlip->export_code, $result['data'][0]['export_code']);
        $this->assertSame(ShippingTask::STATUS_PREPARING, $result['data'][0]['status']);
        $this->assertSame($user->phone, $result['data'][0]['delivery_staff_phone']);
        $this->assertGreaterThanOrEqual(1, $result['stats']['total_slips']);
        $this->assertGreaterThanOrEqual(1, $result['stats']['total_packages']);
        $this->assertGreaterThanOrEqual(5, $result['stats']['total_weight']);
        $this->assertGreaterThanOrEqual(320000, $result['stats']['total_value']);
    }

    public function test_export_slip_detail_uses_real_package_payment_and_audit_data(): void
    {
        [$user, $warehouse, $order, $package] = $this->shippingFixture();
        Auth::login($user);
        $voucher = PaymentVoucher::query()->create([
            'voucher_code' => 'PT-'.uniqid(),
            'customer_id' => $order->customer_id,
            'vn_warehouse_id' => $warehouse->id,
            'created_by' => $user->id,
            'payment_method_expected' => 'bank_transfer',
            'status' => PaymentVoucher::STATUS_PAID,
            'subtotal' => 40000,
            'total_amount' => 40000,
            'paid_amount' => 40000,
            'remaining_amount' => 0,
        ]);
        $package->update(['payment_voucher_id' => $voucher->id]);
        PaymentVoucherPackage::query()->create([
            'payment_voucher_id' => $voucher->id,
            'vn_package_id' => $package->id,
            'order_id' => $order->id,
            'actual_weight' => 5,
            'chargeable_weight' => 5,
            'unit_price' => 35000,
            'price_type' => 'fixed',
        ]);
        PaymentVoucherItem::query()->create([
            'payment_voucher_id' => $voucher->id,
            'item_type' => 'weight_fee',
            'description' => 'Phí vận chuyển TQ → VN',
            'quantity' => 1,
            'unit_price' => 35000,
            'amount' => 35000,
        ]);
        PaymentVoucherItem::query()->create([
            'payment_voucher_id' => $voucher->id,
            'item_type' => 'domestic_shipping',
            'description' => 'Phí giao hàng nội địa Việt Nam',
            'quantity' => 1,
            'unit_price' => 5000,
            'amount' => 5000,
        ]);
        PaymentTransaction::query()->create([
            'transaction_code' => 'GD-'.uniqid(),
            'payment_voucher_id' => $voucher->id,
            'amount' => 40000,
            'payment_method' => 'bank_transfer',
            'bank_name' => 'Ngân hàng kiểm thử',
            'bank_transaction_code' => 'BANK-'.uniqid(),
            'received_at' => now()->subMinute(),
            'confirmed_by' => $user->id,
            'status' => PaymentTransaction::STATUS_CONFIRMED,
        ]);
        $service = app(ShippingTaskService::class);
        $task = $service->create([
            'order_ids' => [(string) $order->id],
            'delivery_staff_id' => (string) $user->id,
            'carrier_code' => 'ghn',
            'scheduled_delivery_date' => now()->addDay()->toDateString(),
            'vn_warehouse_id' => (string) $warehouse->id,
        ]);

        $detail = $service->slip($task->exportSlip->id);

        $this->assertSame('paid', $detail['payment']['status']);
        $this->assertSame('bank_transfer', $detail['payment']['payment_method']);
        $this->assertSame('Ngân hàng kiểm thử', $detail['payment']['bank_name']);
        $this->assertSame($user->name, $detail['payment']['confirmed_by']);
        $this->assertSame(40000.0, $detail['payment']['paid_amount']);
        $this->assertSame(0.0, $detail['financials']['product_total']);
        $this->assertSame(35000.0, $detail['financials']['weight_shipping_total']);
        $this->assertSame(5000.0, $detail['financials']['domestic_shipping_total']);
        $this->assertSame(40000.0, $detail['financials']['settled_total']);
        $this->assertSame($order->order_code, $detail['packages'][0]['order_code']);
        $this->assertSame('Khách kiểm thử', $detail['packages'][0]['customer_name']);
        $this->assertContains('create_shipping_task', collect($detail['history'])->pluck('action')->all());

        $package->update(['payment_status' => 'unpaid']);
        $this->assertSame('unpaid', $service->slip($task->exportSlip->id)['payment']['status']);
    }

    private function shippingFixture(?VnWarehouse $existingWarehouse = null): array
    {
        $suffix = uniqid();
        $role = Role::query()->create([
            'name' => 'Shipping test '.$suffix,
            'permissions' => ['exports.read', 'exports.create', 'exports.update', 'exports.cancel'],
        ]);
        $user = User::query()->create([
            'name' => 'Shipping tester',
            'email' => "shipping-{$suffix}@example.test",
            'password' => 'password',
            'role_id' => $role->id,
            'status' => 'active',
        ]);
        $customer = Customer::query()->create([
            'code' => 'KH-'.$suffix,
            'name' => 'Khách kiểm thử',
            'phone' => '0900000000',
            'address' => 'Hà Nội',
            'status' => 'active',
        ]);
        $warehouse = $existingWarehouse ?? VnWarehouse::query()->create([
            'code' => 'VN-'.substr($suffix, -8),
            'name' => 'Kho kiểm thử',
            'address' => 'Hà Nội',
        ]);
        $order = Order::query()->create([
            'order_code' => 'ORD-'.$suffix,
            'customer_id' => $customer->id,
            'status' => 'receiving',
            'product_total_vnd' => 320000,
            'currency' => 'VND',
            'created_by' => $user->id,
        ]);
        $cnWarehouse = CnWarehouse::query()->create([
            'code' => 'CN-'.substr($suffix, -8),
            'name' => 'Kho Trung Quốc kiểm thử',
            'address' => 'Quảng Châu',
            'status' => 'active',
        ]);
        $cnPackage = CnPackage::query()->create([
            'warehouse_id' => $cnWarehouse->id,
            'order_id' => $order->id,
            'tracking_number' => 'TRACK-'.$suffix,
            'carrier' => 'Giao hàng nhanh',
            'status' => 'matched',
            'created_by' => $user->id,
        ]);
        $package = VnPackage::query()->create([
            'cn_package_id' => $cnPackage->id,
            'tracking_number_snapshot' => $cnPackage->tracking_number,
            'actual_weight' => 5,
            'actual_length' => 20,
            'actual_width' => 15,
            'actual_height' => 10,
            'inspection_status' => VnPackage::STATUS_INSPECTED,
            'payment_status' => 'paid',
            'payment_locked_at' => now(),
            'delivery_status' => 'ready_for_delivery',
            'received_at' => now(),
        ]);

        return [$user, $warehouse, $order, $package];
    }

    private function attachVoucher(User $user, VnWarehouse $warehouse, Order $order, $packages, float $grossValue, float $deposit, float $finalPayment): PaymentVoucher
    {
        $voucher = PaymentVoucher::query()->create([
            'voucher_code' => 'PT-'.uniqid(),
            'customer_id' => $order->customer_id,
            'vn_warehouse_id' => $warehouse->id,
            'created_by' => $user->id,
            'payment_method_expected' => 'bank_transfer',
            'status' => PaymentVoucher::STATUS_PAID,
            'subtotal' => $grossValue,
            'total_amount' => $finalPayment,
            'deposit_applied' => $deposit,
            'paid_amount' => $finalPayment,
            'remaining_amount' => 0,
            'paid_at' => now(),
        ]);

        foreach ($packages as $package) {
            $package->update(['payment_voucher_id' => $voucher->id]);
            PaymentVoucherPackage::query()->create([
                'payment_voucher_id' => $voucher->id,
                'vn_package_id' => $package->id,
                'order_id' => $order->id,
                'actual_weight' => $package->actual_weight,
                'chargeable_weight' => $package->actual_weight,
                'unit_price' => 1,
                'price_type' => 'fixed',
                'shipping_fee' => 1,
                'total_amount' => 1,
            ]);
        }

        return $voucher;
    }

    private function attachPreviewDelivery(User $user, VnWarehouse $warehouse, Order $order, VnPackage $package, float $collectedFee): array
    {
        $batch = CnBatch::query()->create([
            'batch_code' => 'PREVIEW-'.$package->id,
            'warehouse_id' => $package->cnPackage->warehouse_id,
            'status' => CnBatch::STATUS_ARRIVED_VN,
        ]);
        $receipt = VnBatchReceipt::query()->create([
            'cn_batch_id' => $batch->id,
            'vn_warehouse_id' => $warehouse->id,
            'batch_code' => $batch->batch_code,
            'status' => VnBatchReceipt::STATUS_CONFIRMED,
            'confirmed_at' => now(),
        ]);
        $package->update(['cn_batch_id' => $batch->id, 'vn_batch_receipt_id' => $receipt->id]);

        $voucher = $this->attachVoucher($user, $warehouse, $order, collect([$package]), 11819660, 551628, 11268032);
        PaymentVoucherItem::query()->create([
            'payment_voucher_id' => $voucher->id,
            'item_type' => 'domestic_shipping',
            'description' => 'Phí giao hàng nội địa Việt Nam',
            'quantity' => 1,
            'unit_price' => $collectedFee,
            'amount' => $collectedFee,
        ]);
        $request = DeliveryRequest::query()->create([
            'customer_id' => $order->customer_id,
            'payment_voucher_id' => $voucher->id,
            'order_id' => $order->id,
            'delivery_method' => DeliveryRequest::METHOD_DELIVERY,
            'preferred_carrier' => 'GHN',
            'status' => DeliveryRequest::STATUS_READY_TO_SHIP,
            'created_by' => $user->id,
        ]);
        DeliveryAddress::query()->create([
            'delivery_request_id' => $request->id,
            'receiver_name' => 'Nguyễn Minh Anh',
            'receiver_phone' => '+84987654321',
            'province_code' => '201',
            'province_name' => 'Hà Nội',
            'district_code' => '1482',
            'district_name' => 'Nam Từ Liêm',
            'ward_code' => '1A0607',
            'ward_name' => 'Mỹ Đình 2',
            'address_line' => '25 Trần Thái Tông',
            'full_address' => '25 Trần Thái Tông, Mỹ Đình 2, Nam Từ Liêm, Hà Nội',
        ]);

        return [$voucher, $request];
    }

    private function mockGhnPreview(float $currentFee, ?int $expectedInsuranceValue = null): void
    {
        $ghn = Mockery::mock(GhnService::class);
        $expectation = $ghn->shouldReceive('preview')->once();
        if ($expectedInsuranceValue !== null) {
            $expectation->withArgs(fn (array $input) => ($input['insurance_value'] ?? null) === $expectedInsuranceValue);
        }
        $expectation->andReturn([
            'mode' => 'preview',
            'services' => [['service_id' => 200, 'service_type_id' => 2, 'service_name' => 'Hàng nhẹ']],
            'service' => ['service_id' => 200, 'service_type_id' => 2, 'service_name' => 'Hàng nhẹ'],
            'current_fee' => $currentFee,
            'estimated_delivery_at' => '2026-09-05T08:00:00+07:00',
            'dimensions' => ['weight' => 5000, 'length' => 20, 'width' => 15, 'height' => 10],
        ]);
        $this->app->instance(GhnService::class, $ghn);
    }
}
