<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\DashboardResolver;
use App\Models\{Role, User};
use App\Services\Reports\{DashboardWarehouseReporting, FinancialReportScope, SalesReporting};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private const RANGE = ['from' => '2031-01-01 00:00:00', 'to' => '2031-01-07 23:59:59', 'today' => '2031-01-07'];

    private function actor(array $permissions): User
    {
        $this->assertApprovedMysqlTestConnection();
        $tag = 'DASH-'.Str::random(9);
        $role = Role::create(['name' => $tag, 'key' => strtolower($tag), 'permissions' => $permissions]);
        $actor = User::create(['name' => $tag, 'email' => strtolower($tag).'@example.test',
            'password' => 'not-used', 'role_id' => $role->id, 'status' => 'active']);
        $actor->setRelation('role', $role);
        $this->actingAs($actor, 'api');

        return $actor;
    }

    private function summary(array $range = self::RANGE): array
    {
        return app(DashboardResolver::class)->summary(null, $range);
    }

    public function test_order_cohort_distinct_status_counts_and_constant_queries(): void
    {
        $this->actor(['orders.read']);
        $tag = 'DASH-'.Str::random(10);
        $customer = DB::table('customers')->insertGetId(['code' => $tag, 'name' => $tag, 'phone' => '0900000000']);
        $rows = [];
        for ($n = 0; $n < 1005; $n++) {
            $rows[] = ['order_code' => "$tag-$n", 'customer_id' => $customer,
                'service_order_kind' => $n % 2 === 0 ? 'purchase' : 'consignment',
                'status' => $n % 2 === 0 ? 'awaiting_deposit' : 'cancelled',
                'product_total_vnd' => 999999, 'created_at' => '2030-12-31 17:00:00'];
        }
        DB::table('orders')->insert(['order_code' => "$tag-out", 'customer_id' => $customer, 'created_at' => '2031-01-07 17:00:00']);
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $before = $this->summary();
            $count = count(DB::getQueryLog());
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('orders')->insert($chunk);
            }
            DB::flushQueryLog();
            $after = $this->summary();
            $this->assertSame($count, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame(1005, $after['orders'] - $before['orders']);
        $this->assertSame(503, $after['purchaseOrders'] - $before['purchaseOrders']);
        $this->assertSame(502, $after['cancelled'] - $before['cancelled']);
        $this->assertEquals($after['orders'], array_sum(array_column($after['statuses'], 'value')));
        $this->assertNull($after['revenue']);
        $this->assertNull($after['receivable']);
        $this->assertSame([], $after['customers']);
    }

    public function test_service_report_and_chart_match_with_negative_zero_and_cross_year_days(): void
    {
        $actor = $this->actor(['revenue_report.read', 'orders.read', 'customers.read']);
        $tag = 'DASH-'.Str::random(10);
        $customer = DB::table('customers')->insertGetId(['code' => $tag, 'name' => $tag, 'phone' => '0900000000']);
        $range = ['from' => '2030-12-31 00:00:00', 'to' => '2031-01-03 23:59:59', 'today' => '2031-01-03'];
        foreach (['2030-12-31 12:00:00' => 52500, '2030-12-31 18:00:00' => -2500] as $date => $amount) {
            $voucher = DB::table('payment_vouchers')->insertGetId(['voucher_code' => "$tag-$amount", 'customer_id' => $customer,
                'created_by' => $actor->id, 'voucher_type' => 'shipping', 'status' => 'waiting_payment',
                'total_amount' => 100000, 'created_at' => $date]);
            foreach (['purchase_fee' => $amount, 'product' => 100000] as $type => $value) {
                DB::table('payment_voucher_items')->insert(['payment_voucher_id' => $voucher, 'item_type' => $type,
                    'description' => $type, 'quantity' => 1, 'unit_price' => $value, 'amount' => $value]);
            }
        }
        $actual = $this->summary($range);
        $s = new FinancialReportScope(['dateFrom' => $range['from'], 'dateTo' => $range['to']]);
        $this->assertSame(app(SalesReporting::class)->totals($s)['services'], $actual['revenue']);
        $this->assertSame(50000, $actual['revenue']);
        $this->assertEquals([52500, -2500, 0, 0], array_column($actual['days'], 'value'));
        $this->assertSame(['2030-12-31', '2031-01-01', '2031-01-02', '2031-01-03'], array_column($actual['days'], 'label'));
        $this->assertEquals(0, $actual['customers'][0]->totalOrders);
    }

    public function test_china_warehouse_counts_batch_confirmation_and_balances_adjoining_periods(): void
    {
        $this->actor(['cn_packages.read', 'cn_batches.read']);
        $tag = 'DASH-'.Str::random(10);
        $warehouse = DB::table('cn_warehouses')->insertGetId(['code' => $tag, 'name' => $tag, 'address' => 'QA']);
        $package = DB::table('cn_packages')->insertGetId(['warehouse_id' => $warehouse, 'tracking_number' => $tag,
            'status' => 'matched', 'weight' => 2.5, 'chargeable_weight' => 9, 'received_at' => '2030-12-31 15:00:00']);
        $batch = DB::table('cn_batches')->insertGetId(['warehouse_id' => $warehouse, 'batch_code' => $tag, 'status' => 'pending']);
        DB::table('cn_batch_packages')->insert(['cn_package_id' => $package, 'cn_batch_id' => $batch]);
        $scope = new FinancialReportScope(['dateFrom' => '2031-01-01', 'dateTo' => '2031-01-02']);
        $packages = DB::table('cn_packages')->where('warehouse_id', $warehouse);
        $report = app(DashboardWarehouseReporting::class);
        $pending = $report->china($packages, $scope)[0];
        $this->assertEquals([1, 0, 0, 1], [$pending['opening'], $pending['inbound'], $pending['outbound'], $pending['inventory']]);
        DB::table('cn_batches')->where('id', $batch)->update(['status' => 'exporting', 'handed_over_at' => '2031-01-01 05:00:00']);
        $departed = $report->china($packages, $scope)[0];
        $following = $report->china($packages, new FinancialReportScope(['dateFrom' => '2031-01-03', 'dateTo' => '2031-01-04']))[0];
        $this->assertEquals([1, 0, 1, 0], [$departed['opening'], $departed['inbound'], $departed['outbound'], $departed['inventory']]);
        $this->assertSame($departed['inventory'], $following['opening']);
        config(['cn_warehouse.batch_warehouse_assignments' => [auth('api')->id() => []]]);
        $this->assertSame([], $this->summary()['warehouses']);
    }

    public function test_graphql_requires_authentication_and_validates_input(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $query = 'query { dashboardSummary(from:"2031-01-01 00:00:00",to:"2031-01-07 23:59:59",today:"2031-01-07") { orders revenue receivable } }';
        $this->postJson('/graphql', ['query' => $query])->assertJsonPath('errors.0.message', 'Unauthenticated.');
        $this->actor(['orders.read']);
        $this->postJson('/graphql', ['query' => $query])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.dashboardSummary.revenue', null);
        $this->postJson('/graphql', ['query' => str_replace('today:"2031-01-07"', 'today:"invalid"', $query)])->assertJsonStructure(['errors']);
    }

    public function test_vietnam_cancelled_reservation_preserves_stock_and_dated_handover_removes_it(): void
    {
        $actor = $this->actor(['vn_warehouse.read']);
        $tag = 'DASH-'.Str::random(10);
        $warehouse = DB::table('vn_warehouses')->insertGetId(['code' => $tag, 'name' => $tag, 'address' => 'QA']);
        $china = DB::table('cn_warehouses')->insertGetId(['code' => $tag, 'name' => $tag, 'address' => 'QA']);
        $batch = DB::table('cn_batches')->insertGetId(['warehouse_id' => $china, 'batch_code' => $tag, 'status' => 'arrived_vn']);
        $receipt = DB::table('vn_batch_receipts')->insertGetId(['cn_batch_id' => $batch, 'vn_warehouse_id' => $warehouse,
            'batch_code' => $tag, 'status' => 'confirmed']);
        $package = DB::table('vn_packages')->insertGetId(['vn_batch_receipt_id' => $receipt, 'tracking_number_snapshot' => $tag,
            'payment_status' => 'paid', 'delivery_status' => 'export_task_created', 'received_at' => '2031-01-01 01:00:00']);
        $task = DB::table('shipping_tasks')->insertGetId(['task_code' => $tag, 'delivery_staff_id' => $actor->id,
            'vn_warehouse_id' => $warehouse, 'carrier_code' => 'other', 'carrier_name' => 'QA',
            'scheduled_delivery_date' => '2031-01-01', 'delivery_method' => 'door_delivery', 'status' => 'preparing']);
        $slip = DB::table('exports')->insertGetId(['export_code' => $tag, 'shipping_task_id' => $task, 'status' => 'pending']);
        $item = DB::table('export_items')->insertGetId(['export_id' => $slip, 'vn_package_id' => $package, 'created_at' => '2031-01-01 04:00:00']);
        $stock = fn () => collect($this->summary()['warehouses'])->firstWhere('key', "VN-$warehouse");
        $this->assertEquals([1, 0, 1], array_values(array_intersect_key($stock(), array_flip(['inbound', 'outbound', 'inventory']))));

        DB::table('shipping_tasks')->where('id', $task)->update(['status' => 'cancelled']);
        DB::table('exports')->where('id', $slip)->update(['status' => 'cancelled']);
        DB::table('collection_released_exports')->insert(['source_export_item_id' => $item, 'export_id' => $slip,
            'vn_package_id' => $package, 'reserved_at' => '2031-01-01 04:00:00', 'released_at' => '2031-01-01 06:00:00']);
        DB::table('export_items')->where('id', $item)->delete();
        $this->assertSame(1, $stock()['inventory']);

        $nextTask = DB::table('shipping_tasks')->insertGetId(['task_code' => "$tag-B", 'delivery_staff_id' => $actor->id,
            'vn_warehouse_id' => $warehouse, 'carrier_code' => 'other', 'carrier_name' => 'QA',
            'scheduled_delivery_date' => '2031-01-02', 'delivery_method' => 'door_delivery', 'status' => 'in_transit']);
        $nextSlip = DB::table('exports')->insertGetId(['export_code' => "$tag-B", 'shipping_task_id' => $nextTask, 'status' => 'in_transit']);
        DB::table('export_items')->insert(['export_id' => $nextSlip, 'vn_package_id' => $package, 'created_at' => '2031-01-02 04:00:00']);
        DB::table('audit_logs')->insert(['action' => 'update_shipping_task_status', 'entity_type' => 'ShippingTask',
            'entity_id' => $nextTask, 'created_at' => '2031-01-02 06:00:00',
            'after_data' => json_encode(['from' => 'preparing', 'to' => 'in_transit', 'warehouse_handed_over' => true])]);
        $this->assertSame(1, $stock()['outbound']);
        $this->assertSame(0, $stock()['inventory']);
    }

    public function test_current_receivables_include_prior_vouchers_but_past_period_does_not_use_later_payment(): void
    {
        $actor = $this->actor(['payment_vouchers.read']);
        $tag = 'DASH-'.Str::random(10);
        $today = now('Asia/Ho_Chi_Minh')->toDateString();
        $range = ['from' => $today.' 00:00:00', 'to' => $today.' 23:59:59', 'today' => $today];
        $before = $this->summary($range)['receivable'];
        $customer = DB::table('customers')->insertGetId(['code' => $tag, 'name' => $tag, 'phone' => '0900000000']);
        $voucher = DB::table('payment_vouchers')->insertGetId(['voucher_code' => $tag, 'customer_id' => $customer,
            'created_by' => $actor->id, 'voucher_type' => 'shipping', 'status' => 'partial_paid',
            'total_amount' => 692962, 'paid_amount' => 200000, 'created_at' => '2024-01-01 00:00:00']);
        $this->assertSame($before + 492962, $this->summary($range)['receivable']);
        $past = ['from' => '2024-02-01', 'to' => '2024-02-29', 'today' => $today];
        $this->assertNull($this->summary($past)['receivable']);
        DB::table('payment_vouchers')->where('id', $voucher)->update(['paid_amount' => 692962, 'status' => 'paid']);
        $this->assertSame($before, $this->summary($range)['receivable']);
        $this->assertNull($this->summary($past)['receivable']);
    }
}
