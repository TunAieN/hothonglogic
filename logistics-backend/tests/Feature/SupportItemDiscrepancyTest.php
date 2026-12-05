<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Support\WarehouseCaseService;
use App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SupportItemDiscrepancyTest extends TestCase
{
    use DatabaseTransactions;

    private function source(): array
    {
        $suffix = Str::random(12);
        $customer = Customer::create(['code' => 'QA-ITEM-'.$suffix, 'name' => 'QA item inspection', 'phone' => '0900000000', 'status' => 'active']);
        $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-ITEM-'.$suffix, 'status' => 'shipped', 'total_amount' => 0]);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'QA SKU', 'quantity' => 10, 'size' => 'L', 'color' => 'Red']);
        $warehouse = CnWarehouse::create(['code' => 'QA-ITEM-'.$suffix, 'name' => 'QA CN', 'status' => 'active']);
        $cn = CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $order->id, 'tracking_number' => 'QA-ITEM-'.$suffix, 'status' => 'matched', 'weight' => 1]);
        $cn->packageItems()->create(['order_item_id' => $item->id, 'quantity' => 10]);
        $batch = CnBatch::create(['batch_code' => 'QA-ITEM-'.$suffix, 'warehouse_id' => $warehouse->id, 'status' => 'exporting', 'total_packages' => 1]);
        $batch->packages()->attach($cn->id);
        $vn = VnWarehouse::create(['code' => 'QA-ITEM-'.$suffix, 'name' => 'QA VN']);
        $receipt = VnBatchReceipt::withoutEvents(fn () => VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $vn->id, 'batch_code' => $batch->batch_code, 'status' => 'checking', 'total_expected_packages' => 1]));
        $package = VnPackage::withoutEvents(fn () => VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $cn->id, 'tracking_number_snapshot' => $cn->tracking_number, 'inspection_status' => 'pending', 'requires_item_inspection' => true]));

        return compact('customer', 'order', 'item', 'cn', 'package', 'receipt', 'batch');
    }

    public static function discrepancies(): array
    {
        return [
            'missing_items' => [8, 0, 'none', null, null, 'mismatched', 2, 8],
            'extra_items' => [12, 0, 'none', null, null, 'mismatched', 0, 12],
            'wrong_color' => [10, 0, 'wrong_color', null, 'Blue / L', 'mismatched', 0, 0],
            'wrong_size' => [10, 0, 'wrong_size', null, 'Red / M', 'mismatched', 0, 0],
            'wrong_sku' => [10, 0, 'wrong_sku', 'ACTUAL-SKU-2', null, 'mismatched', 0, 0],
            'partial_damage' => [10, 2, 'damaged', null, null, 'damaged', 0, 8],
            'total_damage' => [10, 10, 'damaged', null, null, 'damaged', 0, 0],
            'missing_and_damaged' => [8, 2, 'none', null, null, 'damaged', 2, 6],
        ];
    }

    #[DataProvider('discrepancies')]
    public function test_source_item_inspection_keeps_discrepancies_distinct_and_syncs_a_single_case(int $received, int $damaged, string $type, ?string $sku, ?string $variant, string $status, int $missing, int $good): void
    {
        $s = $this->source();
        $originalItem = $s['item']->fresh()->getAttributes();
        $input = ['order_item_id' => $s['item']->id, 'received_quantity' => $received, 'damaged_quantity' => $damaged, 'condition_status' => 'normal', 'discrepancy_type' => $type, 'received_sku' => $sku, 'received_variant' => $variant, 'note' => 'QA evidence of source discrepancy'];
        DB::transaction(fn () => app(VietnamWarehouseReceiptService::class)->inspectPackageItems($s['package']->id, [$input]));
        $row = $s['package']->inspectedItems()->sole();
        $this->assertSame(10, $row->expected_quantity);
        $this->assertSame($received, $row->received_quantity);
        $this->assertSame($damaged, $row->damaged_quantity);
        $this->assertSame($missing, $row->missing_quantity);
        $this->assertSame($good, $row->good_quantity);
        $this->assertSame($status, $s['package']->fresh()->inspection_status);
        $this->assertNull($s['package']->fresh()->received_at);
        $this->assertSame($originalItem, $s['item']->fresh()->getAttributes());
        $this->assertSame(10, (int) $s['cn']->packageItems()->sole()->quantity);
        $case = app(WarehouseCaseService::class)->sync('vn_warehouse', $s['package']->id);
        $this->assertSame($s['customer']->id, $case->customer_id);
        $this->assertSame($case->id, app(WarehouseCaseService::class)->sync('vn_warehouse', $s['package']->id)->id);
        $this->assertSame(1, SupportCase::where('source_key', 'vn_warehouse:'.$s['package']->id)->count());
        $snapshot = $case->actions()->where('action', 'warehouse_updated')->latest('id')->first()->data;
        $this->assertSame($damaged, $snapshot['item_discrepancies'][0]['damaged_quantity']);
    }

    public function test_invalid_damage_count_duplicate_items_and_missing_variant_are_rejected_atomically(): void
    {
        $s = $this->source();
        $base = ['order_item_id' => $s['item']->id, 'received_quantity' => 10, 'condition_status' => 'normal'];
        foreach ([[$base + ['damaged_quantity' => 11]], [$base, $base], [$base + ['discrepancy_type' => 'wrong_size']], [$base + ['discrepancy_type' => 'wrong_sku']]] as $items) {
            try {
                DB::transaction(fn () => app(VietnamWarehouseReceiptService::class)->inspectPackageItems($s['package']->id, $items));
                $this->fail('Expected invalid inspection to be rejected');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $this->assertSame(0, $s['package']->inspectedItems()->count());
        }
    }

    public function test_legacy_inspection_does_not_invent_damage_counts(): void
    {
        $s = $this->source();
        $item = $s['package']->inspectedItems()->create(['order_item_id' => $s['item']->id, 'product_name_snapshot' => 'Legacy QA', 'expected_quantity' => 10, 'received_quantity' => 8, 'condition_status' => 'broken']);
        $this->assertNull($item->fresh()->damaged_quantity);
        $this->assertNull($item->fresh()->good_quantity);
        $this->assertSame(2, $item->fresh()->missing_quantity);
    }

    public function test_graphql_accepts_new_fields_and_rejects_an_operator_without_inspection_permission(): void
    {
        $s = $this->source();
        $role = Role::create(['key' => 'qa_item_'.Str::random(12), 'name' => 'QA item '.Str::random(12), 'permissions' => ['vn_warehouse.read']]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $query = 'mutation($id: ID!, $items: [VietnamPackageItemInspectionInput!]!) { inspectVietnamPackageItems(package_id: $id, items: $items) { receivedPackages { inspected_items { expected_quantity received_quantity damaged_quantity missing_quantity good_quantity discrepancy_type received_sku } } } }';
        $payload = ['query' => $query, 'variables' => ['id' => (string) $s['package']->id, 'items' => [['order_item_id' => (string) $s['item']->id, 'received_quantity' => 10, 'damaged_quantity' => 2, 'condition_status' => 'normal']]]];
        $response = $this->actingAs($user, 'api')->postJson('/graphql', $payload)->assertOk();
        $this->assertNotEmpty($response->json('errors'));
        $this->assertSame(0, $s['package']->inspectedItems()->count());
        $role->update(['permissions' => ['vn_warehouse.read', 'vn_warehouse.inspect']]);
        $user->unsetRelation('role');
        $response = $this->postJson('/graphql', $payload)->assertOk();
        $this->assertEmpty($response->json('errors'), $response->getContent());
        $response->assertJsonPath('data.inspectVietnamPackageItems.receivedPackages.0.inspected_items.0.damaged_quantity', 2);
    }
}
