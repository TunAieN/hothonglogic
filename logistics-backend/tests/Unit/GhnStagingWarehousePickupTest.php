<?php

namespace Tests\Unit;

use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Shipping\GhnStagingWarehousePickup;
use App\Services\Shipping\ShippingTaskGhnPreviewService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class GhnStagingWarehousePickupTest extends TestCase
{
    public function test_receipt_warehouse_must_exist_for_each_package_and_be_the_same(): void
    {
        $first = (new VnWarehouse(['name' => 'First']))->forceFill(['id' => 1]);
        $other = (new VnWarehouse(['name' => 'Other']))->forceFill(['id' => 2]);
        $package = static function (string $code, ?VnWarehouse $warehouse): VnPackage {
            $receipt = (new VnBatchReceipt)->setRelation('warehouse', $warehouse);

            return (new VnPackage)->forceFill(['tracking_number_snapshot' => $code, 'vn_batch_receipt_id' => 1057])
                ->setRelation('receipt', $receipt);
        };
        $resolver = app(ShippingTaskGhnPreviewService::class);
        $this->assertSame($first, $resolver->resolveWarehouse(collect([$package('A', $first), $package('B', $first)])));
        foreach ([[$other, 'nhiều kho'], [null, 'B (phiếu nhập VN #1057)']] as [$warehouse, $message]) {
            try {
                $resolver->resolveWarehouse(collect([$package('A', $first), $package('B', $warehouse)]));
                $this->fail('Expected warehouse validation to fail.');
            } catch (HttpException $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    public function test_pickup_mapping_accepts_formatting_changes_but_rejects_different_locations_and_contacts(): void
    {
        config(['services.ghn.shop_id' => 242498, 'services.ghn.staging_warehouse_pickups' => [
            1 => ['shop_id' => 242498, 'province_id' => 235, 'district_id' => 1617, 'ward_code' => '290101', 'phone' => '+84980000000'],
        ]]);
        $warehouse = (new VnWarehouse(['name' => 'Warehouse', 'address' => '12/3 Đường A, TP. Vinh']))->forceFill(['id' => 1]);
        $shop = ['_id' => 242498, 'district_id' => 1617, 'ward_code' => '290101',
            'phone' => '0980 000 000', 'address' => '12 / 3 đường A; Thành phố Vinh, Việt Nam'];
        $pickup = app(GhnStagingWarehousePickup::class);
        $this->assertSame(235, $pickup->verify($warehouse, $shop)['province_id']);
        foreach ([
            ['address' => '12-3 Đường A; Thành phố Vinh'], ['address' => '12/3 Đường Á; Thành phố Vinh'],
            ['ward_code' => 'OTHER'], ['phone' => '0910000000'],
        ] as $difference) {
            try {
                $pickup->verify($warehouse, $difference + $shop);
                $this->fail('Expected a pickup mismatch.');
            } catch (HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
            }
        }
    }
}
