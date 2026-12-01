<?php

namespace Tests\Unit;

use App\Models\OrderItem;
use App\Models\Order;
use App\Models\OrderTracking;
use App\Models\CnPackage;
use App\Http\Controllers\CustomerPurchaseController;
use App\Services\Orders\CustomerPurchaseRequestService;
use App\Services\Orders\ShopSourceSnapshot;
use ReflectionClass;
use Tests\TestCase;

final class CustomerProductPresentationTest extends TestCase
{
    public function test_history_keeps_distinct_tracking_and_package_references_without_writing_models(): void
    {
        $order = new Order(['status' => 'receiving', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);
        $first = new CnPackage(['tracking_number' => 'MVB1', 'status' => 'matched', 'received_at' => '2026-12-01 11:00:00']);
        $first->id = 11;
        $second = new CnPackage(['tracking_number' => 'MVB2', 'status' => 'matched', 'received_at' => '2026-12-01 12:00:00']);
        $second->id = 12;
        $tracking = new OrderTracking(['tracking_number' => 'MVB1', 'status' => 'received', 'updated_at' => '2026-12-01 11:00:00']);
        $tracking->id = 21;
        $order->setRelation('deliveryRequest', null)->setRelation('orderTrackings', collect([$tracking]))
            ->setRelation('cnPackages', collect([$first, $second]))->setRelation('invoices', collect());
        $before = $order->getAttributes();
        $reflection = new ReflectionClass(CustomerPurchaseController::class);
        $events = $reflection->getMethod('historyPayload')->invoke($reflection->newInstanceWithoutConstructor(), $order);
        $arrivals = array_values(array_filter($events, fn ($row) => $row['type'] === 'cn_warehouse_received'));
        $this->assertCount(2, $arrivals);
        $this->assertSame(['MVB1', 'MVB2'], array_column($arrivals, 'tracking_number'));
        $this->assertSame(['Kiện #11', 'Kiện #12'], array_column($arrivals, 'object_label'));
        $this->assertNotSame($arrivals[0]['occurred_at'], $arrivals[1]['occurred_at']);
        $this->assertSame($before, $order->getAttributes());
        $this->assertFalse($order->exists);
    }

    public function test_new_item_notes_keep_customer_notes_and_shop_snapshot_without_a_raw_shop_url_line(): void
    {
        // Exercise serialization only: no model is saved and no database is accessed.
        $reflection = new ReflectionClass(CustomerPurchaseRequestService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $input = [
            'product_url' => 'https://detail.tmall.com/item.htm?id=123',
            'seller_url' => 'https://shop496732320.taobao.com/category.htm?spm=x&topIds=123',
            'shop_name' => '源店铺', 'reference_price_cny' => '5.01',
            'variant_label' => '颜色分类: 蓝色', 'sku_id' => '456',
            'product_note' => "Giữ màu xanh\nĐóng gói riêng",
        ];
        $note = $reflection->getMethod('itemNote')->invoke($service, $input);
        $public = ShopSourceSnapshot::humanNote($note, $input['product_url']);
        $this->assertStringNotContainsString('Shop URL nguồn:', $public);
        $this->assertStringContainsString($input['product_note'], $public);
        $this->assertStringContainsString('Phân loại: 颜色分类: 蓝色', $public);
        $this->assertStringContainsString('SKU nguồn: 456', $public);
        $profile = ShopSourceSnapshot::read($note, $input['product_url']);
        $this->assertSame('496732320', $profile['shop_id']);
        $this->assertSame('https://shop496732320.taobao.com/', $profile['shop_url']);
        $this->assertSame('identified', $profile['verification_status']);
    }

    public function test_reading_historical_notes_never_rewrites_them_or_promotes_customer_text_to_shop_identity(): void
    {
        $note = "Shop URL nguồn: https://shop496732320.taobao.com/?topIds=123\nGói riêng";
        $item = new OrderItem(['product_link' => 'https://item.taobao.com/item.htm?id=123', 'note' => $note]);
        $before = $item->getAttributes();
        $this->assertSame($note, $item->note);
        $this->assertNull($item->shop_source);
        $this->assertSame($before, $item->getAttributes());
        $this->assertFalse($item->exists);
    }
}
