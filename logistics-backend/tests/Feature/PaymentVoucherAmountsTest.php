<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerBalanceLedger;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\ShippingRate;
use App\Models\ShippingRateDetail;
use App\Models\ShippingTask;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Customers\CustomerAddressService;
use App\Services\Orders\ChinaPurchaseShipping;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Shipping\GhnService;
use App\Services\Shipping\ShipmentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PaymentVoucherAmountsTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private Customer $customer;

    private CnWarehouse $cnWarehouse;

    private CnBatch $batch;

    private VnBatchReceipt $receipt;

    private ShippingRateDetail $rateDetail;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = strtoupper(substr(uniqid(), -8));
        $role = Role::query()->create([
            'name' => 'Payment voucher test '.$suffix,
            'permissions' => ['payment_vouchers.read', 'payment_vouchers.create', 'payment_vouchers.update', 'payments.confirm', 'invoices.create'],
        ]);
        $this->user = User::query()->create([
            'name' => 'Payment voucher tester',
            'email' => 'payment-'.$suffix.'@example.test',
            'password' => 'password',
            'role_id' => $role->id,
            'status' => 'active',
        ]);
        $this->customer = Customer::query()->create([
            'code' => 'PAY-'.$suffix,
            'name' => 'Khách thanh toán kiểm thử',
            'phone' => '0900000000',
            'status' => 'active',
        ]);
        $this->cnWarehouse = CnWarehouse::query()->create([
            'code' => 'CP'.$suffix,
            'name' => 'Kho Trung Quốc kiểm thử',
            'status' => 'active',
        ]);
        $vnWarehouse = VnWarehouse::query()->create([
            'code' => 'VP'.$suffix,
            'name' => 'Kho Việt Nam kiểm thử',
        ]);
        $this->batch = CnBatch::query()->create([
            'batch_code' => 'PAY-BATCH-'.$suffix,
            'warehouse_id' => $this->cnWarehouse->id,
            'destination_warehouse_name' => $vnWarehouse->name,
            'total_packages' => 0,
            'status' => CnBatch::STATUS_ARRIVED_VN,
            'shipping_type' => 'normal',
        ]);
        // Historical payment fixtures precede Customs tax confirmation.
        $this->batch->forceFill(['tax_confirmation_required' => false])->save();
        $this->receipt = VnBatchReceipt::query()->create([
            'cn_batch_id' => $this->batch->id,
            'vn_warehouse_id' => $vnWarehouse->id,
            'batch_code' => $this->batch->batch_code,
            'status' => VnBatchReceipt::STATUS_CONFIRMED,
            'total_expected_packages' => 0,
            'received_at' => now(),
            'confirmed_at' => now(),
        ]);

        ShippingRate::query()->update(['status' => ShippingRate::STATUS_INACTIVE]);
        $rate = ShippingRate::query()->create([
            'name' => 'Fixed payment voucher test rate',
            'valid_from' => now()->subDay()->toDateString(),
            'valid_to' => now()->addYear()->toDateString(),
            'effective_from' => now()->subDay()->toDateString(),
            'effective_to' => now()->addYear()->toDateString(),
            'status' => ShippingRate::STATUS_ACTIVE,
        ]);
        $this->rateDetail = ShippingRateDetail::query()->create([
            'rate_id' => $rate->id,
            'shipping_rate_id' => $rate->id,
            'weight_from' => 0,
            'weight_to' => 999999,
            'min_weight' => 0,
            'max_weight' => 999999,
            'price_per_kg' => 400000,
            'price' => 400000,
            'price_type' => 'fixed',
            'description' => 'Giá cố định kiểm thử',
        ]);

        PaymentAccount::query()->update(['is_default' => false]);
        PaymentAccount::query()->create([
            'bank_name' => 'Ngân hàng kiểm thử',
            'account_number' => '123456789',
            'account_holder' => 'FGC TEST',
            'is_default' => true,
            'is_active' => true,
        ]);

        Auth::login($this->user);
    }

    public function test_one_order_one_package_with_deposit_uses_full_payment_formula(): void
    {
        $order = $this->createOrder(48996, 34297);
        $package = $this->createPackage($order);

        $preview = $this->preview([$package]);

        $this->assertSame(48996.0, $preview['product_total']);
        $this->assertSame(400000.0, $preview['weight_shipping_total']);
        $this->assertSame(448996.0, $preview['gross_total']);
        $this->assertSame(34297.0, $preview['deposit_applied']);
        $this->assertSame(414699.0, $preview['total_amount']);
        $this->assertSame(414699.0, $preview['remaining_amount']);
    }

    public function test_created_voucher_persists_final_amount_and_order_snapshot(): void
    {
        $order = $this->createOrder(48996, 34297);
        $package = $this->createPackage($order);

        $voucher = $this->createVoucher([$package]);

        $this->assertSame(48996, $voucher->base_amount_vnd);
        $this->assertSame(400000.0, (float) $voucher->items()->where('item_type', 'weight_fee')->sum('amount'));
        $this->assertSame(34297.0, $voucher->deposit_applied);
        $this->assertSame(414699.0, $voucher->total_amount);
        $this->assertSame(0.0, $voucher->paid_amount);
        $this->assertSame(414699.0, $voucher->remaining_amount);
    }

    public function test_multiple_packages_of_one_order_do_not_duplicate_product_or_deposit(): void
    {
        $this->setShippingFee(10000);
        $order = $this->createOrder(100000, 30000);
        $packages = [$this->createPackage($order), $this->createPackage($order), $this->createPackage($order)];

        $preview = $this->preview($packages);

        $this->assertSame(100000.0, $preview['product_total']);
        $this->assertSame(30000.0, $preview['weight_shipping_total']);
        $this->assertSame(30000.0, $preview['deposit_applied']);
        $this->assertSame(100000.0, $preview['remaining_amount']);
    }

    public function test_multiple_orders_for_same_customer_are_each_counted_once(): void
    {
        $this->setShippingFee(20000);
        $firstOrder = $this->createOrder(100000, 10000);
        $secondOrder = $this->createOrder(200000, 20000);

        $preview = $this->preview([$this->createPackage($firstOrder), $this->createPackage($secondOrder)]);

        $this->assertSame(300000.0, $preview['product_total']);
        $this->assertSame(40000.0, $preview['weight_shipping_total']);
        $this->assertSame(30000.0, $preview['deposit_applied']);
        $this->assertSame(310000.0, $preview['remaining_amount']);
    }

    public function test_mysql_china_fee_can_be_reissued_after_safe_cancellation_without_duplicate_product_or_deposit(): void
    {
        $this->assertApprovedMysqlTestConnection();
        if (! ChinaPurchaseShipping::available()) {
            $this->markTestSkipped('Apply migration 066 on the isolated MySQL QA database.');
        }
        $this->setShippingFee(10000);
        $order = $this->createOrder(100000, 30000);
        $purchase = TaobaoPurchaseOrder::query()->create([
            'order_id' => $order->id, 'external_order_code' => 'QA-'.Str::uuid(), 'status' => 'confirmed',
        ]);
        $purchase->forceFill([
            'china_shipping_status' => 'confirmed', 'china_shipping_cny' => '8.00',
            'china_shipping_rate' => '3600.000000', 'china_shipping_vnd' => 28800,
        ])->save();
        $packages = [$this->createPackage($order), $this->createPackage($order), $this->createPackage($order)];
        $first = $this->createVoucher(array_slice($packages, 0, 2));
        $this->assertSame(118800.0, $first->total_amount);
        $this->assertSame(30000.0, $first->deposit_applied);
        $this->assertSame(1, $first->items()->where('item_type', ChinaPurchaseShipping::ITEM_TYPE)->count());
        $this->assertSame($first->id, (int) $purchase->refresh()->china_shipping_voucher_id);
        foreach ([fn () => $this->preview([$packages[2]]), fn () => $this->createVoucher([$packages[2]])] as $attempt) {
            try {
                $attempt();
                $this->fail('A second voucher could repeat the full order amount');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $cancelled = app(PaymentVoucherService::class)->cancel($first->id, 'QA: gom đủ ba kiện');
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame(118800.0, $cancelled->total_amount);
        $this->assertNull($purchase->refresh()->china_shipping_voucher_id);
        $this->assertSame(128800.0, $this->preview($packages)['total_amount']);
        $second = $this->createVoucher($packages);
        $this->assertSame(128800.0, $second->total_amount);
        $this->assertSame(1, $second->items()->where('item_type', ChinaPurchaseShipping::ITEM_TYPE)->count());
        $this->assertSame($second->id, (int) $purchase->refresh()->china_shipping_voucher_id);
        $this->assertSame(1, $first->items()->where('item_type', ChinaPurchaseShipping::ITEM_TYPE)->count());
    }

    public function test_order_without_deposit_has_no_deposit_deduction(): void
    {
        $this->setShippingFee(20000);
        $order = $this->createOrder(50000, 0);

        $preview = $this->preview([$this->createPackage($order)]);

        $this->assertSame(0.0, $preview['deposit_applied']);
        $this->assertSame(70000.0, $preview['total_amount']);
    }

    public function test_partially_paid_deposit_deducts_only_the_paid_snapshot(): void
    {
        $this->setShippingFee(20000);
        $order = $this->createOrder(100000, 25000, 70000);

        $preview = $this->preview([$this->createPackage($order)]);

        $this->assertSame(25000.0, $preview['deposit_applied']);
        $this->assertSame(95000.0, $preview['remaining_amount']);
    }

    public function test_customer_credit_is_applied_after_deposit_and_persisted_to_ledger(): void
    {
        $this->setShippingFee(20000);
        $order = $this->createOrder(100000, 30000);
        $package = $this->createPackage($order);
        $this->giveCustomerCredit(50000);

        $preview = $this->preview([$package]);
        $voucher = $this->createVoucher([$package]);

        $this->assertSame(50000.0, $preview['customer_credit_applied']);
        $this->assertSame(40000.0, $preview['remaining_amount']);
        $this->assertSame(40000.0, $voucher->total_amount);
        $this->assertSame(0.0, (float) CustomerBalanceLedger::query()->where('customer_id', $this->customer->id)->latest('id')->value('balance_after'));
    }

    public function test_package_and_voucher_surcharges_are_included_once(): void
    {
        $this->setShippingFee(20000);
        $order = $this->createOrder(100000);
        $package = $this->createPackage($order);
        $surcharges = [
            ['vn_package_id' => (string) $package->id, 'surcharge_type' => 'wooden', 'amount' => 5000],
            ['surcharge_type' => 'other', 'amount' => 7000],
        ];

        $preview = $this->preview([$package], $surcharges);

        $this->assertSame(12000.0, $preview['additional_charge_total']);
        $this->assertSame(132000.0, $preview['gross_total']);
        $this->assertSame(132000.0, $preview['remaining_amount']);
    }

    public function test_combined_amounts_apply_order_shipping_surcharge_deposit_and_credit_in_order(): void
    {
        $this->setShippingFee(20000);
        $firstOrder = $this->createOrder(100000, 30000);
        $secondOrder = $this->createOrder(50000, 10000);
        $firstPackage = $this->createPackage($firstOrder);
        $secondPackage = $this->createPackage($secondOrder);
        $this->giveCustomerCredit(15000);
        $surcharges = [['vn_package_id' => (string) $firstPackage->id, 'surcharge_type' => 'other', 'amount' => 5000]];

        $preview = $this->preview([$firstPackage, $secondPackage], $surcharges);

        $this->assertSame(150000.0, $preview['order_total']);
        $this->assertSame(40000.0, $preview['weight_shipping_total']);
        $this->assertSame(5000.0, $preview['additional_charge_total']);
        $this->assertSame(195000.0, $preview['gross_total']);
        $this->assertSame(40000.0, $preview['deposit_applied']);
        $this->assertSame(15000.0, $preview['customer_credit_applied']);
        $this->assertSame(140000.0, $preview['remaining_amount']);
    }

    public function test_preview_and_created_voucher_amounts_are_identical(): void
    {
        $this->setShippingFee(30000);
        $order = $this->createOrder(120000, 20000);
        $package = $this->createPackage($order);
        $surcharges = [['surcharge_type' => 'other', 'amount' => 9000]];

        $preview = $this->preview([$package], $surcharges);
        $voucher = $this->createVoucher([$package], $surcharges);

        $this->assertSame($preview['product_total'], (float) $voucher->base_amount_vnd);
        $this->assertSame($preview['weight_shipping_total'], (float) $voucher->items()->where('item_type', 'weight_fee')->sum('amount'));
        $this->assertSame($preview['additional_charge_total'], (float) $voucher->items()->where('item_type', 'surcharge')->sum('amount'));
        $this->assertSame($preview['deposit_applied'], $voucher->deposit_applied);
        $this->assertSame($preview['customer_credit_applied'], $voucher->customer_credit_applied);
        $this->assertSame($preview['total_amount'], $voucher->total_amount);
        $this->assertSame($preview['remaining_amount'], $voucher->remaining_amount);
    }

    public function test_delivery_fee_is_rechecked_with_ghn_and_client_value_is_ignored(): void
    {
        $this->setShippingFee(30000);
        $order = $this->createOrder(120000, 20000);
        $packages = [$this->createPackage($order), $this->createPackage($order)];

        $preview = $this->preview($packages, [], 52000);
        $this->mock(GhnService::class, function ($mock) {
            $mock->shouldReceive('validateDestination')->once()->andReturn([
                'province' => ['province_id' => 201, 'name' => 'Hà Nội'],
                'district' => ['district_id' => 1482, 'province_id' => 201, 'name' => 'Nam Từ Liêm'],
                'ward' => ['ward_code' => '1A0607', 'district_id' => 1482, 'name' => 'Mỹ Đình 2'],
            ]);
            $mock->shouldReceive('quote')->once()->withArgs(fn(array $input) => ($input['length_cm'] ?? null) === 30
                && ($input['width_cm'] ?? null) === 20 && ($input['height_cm'] ?? null) === 15)->andReturn([
                'total' => 52000, 'service_fee' => 52000, 'insurance_fee' => 0,
                'service_id' => 53320, 'service_type_id' => 2, 'service_name' => 'Hàng nhẹ',
            ]);
        });
        $voucher = $this->createVoucher($packages, [], 'delivery', 1, ['length_cm'=>30,'width_cm'=>20,'height_cm'=>15]);

        $this->assertSame(52000.0, $preview['delivery_fee_total']);
        $this->assertSame(232000.0, $preview['gross_total']);
        $this->assertSame(212000.0, $preview['remaining_amount']);
        $this->assertSame(52000.0, (float) $voucher->items()->where('item_type', 'domestic_shipping')->sum('amount'));
        $this->assertSame(212000.0, $voucher->remaining_amount);
        $this->assertSame(232000.0, $voucher->subtotal);
        $this->assertSame(20000.0, $voucher->discount_amount);
        $this->assertSame(212000.0, app(PaymentVoucherService::class)->calculateVoucherTotal($voucher));
        $this->assertSame(52000.0, (float) $voucher->items()->where('item_type', 'domestic_shipping')->sum('amount'));
        $this->assertSame('delivery', $voucher->deliveryRequest?->delivery_method);
        $this->assertSame('GHN', $voucher->deliveryRequest?->preferred_carrier);
        $this->assertSame('Người nhận kiểm thử', $voucher->deliveryRequest?->address?->receiver_name);
        $this->assertSame('12 Lê Đức Thọ, Mỹ Đình 2, Nam Từ Liêm, Hà Nội', $voucher->deliveryRequest?->address?->full_address);

        $task = ShippingTask::query()->create([
            'task_code' => 'SHIP-'.uniqid(), 'delivery_staff_id' => $this->user->id,
            'vn_warehouse_id' => $this->receipt->vn_warehouse_id, 'carrier_code' => 'spx',
            'carrier_name' => 'SPX Express', 'scheduled_delivery_date' => now()->addDay(),
            'status' => ShippingTask::STATUS_CREATED, 'created_by' => $this->user->id,
        ]);
        $request = $voucher->deliveryRequest;
        $request->update(['shipping_task_id' => $task->id, 'status' => 'processing']);
        $shipment = app(ShipmentService::class)->createPending($request->fresh(), [
            'carrier_code' => 'SPX', 'shipping_fee' => 52000, 'cod_amount' => 0,
            'weight' => 2, 'length' => 40, 'width' => 30, 'height' => 25,
        ]);
        $this->assertSame('pending', $shipment->status);
        $this->assertSame('SPX', $shipment->carrier_code);
        $this->assertNull($shipment->tracking_number);
        $this->assertCount(1, $shipment->trackingEvents);
    }

    public function test_ghn_delivery_fee_remains_in_preview_and_created_voucher_totals(): void
    {
        $this->setShippingFee(10000000);
        $order = $this->createOrder(788040, 551628);
        $package = $this->createPackage($order);

        $preview = $this->preview([$package], [], 1031620);

        $this->assertSame(788040.0, $preview['product_total']);
        $this->assertSame(10000000.0, $preview['weight_shipping_total']);
        $this->assertSame(1031620.0, $preview['delivery_fee_total']);
        $this->assertSame(11819660.0, $preview['gross_total']);
        $this->assertSame(551628.0, $preview['deposit_applied']);
        $this->assertSame(11268032.0, $preview['remaining_amount']);

        $refreshedPreview = $this->preview([$package], [], 1031620);
        $this->assertSame(1031620.0, $refreshedPreview['delivery_fee_total']);
        $this->assertSame(11819660.0, $refreshedPreview['gross_total']);
        $this->assertSame(11268032.0, $refreshedPreview['remaining_amount']);

        $this->mockGhnQuote(1031620, 1, null, 788040);
        $voucher = $this->createVoucher([$package], [], 'delivery', 1);

        $this->assertSame(11819660.0, $voucher->subtotal);
        $this->assertSame(11268032.0, $voucher->total_amount);
        $this->assertSame(11268032.0, $voucher->remaining_amount);
        $this->assertSame(1031620.0, (float) $voucher->items()->where('item_type', 'domestic_shipping')->sum('amount'));
    }

    public function test_pickup_ignores_a_submitted_delivery_fee(): void
    {
        $this->setShippingFee(30000);
        $package = $this->createPackage($this->createOrder(120000));

        $voucher = $this->createVoucher([$package], [], 'pickup_at_warehouse', 52000);

        $this->assertSame(0.0, (float) $voucher->items()->where('item_type', 'domestic_shipping')->sum('amount'));
        $this->assertSame(150000.0, $voucher->remaining_amount);
        $this->assertSame('pickup_at_warehouse', $voucher->deliveryRequest?->delivery_method);
        $this->assertNull($voucher->deliveryRequest?->address);
    }

    public function test_existing_customer_address_is_copied_to_an_immutable_delivery_snapshot(): void
    {
        $package = $this->createPackage($this->createOrder(120000));
        $source = $this->createCustomerAddress($this->customer, true);
        $this->mockGhnQuote(34000);

        $voucher = $this->createVoucher([$package], [], 'delivery', 1, [
            'customer_address_id' => $source->id,
            'receiver_name' => 'Dữ liệu client không được tin',
        ]);
        $snapshot = $voucher->deliveryRequest?->address;

        $this->assertSame($source->id, $snapshot?->source_customer_address_id);
        $this->assertSame('Người nhận sổ địa chỉ', $snapshot?->receiver_name);
        $this->assertSame('12 Lê Đức Thọ, Mỹ Đình 2, Nam Từ Liêm, Hà Nội', $snapshot?->full_address);

        $this->mock(GhnService::class, function ($mock) {
            $mock->shouldReceive('validateDestination')->once()->andReturn([
                'province' => ['province_id' => 201, 'name' => 'Hà Nội'],
                'district' => ['district_id' => 1482, 'province_id' => 201, 'name' => 'Nam Từ Liêm'],
                'ward' => ['ward_code' => '1A0607', 'district_id' => 1482, 'name' => 'Mỹ Đình 2'],
            ]);
        });
        app(CustomerAddressService::class)->update($this->customer->id, $source->id, [
            'label' => 'Nhà đã sửa',
            'receiver_name' => 'Tên đã sửa',
            'receiver_phone' => '0900000000',
            'province_code' => '201', 'province_name' => 'Hà Nội',
            'district_code' => '1482', 'district_name' => 'Nam Từ Liêm',
            'ward_code' => '1A0607', 'ward_name' => 'Mỹ Đình 2',
            'address_line' => 'Địa chỉ đã sửa',
            'is_default' => true,
        ]);
        $this->assertSame('Người nhận sổ địa chỉ', $snapshot?->fresh()->receiver_name);
        $this->assertSame('12 Lê Đức Thọ', $snapshot?->fresh()->address_line);
    }

    public function test_customer_cannot_use_an_address_owned_by_another_customer(): void
    {
        $package = $this->createPackage($this->createOrder(120000));
        $other = Customer::query()->create([
            'code' => 'OTHER-'.uniqid(), 'name' => 'Khách khác', 'phone' => '0911111111', 'status' => 'active',
        ]);
        $foreignAddress = $this->createCustomerAddress($other);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Địa chỉ không thuộc khách hàng đã chọn.');

        $this->createVoucher([$package], [], 'delivery', 1, ['customer_address_id' => $foreignAddress->id]);
    }

    public function test_new_saved_default_address_and_snapshot_are_created_in_the_voucher_transaction(): void
    {
        $package = $this->createPackage($this->createOrder(120000));
        $oldDefault = $this->createCustomerAddress($this->customer, true);
        $this->mockGhnQuote(34000);

        $voucher = $this->createVoucher([$package], [], 'delivery', 1, [
            'save_address' => true,
            'set_address_default' => true,
            'address_label' => 'Công ty',
        ]);

        $newAddress = CustomerAddress::query()->where('customer_id', $this->customer->id)->where('label', 'Công ty')->firstOrFail();
        $this->assertFalse((bool) $oldDefault->fresh()->is_default);
        $this->assertTrue((bool) $newAddress->is_default);
        $this->assertSame($newAddress->id, $voucher->deliveryRequest?->address?->source_customer_address_id);
    }

    public function test_one_off_address_creates_only_delivery_snapshot(): void
    {
        $package = $this->createPackage($this->createOrder(120000));
        $this->mockGhnQuote(34000);

        $voucher = $this->createVoucher([$package], [], 'delivery', 1, ['save_address' => false]);

        $this->assertSame(0, CustomerAddress::query()->where('customer_id', $this->customer->id)->count());
        $this->assertNull($voucher->deliveryRequest?->address?->source_customer_address_id);
        $this->assertSame('Người nhận kiểm thử', $voucher->deliveryRequest?->address?->receiver_name);
    }

    public function test_saved_address_rolls_back_when_ghn_quote_fails(): void
    {
        $package = $this->createPackage($this->createOrder(120000));
        $this->mockGhnQuote(0, 1, new HttpException(504, 'GHN timeout'));

        try {
            $this->createVoucher([$package], [], 'delivery', 1, [
                'save_address' => true,
                'address_label' => 'Không được lưu dở dang',
            ]);
            $this->fail('Expected GHN failure.');
        } catch (HttpException $exception) {
            $this->assertSame('GHN timeout', $exception->getMessage());
        }

        $this->assertFalse(CustomerAddress::query()->where('customer_id', $this->customer->id)->exists());
        $this->assertFalse(PaymentVoucher::query()->where('customer_id', $this->customer->id)->where('voucher_type', 'shipping')->exists());
    }

    public function test_adjustments_are_owned_by_voucher_items(): void
    {
        $this->setShippingFee(20000);
        $order = $this->createOrder(100000, 30000);
        $this->giveCustomerCredit(15000);

        $voucher = $this->createVoucher([$this->createPackage($order)]);

        $this->assertSame(-30000.0, (float) $voucher->items()->where('item_type', 'deposit_applied')->sum('amount'));
        $this->assertSame(-15000.0, (float) $voucher->items()->where('item_type', 'customer_credit')->sum('amount'));
        $this->assertSame(120000, $voucher->componentSubtotal());
        $this->assertSame(45000, $voucher->itemDiscountTotal());
        $this->assertSame(75000.0, $voucher->total_amount);
    }

    public function test_partial_and_multiple_transactions_materialize_paid_amount_and_derive_remaining(): void
    {
        $this->setShippingFee(20000);
        $voucher = $this->createVoucher([$this->createPackage($this->createOrder(100000))]);
        $service = app(PaymentVoucherService::class);

        $partial = $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount' => 50000,
            'payment_method' => 'cash',
        ]);
        $this->assertSame(PaymentVoucher::STATUS_PARTIAL_PAID, $partial->status);
        $this->assertSame(50000.0, $partial->paid_amount);
        $this->assertSame(70000.0, $partial->remaining_amount);
        $this->assertSame('cash', $partial->payment_method);

        $paid = $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount' => 70000,
            'payment_method' => 'bank_transfer',
            'bank_name' => 'Ngân hàng kiểm thử',
            'bank_transaction_code' => 'PAY-'.uniqid(),
            'proof_image_path' => 'qa/verified-transfer.png',
            'note' => 'Đã kiểm tra chứng từ chuyển khoản QA.',
        ]);
        $this->assertSame(PaymentVoucher::STATUS_PAID, $paid->status);
        $this->assertSame(120000.0, $paid->paid_amount);
        $this->assertSame(0.0, $paid->remaining_amount);
        $this->assertSame('bank_transfer', $paid->payment_method);
        $this->assertNotNull($paid->paid_at);
        $this->assertCount(2, $paid->transactions);
        $this->assertNotNull($paid->invoice);
        $this->assertSame($paid->total_amount, $paid->invoice->total_amount);
        $this->assertSame($paid->invoice->total_amount, (float) $paid->invoice->items->sum('amount'));
    }

    public function test_overpayment_cache_matches_confirmed_transactions_and_creates_credit(): void
    {
        $this->setShippingFee(20000);
        $voucher = $this->createVoucher([$this->createPackage($this->createOrder(100000))]);

        $paid = app(PaymentVoucherService::class)->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount' => 130000,
            'payment_method' => 'cash',
        ]);

        $this->assertSame(130000.0, $paid->paid_amount);
        $this->assertSame(130000.0, (float) $paid->transactions->where('status', PaymentTransaction::STATUS_CONFIRMED)->sum('amount'));
        $this->assertSame(0.0, $paid->remaining_amount);
        $this->assertSame(10000.0, (float) CustomerBalanceLedger::query()->where('customer_id', $this->customer->id)->latest('id')->value('balance_after'));
        $this->assertSame(120000.0, $paid->invoice->paid_amount);
    }

    public function test_cancelled_voucher_rejects_new_payment(): void
    {
        $voucher = $this->createVoucher([$this->createPackage($this->createOrder(100000))]);
        $service = app(PaymentVoucherService::class);
        $cancelled = $service->cancel($voucher->id, 'Khách đổi kế hoạch');
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $cancelled->status);

        $this->expectException(HttpException::class);
        $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount' => 1000,
            'payment_method' => 'cash',
        ]);
    }

    public function test_payment_account_snapshot_remains_readable_after_account_changes(): void
    {
        $voucher = $this->createVoucher([$this->createPackage($this->createOrder(100000))]);
        $account = $voucher->paymentAccount;
        $oldName = $voucher->bank_name_snapshot;
        $oldNumber = $voucher->bank_account_number_snapshot;

        $account->update(['bank_name' => 'Ngân hàng mới', 'account_number' => '999999999']);

        $historical = $voucher->fresh();
        $this->assertSame($oldName, $historical->bank_name_snapshot);
        $this->assertSame($oldNumber, $historical->bank_account_number_snapshot);
    }

    public function test_reconciliation_command_passes_for_new_v2_voucher(): void
    {
        $voucher = $this->createVoucher([$this->createPackage($this->createOrder(100000, 30000))]);

        $this->artisan('payments:audit', ['--voucher' => $voucher->id])
            ->expectsOutputToContain('Vouchers checked: 1')
            ->expectsOutputToContain('Payment mismatches: 0')
            ->expectsOutputToContain('PASS')
            ->assertSuccessful();
    }

    public function test_graphql_keeps_derived_voucher_fields_after_contract(): void
    {
        $voucher = $this->createVoucher([$this->createPackage($this->createOrder(100000, 30000))]);
        Sanctum::actingAs($this->user, ['*'], 'api');

        $response = $this->postJson('/graphql', [
            'query' => <<<'GRAPHQL'
                query VoucherCompatibility($id: ID!) {
                  paymentVoucher(id: $id) {
                    id base_amount_cny base_amount_vnd deposit_percent
                    deposit_applied customer_credit_applied
                    payment_method paid_at paid_amount remaining_amount
                  }
                }
                GRAPHQL,
            'variables' => ['id' => (string) $voucher->id],
        ]);

        $response->assertOk()->assertJsonMissingPath('errors');
        $response->assertJsonPath('data.paymentVoucher.base_amount_vnd', 100000);
        $response->assertJsonPath('data.paymentVoucher.deposit_applied', 30000);
        $response->assertJsonPath('data.paymentVoucher.remaining_amount', 470000);
        $response->assertJsonPath('data.paymentVoucher.payment_method', 'bank_transfer');
    }


    private function lockPurchaseFee(Order $order): \App\Models\OrderServiceCharge
    {
        config(['purchase_fees.enabled'=>true]);
        \App\Models\FeeRateCard::where('status','published')->update(['status'=>'retired']);
        $card=\App\Models\FeeRateCard::first()->replicate();
        $card->version=\App\Models\FeeRateCard::max('version')+1;$card->status='published';$card->effective_from=now()->subDay();$card->save();
        $card->details()->create(['amount_from_vnd'=>0,'amount_to_vnd'=>null,'percentage'=>'3.0000','sort_order'=>0]);
        $order->items()->create(['product_name'=>'Fee fixture goods','price_cny'=>'100.00','quantity'=>1,'subtotal_vnd'=>$order->product_total_vnd]);
        // Fixture already contains final locked goods totals; no recomputation by the fee service.
        $order->forceFill(['service_order_kind'=>'purchase','purchase_fee_eligible'=>true,'exchange_rate_locked_at'=>now()])->save();
        return \Illuminate\Support\Facades\DB::transaction(fn()=>app(\App\Services\Fees\PurchaseFeeService::class)->confirm($order));
    }

    public function test_purchase_fee_multiple_packages_preview_create_cancel_and_rebill(): void
    {
        $order=$this->createOrder(1000000,700000);
        $charge=$this->lockPurchaseFee($order);
        $packages=[$this->createPackage($order),$this->createPackage($order)];
        $preview=$this->preview($packages);
        $this->assertSame(30000,$preview['purchase_fee_total']);
        $this->assertCount(1,$preview['purchase_fee_items']);
        $this->assertSame(1000000.0,$preview['product_total']);
        $voucher=$this->createVoucher($packages);
        $this->assertSame((int)$preview['total_amount'],(int)$voucher->total_amount);
        $this->assertSame(1,$voucher->items()->where('item_type','purchase_fee')->count());
        $this->assertSame($voucher->id,$charge->fresh()->active_voucher_id);
        app(PaymentVoucherService::class)->cancel($voucher->id,'QA hủy phiếu chưa thu tiền');
        $this->assertNull($charge->fresh()->active_voucher_id);
        $this->assertSame('confirmed',$charge->fresh()->status);
        $next=$this->createVoucher($packages);
        $this->assertSame(1,$next->items()->where('item_type','purchase_fee')->count());
        $this->assertSame(1,$voucher->items()->where('item_type','purchase_fee')->count());
        $this->assertSame($next->id,$charge->fresh()->active_voucher_id);
    }

    public function test_purchase_fee_many_orders_and_idempotent_voucher(): void
    {
        $a=$this->createOrder(1000000);$b=$this->createOrder(2000000);
        $this->lockPurchaseFee($a);$this->lockPurchaseFee($b);
        $packages=[$this->createPackage($a),$this->createPackage($b)];$key=(string)Str::uuid();
        $this->assertSame(90000,$this->preview($packages)['purchase_fee_total']);
        $one=$this->createVoucher($packages,overrides:['request_uuid'=>$key]);
        $two=$this->createVoucher($packages,overrides:['request_uuid'=>$key]);
        $this->assertSame($one->id,$two->id);$this->assertSame(2,$one->items()->where('item_type','purchase_fee')->count());
    }

    public function test_purchase_fee_blocks_split_voucher_for_remaining_packages(): void
    {
        $order=$this->createOrder(1000000);$this->lockPurchaseFee($order);
        $first=$this->createPackage($order);$second=$this->createPackage($order);
        $this->createVoucher([$first]);
        $this->expectException(HttpException::class);$this->createVoucher([$second]);
    }

    public function test_purchase_fee_partial_and_full_payment_keeps_items_and_invoice(): void
    {
        $order=$this->createOrder(1000000);$charge=$this->lockPurchaseFee($order);
        $voucher=$this->createVoucher([$this->createPackage($order)]);
        $v=app(PaymentVoucherService::class)->confirmTransaction($voucher->id,['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount'=>100000,'payment_method'=>'cash','note'=>'QA thanh toán một phần phí']);
        $this->assertSame(PaymentVoucher::STATUS_PARTIAL_PAID,$v->status);
        try {app(PaymentVoucherService::class)->cancel($voucher->id,'Không được hủy khi đã thu');$this->fail('Paid cancellation accepted');}catch(HttpException $e){$this->assertGreaterThanOrEqual(400,$e->getStatusCode());}
        $v=app(PaymentVoucherService::class)->confirmTransaction($voucher->id,['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount'=>(int)$voucher->total_amount-100000,'payment_method'=>'cash','note'=>'QA thanh toán đủ nghĩa vụ']);
        $this->assertSame(PaymentVoucher::STATUS_PAID,$v->status);
        $this->assertSame(30000,(int)$v->items()->where('item_type','purchase_fee')->sum('amount'));
        $this->assertSame(30000,(int)$v->invoice->items()->where('item_type','purchase_fee')->sum('amount'));
        $this->assertSame($voucher->id,$charge->fresh()->active_voucher_id);
    }

    private function createOrder(int $productTotal, int $depositPaid = 0, ?int $depositRequired = null): Order
    {
        $suffix = strtoupper(substr(uniqid(), -8));

        return Order::query()->create([
            'order_code' => 'PAY-ORD-'.$suffix,
            'customer_id' => $this->customer->id,
            'status' => $depositPaid > 0 ? 'deposited' : 'receiving',
            'product_total_cny' => round($productTotal / 3600, 2),
            'product_total_vnd' => $productTotal,
            'currency' => 'VND',
            'deposit_amount_vnd' => $depositRequired ?? $depositPaid,
            'deposit_paid_amount_vnd' => $depositPaid,
            'deposit_remaining_amount_vnd' => max(0, ($depositRequired ?? $depositPaid) - $depositPaid),
            'deposit_status' => $depositPaid > 0 ? PaymentVoucher::STATUS_PAID : null,
            'created_by' => $this->user->id,
        ]);
    }

    private function createPackage(Order $order): VnPackage
    {
        $suffix = strtoupper(substr(uniqid(), -8));
        $cnPackage = CnPackage::query()->create([
            'warehouse_id' => $this->cnWarehouse->id,
            'order_id' => $order->id,
            'tracking_number' => 'PAY-TRACK-'.$suffix,
            'carrier' => 'Test',
            'weight' => 1,
            'status' => 'matched',
            'created_by' => $this->user->id,
        ]);
        $this->batch->packages()->attach($cnPackage->id);

        return VnPackage::query()->create([
            'vn_batch_receipt_id' => $this->receipt->id,
            'cn_batch_id' => $this->batch->id,
            'cn_package_id' => $cnPackage->id,
            'tracking_number_snapshot' => $cnPackage->tracking_number,
            'actual_weight' => 1,
            'actual_length' => 20,
            'actual_width' => 15,
            'actual_height' => 10,
            'inspection_status' => VnPackage::STATUS_INSPECTED,
            'payment_status' => 'unpaid',
            'delivery_status' => 'inspected',
            'received_at' => now(),
        ]);
    }

    private function setShippingFee(int $amount): void
    {
        $this->rateDetail->update([
            'price_per_kg' => $amount,
            'price' => $amount,
        ]);
    }

    private function giveCustomerCredit(int $amount): void
    {
        CustomerBalanceLedger::query()->create([
            'customer_id' => $this->customer->id,
            'type' => 'credit',
            'amount' => $amount,
            'balance_after' => $amount,
            'description' => 'Tiền dư kiểm thử',
            'created_by' => $this->user->id,
        ]);
    }

    private function preview(array $packages, array $surcharges = [], int $deliveryFee = 0): array
    {
        return app(PaymentVoucherService::class)->preview([
            'package_ids' => collect($packages)->pluck('id')->all(),
            'surcharges' => $surcharges,
            'delivery_fee' => $deliveryFee,
        ]);
    }

    private function createVoucher(array $packages, array $surcharges = [], string $deliveryMethod = 'pickup_at_warehouse', int $deliveryFee = 0, array $overrides = []): PaymentVoucher
    {
        return app(PaymentVoucherService::class)->create([
            'package_ids' => collect($packages)->pluck('id')->all(),
            'request_uuid' => (string) Str::uuid(),
            'delivery_method' => $deliveryMethod,
            'receiver_name' => $deliveryMethod === 'pickup_at_warehouse' ? null : 'Người nhận kiểm thử',
            'receiver_phone' => $deliveryMethod === 'pickup_at_warehouse' ? null : '0900000000',
            'province_name' => $deliveryMethod === 'pickup_at_warehouse' ? null : 'Hà Nội',
            'district_name' => $deliveryMethod === 'pickup_at_warehouse' ? null : 'Nam Từ Liêm',
            'ward_name' => $deliveryMethod === 'pickup_at_warehouse' ? null : 'Mỹ Đình 2',
            'address_line' => $deliveryMethod === 'pickup_at_warehouse' ? null : '12 Lê Đức Thọ',
            'full_address' => $deliveryMethod === 'pickup_at_warehouse' ? null : '12 Lê Đức Thọ, Hà Nội',
            'preferred_carrier' => $deliveryMethod === 'pickup_at_warehouse' ? null : 'ghn',
            'province_code' => $deliveryMethod === 'pickup_at_warehouse' ? null : '201',
            'district_code' => $deliveryMethod === 'pickup_at_warehouse' ? null : '1482',
            'ward_code' => $deliveryMethod === 'pickup_at_warehouse' ? null : '1A0607',
            'delivery_fee' => $deliveryFee,
            'payment_method_expected' => 'bank_transfer',
            'surcharges' => $surcharges,
            ...$overrides,
        ]);
    }

    private function createCustomerAddress(Customer $customer, bool $isDefault = false): CustomerAddress
    {
        return CustomerAddress::query()->create([
            'customer_id' => $customer->id,
            'label' => 'Nhà riêng',
            'receiver_name' => 'Người nhận sổ địa chỉ',
            'receiver_phone' => '0900000000',
            'province_code' => '201',
            'province_name' => 'Hà Nội',
            'district_code' => '1482',
            'district_name' => 'Nam Từ Liêm',
            'ward_code' => '1A0607',
            'ward_name' => 'Mỹ Đình 2',
            'address_line' => '12 Lê Đức Thọ',
            'full_address' => '12 Lê Đức Thọ, Mỹ Đình 2, Nam Từ Liêm, Hà Nội',
            'is_default' => $isDefault,
        ]);
    }

    private function mockGhnQuote(int $fee, int $validationCalls = 1, ?\Throwable $quoteException = null, ?int $expectedInsuranceValue = null): void
    {
        $this->mock(GhnService::class, function ($mock) use ($fee, $validationCalls, $quoteException, $expectedInsuranceValue) {
            $mock->shouldReceive('validateDestination')->times($validationCalls)->andReturn([
                'province' => ['province_id' => 201, 'name' => 'Hà Nội'],
                'district' => ['district_id' => 1482, 'province_id' => 201, 'name' => 'Nam Từ Liêm'],
                'ward' => ['ward_code' => '1A0607', 'district_id' => 1482, 'name' => 'Mỹ Đình 2'],
            ]);
            $quote = $mock->shouldReceive('quote')->once();
            if ($expectedInsuranceValue !== null) {
                $quote->withArgs(fn (array $input) => ($input['insurance_value'] ?? null) === $expectedInsuranceValue);
            }
            if ($quoteException) {
                $quote->andThrow($quoteException);
            } else {
                $quote->andReturn([
                    'total' => $fee, 'service_fee' => $fee, 'insurance_fee' => 0,
                    'service_id' => 53320, 'service_type_id' => 2, 'service_name' => 'Hàng nhẹ',
                ]);
            }
        });
    }
}
