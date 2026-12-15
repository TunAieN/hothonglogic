<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\CnBatchResolver;
use App\GraphQL\Resolvers\CnPackageResolver;
use App\GraphQL\Resolvers\DashboardResolver;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private const ARGS = ['from' => '2031-01-01 00:00:00', 'to' => '2031-01-07 23:59:59', 'today' => '2031-01-07'];

    private function actor(array $permissions): User
    {
        $this->assertApprovedMysqlTestConnection();
        $tag = 'PERF-DASH-'.Str::random(8);
        $role = Role::create(['name' => $tag, 'key' => strtolower($tag), 'permissions' => $permissions]);
        $actor = User::create(['name' => $tag, 'email' => strtolower($tag).'@example.test', 'password' => 'not-used', 'role_id' => $role->id, 'status' => 'active']);
        $this->actingAs($actor, 'api');

        return $actor;
    }

    private function orders(int $size): void
    {
        $tag = 'PERF-DASH-'.Str::random(8);
        $ids = [];
        for ($n = 0; $n < 3; $n++) $ids[] = DB::table('customers')->insertGetId(['code' => $tag.$n, 'name' => $tag.$n, 'phone' => '0900000000', 'created_at' => '2031-01-01']);
        $rows = [];
        for ($n = 0; $n < $size; $n++) {
            $rows[] = ['order_code' => $tag.'-'.$n, 'customer_id' => $ids[$n % 3],
                'status' => ['pending', 'cancelled', 'awaiting_deposit', 'shipped', 'completed'][$n % 5],
                'product_total_vnd' => 1000 + $n, 'deposit_remaining_amount_vnd' => $n % 2 ? 200 : 0,
                'created_at' => '2031-01-0'.(1 + $n % 7).' 12:00:00'];
        }
        foreach (array_chunk($rows, 200) as $chunk) DB::table('orders')->insert($chunk);
        // Boundary controls: must not enter the selected period.
        DB::table('orders')->insert(['order_code' => $tag.'-outside', 'customer_id' => $ids[0], 'product_total_vnd' => 999999, 'created_at' => '2031-01-08 00:00:00']);
    }

    public function test_aggregate_matches_materialized_oracle_for_empty_small_and_more_than_one_thousand_orders(): void
    {
        $this->actor(['all']);
        foreach ([0, 17, 1005] as $size) {
            if ($size) $this->orders($size);
            $orders = Order::whereBetween('created_at', [self::ARGS['from'], self::ARGS['to']])->latest('created_at')->latest('id')->get();
            $packages = app(CnPackageResolver::class)->list()->get();
            $batches = app(CnBatchResolver::class)->list()->get();
            $customers = Customer::withCount('orders')->latest('created_at')->latest('id')->get();
            DB::enableQueryLog(); DB::flushQueryLog();
            $actual = app(DashboardResolver::class)->summary(null, self::ARGS);
            $queries = DB::getQueryLog(); DB::disableQueryLog();
            $this->assertEquals($orders->count(), $actual['orders']);
            $this->assertEquals($orders->sum('product_total_vnd'), $actual['revenue']);
            $this->assertEquals($orders->sum('deposit_remaining_amount_vnd'), $actual['receivable']);
            $this->assertEquals($orders->where('deposit_remaining_amount_vnd', '>', 0)->count(), $actual['unpaid']);
            $this->assertEquals($orders->whereIn('status', ['cancelled', 'rejected'])->count(), $actual['cancelled']);
            $this->assertEquals($packages->count(), $actual['shipments']);
            $this->assertEqualsWithDelta($packages->sum(fn ($p) => $p->chargeable_weight ?? $p->weight ?? 0), $actual['weight'], 0.00001);
            $this->assertEquals($batches->filter(fn ($b) => $b->expected_arrival_at && $b->expected_arrival_at->format('Y-m-d') < self::ARGS['today'] && ! in_array(strtolower(trim($b->status)), ['completed', 'cancelled']))->count(), $actual['delayed']);
            $days = $orders->groupBy(fn ($o) => $o->created_at->format('d/m'))->map(fn ($g) => $g->sum('product_total_vnd'))->sortKeys()->all();
            $this->assertEquals($days, collect($actual['days'])->pluck('value', 'label')->sortKeys()->all());
            $statuses = $orders->groupBy('status')->map->count()->all();
            $this->assertEquals($statuses, collect($actual['statuses'])->pluck('value', 'status')->all());
            $warehouseRows = $packages->groupBy(fn ($p) => $p->warehouse?->id ?? 'Chưa xác định')->take(5)->map(function ($items, $key) {
                return ['key' => (string) $key, 'warehouse' => $items->first()->warehouse?->name ?? 'Chưa xác định', 'inbound' => $items->count(),
                    'outbound' => $items->filter(fn ($p) => in_array(strtolower(trim($p->status)), ['in_batch', 'exporting', 'shipped', 'arrived_vn', 'completed']) || $p->currentBatchPackage)->count(),
                    'inventory' => $items->reject(fn ($p) => in_array(strtolower(trim($p->status)), ['completed', 'delivered', 'cancelled']))->count()];
            })->values()->all();
            $this->assertEquals($warehouseRows, array_map(fn ($row) => (array) $row, $actual['warehouses']));
            $top = $customers->map(fn ($c) => ['key' => (string) $c->id, 'name' => $c->name, 'totalOrders' => $c->orders_count,
                'revenue' => $orders->where('customer_id', $c->id)->sum('product_total_vnd')])
                ->filter(fn ($c) => $c['totalOrders'] > 0 || $c['revenue'] > 0)->sort(function ($a, $b) { return $b['revenue'] <=> $a['revenue'] ?: $b['totalOrders'] <=> $a['totalOrders']; })->take(5)->values()->all();
            $this->assertEquals($top, array_map(fn ($row) => (array) $row, $actual['customers']));
            $this->assertLessThanOrEqual(14, count($queries), 'SQL count must not scale with orders');
        }
    }

    public function test_metric_permissions_and_batch_warehouse_scope_are_enforced_independently(): void
    {
        $actor = $this->actor(['orders.read']); $this->orders(5);
        $actual = app(DashboardResolver::class)->summary(null, self::ARGS);
        $this->assertEquals(5, $actual['orders']); $this->assertEquals(0, $actual['shipments']);
        $this->assertEquals(0, $actual['delayed']); $this->assertSame([], $actual['warehouses']);
        foreach ($actual['customers'] as $c) $this->assertEquals(1, $c->totalOrders);
        $actor->role->forceFill(['permissions' => ['cn_batches.read']])->save();
        config(['cn_warehouse.batch_warehouse_assignments' => [$actor->id => []]]);
        $actual = app(DashboardResolver::class)->summary(null, self::ARGS);
        $this->assertEquals(0, $actual['orders']); $this->assertEquals(0, $actual['revenue']);
        $this->assertEquals(0, $actual['delayed']); $this->assertSame([], $actual['customers']);
        $actor->role->forceFill(['permissions' => []])->save();
        $this->assertEquals(0, array_sum(array_filter(app(DashboardResolver::class)->summary(null, self::ARGS), 'is_numeric')));
    }

    public function test_graphql_requires_authentication_and_validates_input(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $query = 'query { dashboardSummary(from:"2031-01-01 00:00:00",to:"2031-01-07 23:59:59",today:"2031-01-07") { orders revenue } }';
        $this->postJson('/graphql', ['query' => $query])->assertJsonPath('errors.0.message', 'Unauthenticated.');
        $this->actor(['orders.read']);
        $this->postJson('/graphql', ['query' => $query])->assertOk()->assertJsonMissingPath('errors');
        $this->postJson('/graphql', ['query' => str_replace('today:"2031-01-07"', 'today:"invalid"', $query)])->assertJsonStructure(['errors']);
    }

    public function test_order_only_customer_revenue_ties_follow_first_seen_order_not_maximum_id(): void
    {
        $this->actor(['orders.read']); $tag = 'PERF-TIE-'.Str::random(8);
        $a = DB::table('customers')->insertGetId(['code' => $tag.'A', 'name' => 'QA tie A', 'phone' => '0900000000']);
        $b = DB::table('customers')->insertGetId(['code' => $tag.'B', 'name' => 'QA tie B', 'phone' => '0900000000']);
        foreach ([[$a, '07', 1000], [$b, '07', 1000], [$b, '01', 0], [$a, '01', 0]] as $i => [$customer, $day, $amount]) {
            DB::table('orders')->insert(['order_code' => $tag.$i, 'customer_id' => $customer, 'created_at' => '2031-01-'.$day.' 12:00:00', 'product_total_vnd' => $amount]);
        }
        $actual = app(DashboardResolver::class)->summary(null, self::ARGS);
        $this->assertEquals([$b, $a], array_column($actual['customers'], 'key'));
        $this->assertEquals([1, 1], array_column($actual['customers'], 'totalOrders'));
    }
}
