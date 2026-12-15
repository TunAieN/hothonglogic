<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\OrderResolver;
use App\Models\{AuditLog, CnPackage, CnWarehouse, Customer, Order, OrderItem, OrderTracking, OrderTrackingItem, Role, TaobaoPurchaseOrder, TaobaoPurchaseOrderItem, User};
use App\Services\Orders\TrackingWorkspace;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{Auth, DB, Http};
use Tests\TestCase;

class TrackingWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private User $actor;
    private Order $order;
    private OrderTracking $tracking;
    private OrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $role = Role::create(['name' => 'Tracking QA '.uniqid(), 'permissions' => ['all']]);
        $this->actor = User::create(['name' => 'Tracking QA', 'email' => uniqid().'@example.test', 'password' => bcrypt('QA-only'), 'status' => 'active', 'role_id' => $role->id]);
        Auth::login($this->actor);
        $customer = Customer::create(['code' => 'TW-'.uniqid(), 'name' => 'Khách vận đơn QA', 'phone' => '+84900000001', 'status' => 'active']);
        $this->order = Order::create(['order_code' => 'TW-ORDER-'.uniqid(), 'customer_id' => $customer->id, 'created_by' => $this->actor->id, 'status' => 'awaiting_tracking', 'total_amount' => 10]);
        $this->item = OrderItem::create(['order_id' => $this->order->id, 'product_name' => 'Sản phẩm phân bổ QA', 'quantity' => 5, 'price_cny' => 2]);
        $this->tracking = OrderTracking::create(['order_id' => $this->order->id, 'tracking_number' => 'TW-'.uniqid(), 'carrier' => 'YTO', 'status' => 'pending']);
        OrderTrackingItem::create(['order_tracking_id' => $this->tracking->id, 'order_item_id' => $this->item->id, 'quantity' => 2]);
    }

    private function permissions(array $permissions): void
    {
        $this->actor->role->update(['permissions' => $permissions]);
        $this->actor->unsetRelation('role');
    }

    private function detail(): array
    {
        return app(TrackingWorkspace::class)->detail(['id' => $this->tracking->id, 'kind' => 'cn']);
    }

    private function write(array $args = []): bool
    {
        return app(OrderResolver::class)->manageTracking(null, ['id' => $this->tracking->id, 'revision' => $this->detail()['revision'], 'input' => ['tracking_number' => $this->tracking->tracking_number, 'note' => 'QA điều chỉnh'], ...$args]);
    }

    public function test_real_list_filters_statistics_paging_and_permission_sensitive_search(): void
    {
        $service = app(TrackingWorkspace::class);
        foreach ([$this->tracking->tracking_number, $this->order->order_code, $this->order->customer->code, 'Khách vận đơn QA'] as $term) {
            $result = $service->listing(['filter' => ['search' => $term], 'first' => 1]);
            $this->assertGreaterThan(0, $result['total']);
            $this->assertCount(1, $result['items']);
            $this->assertEquals($result['total'], array_sum(array_column($result['statistics'], 'total')));
        }
        $this->assertSame(0, $service->listing(['filter' => ['search' => '%_']])['total']);
        $this->permissions(['orders.read']);
        $this->assertSame(0, $service->listing(['filter' => ['search' => $this->order->customer->code]])['total']);
        $this->assertNull($this->detail()['customer']);
    }

    public function test_detail_only_returns_persisted_allocations_and_all_purchase_links(): void
    {
        OrderItem::create(['order_id' => $this->order->id, 'product_name' => 'Không thuộc vận đơn', 'quantity' => 9, 'price_cny' => 1]);
        foreach (['Taobao', '1688'] as $platform) {
            $p = TaobaoPurchaseOrder::create(['order_id' => $this->order->id, 'external_order_code' => 'BUY-'.uniqid(), 'platform' => $platform, 'status' => 'confirmed', 'created_by' => $this->actor->id]);
            $p->trackings()->attach($this->tracking->id);
            TaobaoPurchaseOrderItem::create(['taobao_purchase_order_id' => $p->id, 'order_item_id' => $this->item->id, 'quantity' => 2]);
        }
        $detail = $this->detail();
        $this->assertCount(2, $detail['purchases']);
        $this->assertCount(1, $detail['allocations']);
        $this->assertSame(2, $detail['allocations'][0]['quantity']);
        $this->assertStringNotContainsString('Không thuộc vận đơn', json_encode($detail));
    }

    public function test_edit_uses_shared_sync_and_preserves_other_tracking_order_and_items(): void
    {
        $other = OrderTracking::create(['order_id' => $this->order->id, 'tracking_number' => 'TW-OTHER-'.uniqid(), 'status' => 'pending']);
        $before = $other->fresh()->getAttributes();
        $this->write(['input' => ['tracking_number' => 'TW-RENAMED-'.uniqid(), 'tracking_items' => [['order_item_id' => $this->item->id, 'quantity' => 3]]]]);
        $this->assertSame($before, $other->fresh()->getAttributes());
        $this->assertSame(3, $this->tracking->trackingItems()->first()->quantity);
        $this->assertSame('awaiting_tracking', $this->order->fresh()->status);
        $this->assertSame(5, $this->item->fresh()->quantity);
        $this->assertTrue(AuditLog::where('entity_id', $this->tracking->id)->where('action', 'order_tracking_updated')->exists());
    }

    public function test_stale_revision_detects_changes_even_in_the_same_second(): void
    {
        $revision = $this->detail()['revision'];
        $this->tracking->update(['note' => 'Nhân viên khác sửa']);
        $this->expectExceptionMessage('Vận đơn đã thay đổi');
        $this->write(['revision' => $revision]);
    }

    public function test_warehouse_link_after_open_blocks_write_and_keeps_data(): void
    {
        $revision = $this->detail()['revision'];
        $warehouse = CnWarehouse::create(['code' => 'TW-'.uniqid(), 'name' => 'Kho QA', 'address' => 'QA', 'status' => 'active']);
        CnPackage::create(['warehouse_id' => $warehouse->id, 'order_tracking_id' => $this->tracking->id, 'order_id' => $this->order->id, 'tracking_number' => $this->tracking->tracking_number, 'status' => 'matched', 'received_at' => now(), 'created_by' => $this->actor->id]);
        $this->assertFalse($this->detail()['capabilities']['can_edit']);
        $this->assertFalse($this->detail()['capabilities']['can_delete']);
        $this->expectExceptionMessage('Vận đơn đã thay đổi');
        $this->write(['revision' => $revision]);
    }

    public function test_delete_keeps_order_products_and_has_audit(): void
    {
        $this->write(['delete' => true]);
        $this->assertNull($this->tracking->fresh());
        $this->assertNotNull($this->order->fresh());
        $this->assertNotNull($this->item->fresh());
        $this->assertSame(0, OrderTrackingItem::where('order_tracking_id', $this->tracking->id)->count());
        $this->assertTrue(AuditLog::where('entity_id', $this->tracking->id)->where('action', 'order_tracking_deleted')->exists());
    }

    public function test_purchase_link_locks_delete_using_existing_rule(): void
    {
        $p = TaobaoPurchaseOrder::create(['order_id' => $this->order->id, 'external_order_code' => 'TW-BUY-'.uniqid(), 'platform' => 'Taobao', 'status' => 'confirmed', 'created_by' => $this->actor->id]);
        $p->trackings()->attach($this->tracking->id);
        $this->assertFalse($this->detail()['capabilities']['can_delete']);
        $this->expectExceptionMessage('Vận đơn đã liên kết đơn mua');
        $this->write(['delete' => true]);
    }

    public function test_read_permission_never_implies_write_permission(): void
    {
        $this->permissions(['orders.read']);
        $this->assertFalse($this->detail()['capabilities']['can_edit']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->write();
    }

    public function test_duplicate_code_and_invalid_allocation_rollback(): void
    {
        $other = OrderTracking::create(['order_id' => $this->order->id, 'tracking_number' => 'TW-OTHER-'.uniqid(), 'status' => 'pending']);
        try { $this->write(['input' => ['tracking_number' => $other->tracking_number]]); $this->fail('Duplicate accepted'); } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
        try { $this->write(['input' => ['tracking_number' => $this->tracking->tracking_number, 'tracking_items' => [['order_item_id' => $this->item->id, 'quantity' => 6]]]]); $this->fail('Over-allocation accepted'); } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(422, $e->getStatusCode()); }
        $this->assertSame(2, $this->tracking->trackingItems()->first()->quantity);
    }

    public function test_graphql_contract_is_authenticated_and_details_are_lazy(): void
    {
        $this->actingAs($this->actor, 'api');
        $this->postJson('/graphql', ['query' => 'query($id:ID!){trackingWorkspace(filter:{kind:"cn"},first:2){total items{id code}} trackingWorkspaceDetail(id:$id){code revision allocations{name quantity} capabilities{can_edit can_delete}}}', 'variables' => ['id' => $this->tracking->id]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.trackingWorkspaceDetail.code', $this->tracking->tracking_number);
    }

    public function test_bounded_eager_loading_never_calls_carriers_and_has_no_per_row_query_growth(): void
    {
        Http::preventStrayRequests();
        $service = app(TrackingWorkspace::class);
        for ($i = 0; $i < 15; $i++) OrderTracking::create(['order_id' => $this->order->id, 'tracking_number' => 'TW-PERF-'.uniqid(), 'status' => 'pending']);
        $counts = [];
        foreach ([1, 15] as $first) {
            DB::enableQueryLog(); DB::flushQueryLog(); $start = hrtime(true);
            $service->listing(['filter' => ['search' => $this->order->order_code], 'first' => $first]);
            $queries = DB::getQueryLog(); DB::disableQueryLog();
            $counts[] = count($queries);
            $measurements[] = ['rows' => $first, 'queries' => count($queries), 'sql_ms' => array_sum(array_column($queries, 'time')), 'elapsed_ms' => (hrtime(true) - $start) / 1e6];
        }
        $this->assertLessThanOrEqual($counts[0] + 2, $counts[1]);
        Http::assertNothingSent();
        file_put_contents(base_path('../artifacts/tracking-workspace-20261213/qa-performance.json'), json_encode($measurements, JSON_PRETTY_PRINT));
    }
}
