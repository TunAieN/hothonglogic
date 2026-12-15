<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Models\VipTier;
use App\Services\Customers\CustomerVipReadContext;
use App\Services\Customers\CustomerVipService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerVipPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private function tiers(): array
    {
        $this->assertApprovedMysqlTestConnection();
        $priority = (int) VipTier::max('priority') + 100;
        $tag = 'P'.Str::lower(Str::random(8));
        $tiers = [];
        foreach ([[0, 0, true], [1, 100, false], [2, 200, true], [3, 400, true]] as [$offset, $threshold, $active]) {
            $tiers[] = VipTier::create(['code' => $tag.$offset, 'name' => $tag.' tier '.$offset, 'priority' => $priority + $offset,
                'minimum_spend_vnd' => $threshold, 'is_active' => $active, 'is_default' => false,
                'base_deposit_percent' => 60, 'credit_limit_vnd' => 100000, 'deposit_policy_enabled' => true]);
        }

        return $tiers;
    }

    /** Oracle copied from the old accessor: deliberately preserve no-tier => 100. */
    private function legacy(Customer $customer): array
    {
        $current = $customer->vipTier;
        $next = $current ? VipTier::where('is_active', true)->where('priority', '>', $current->priority)->orderBy('priority')->first() : null;
        $progress = ! $current || ! $next ? ($next ? 0 : 100) : (int) min(100, max(0, round(
            ((int) $customer->vip_qualified_spend_vnd - (int) $current->minimum_spend_vnd)
            / max(1, (int) $next->minimum_spend_vnd - (int) $current->minimum_spend_vnd) * 100
        )));

        return ['next_vip_tier_name' => $next?->name, 'next_vip_threshold_vnd' => $next?->minimum_spend_vnd, 'vip_progress_percent' => $progress];
    }

    public function test_rest_groups_have_constant_vip_and_metadata_queries_with_identical_values(): void
    {
        $tiers = $this->tiers();$tag = 'PERF-'.Str::random(8);$ids = [];
        for ($i = 0; $i < 100; $i++) {
            $customer = Customer::create(['code' => $tag.$i, 'name' => $tag.$i, 'phone' => '0900000000', 'status' => 'active',
                'vip_tier_id' => $i % 5 === 0 ? null : $tiers[$i % 4]->id, 'vip_qualified_spend_vnd' => $i * 13]);
            $ids[] = $customer->id;
        }
        foreach ([1, 10, 15, 100] as $size) {
            $selected = array_slice($ids, 0, $size);
            $expected = Customer::whereKey($selected)->with('vipTier')->withCount('orders')->orderBy('id')->get()->mapWithKeys(fn ($c) => [$c->id => $this->legacy($c)])->all();
            app(CustomerVipReadContext::class)->invalidate();DB::enableQueryLog();DB::flushQueryLog();
            $actual = Customer::whereKey($selected)->orderBy('id')->get()->toArray();
            $queries = DB::getQueryLog();DB::disableQueryLog();
            $this->assertCount($size, $actual);
            foreach ($actual as $row) {
                $this->assertSame($expected[$row['id']], array_intersect_key($row, $expected[$row['id']]));
                $this->assertSame(0, $row['orders_count']);
            }
            $this->assertLessThanOrEqual(12, count($queries), 'REST SQL must not scale per customer, n='.$size);
            $this->assertLessThanOrEqual(1, count(array_filter($queries, fn ($q) => str_contains($q['query'], 'information_schema'))));
        }
        $grouped = Customer::whereKey($ids)->get()->groupBy('status')->toArray();
        $this->assertCount(100, $grouped['active']);
        $this->assertSame([0], array_values(array_unique(array_column($grouped['active'], 'orders_count'))));
        $plain = Customer::whereKey([$ids[0]])->get()->each(fn ($customer) => $customer->setAppends([]));
        DB::enableQueryLog(); DB::flushQueryLog();
        $plainRows = $plain->toArray(); $plainQueries = DB::getQueryLog(); DB::disableQueryLog();
        $this->assertArrayNotHasKey('orders_count', $plainRows[0]);
        $this->assertCount(0, $plainQueries, 'Disabled appends must not introduce a count field or query');
    }

    public function test_graphql_fifteen_customers_stays_below_twenty_queries(): void
    {
        $tiers = $this->tiers();$tag = 'PERF-GQL-'.Str::random(8);
        for ($i = 0; $i < 15; $i++) Customer::create(['code' => $tag.$i, 'name' => $tag.$i, 'phone' => '0900000000', 'status' => 'active', 'vip_tier_id' => $tiers[0]->id]);
        $role = Role::create(['name' => $tag, 'key' => Str::lower($tag), 'permissions' => ['all']]);
        $actor = User::create(['name' => $tag, 'email' => Str::lower($tag).'@example.test', 'password' => 'not-used', 'role_id' => $role->id, 'status' => 'active']);
        app(CustomerVipReadContext::class)->invalidate();DB::enableQueryLog();DB::flushQueryLog();
        $r = $this->actingAs($actor, 'api')->postJson('/graphql', ['query' => 'query($filter:CustomerFilterInput){customers(first:15,page:1,filter:$filter){data{id orders_count next_vip_tier_name next_vip_threshold_vnd vip_progress_percent vipTier{id code}} paginatorInfo{total}}}', 'variables' => ['filter' => ['search' => $tag]]]);
        $queries = DB::getQueryLog();DB::disableQueryLog();
        $r->assertOk()->assertJsonMissingPath('errors')->assertJsonCount(15, 'data.customers.data');
        $this->assertLessThanOrEqual(20, count($queries));
        $this->assertLessThanOrEqual(3, count(array_filter($queries, fn ($q) => str_contains($q['query'], 'information_schema'))));
    }

    public function test_null_inactive_terminal_tiers_and_rounding_match_the_old_accessors(): void
    {
        $tiers = $this->tiers();
        foreach ([null, ...$tiers] as $tier) {
            foreach ([-100, 0, 1, 99, 100, 199, 200, 201, 399, 400, 999999] as $spend) {
                $customer = new Customer(['vip_qualified_spend_vnd' => $spend]);$customer->setRelation('vipTier', $tier);
                $expected = $this->legacy($customer);
                $this->assertSame($expected, ['next_vip_tier_name' => $customer->next_vip_tier_name,
                    'next_vip_threshold_vnd' => $customer->next_vip_threshold_vnd, 'vip_progress_percent' => $customer->vip_progress_percent]);
            }
        }
        $tiers[2]->forceFill(['minimum_spend_vnd' => 0])->save();
        $customer = new Customer(['vip_qualified_spend_vnd' => 1]);$customer->setRelation('vipTier', $tiers[0]);
        $this->assertSame($this->legacy($customer)['vip_progress_percent'], $customer->vip_progress_percent);
    }

    public function test_catalog_invalidates_on_policy_write_and_rollback_in_the_same_request(): void
    {
        $tiers = $this->tiers();$customer = new Customer(['vip_qualified_spend_vnd' => 100]);$customer->setRelation('vipTier', $tiers[0]);
        $this->assertSame($tiers[2]->name, $customer->next_vip_tier_name);
        DB::beginTransaction();
        try {
            $tiers[2]->forceFill(['is_active' => false])->save();
            $this->assertSame($tiers[3]->name, $customer->next_vip_tier_name);
        } finally { DB::rollBack(); }
        $this->assertSame($tiers[2]->name, $customer->next_vip_tier_name);
        $before = app(CustomerVipReadContext::class);
        $this->app->instance('request', Request::create('/another-qa-request'));
        $this->assertNotSame($before, app(CustomerVipReadContext::class));
    }

    public function test_manual_adjustment_and_order_count_remain_current(): void
    {
        $tiers = $this->tiers();$tag = 'PERF-ADJ-'.Str::random(8);
        $customer = Customer::create(['code' => $tag, 'name' => $tag, 'phone' => '0900000000', 'status' => 'active', 'vip_tier_id' => $tiers[0]->id]);
        $this->assertSame($tiers[2]->name, $customer->next_vip_tier_name);
        $changed = app(CustomerVipService::class)->adjustTier($customer, $tiers[2], 'QA performance parity');
        $this->assertSame($tiers[3]->name, $changed->next_vip_tier_name);
        $this->assertSame(0, $changed->orders_count);
        $this->assertDatabaseHas('customer_vip_histories', ['customer_id' => $customer->id, 'to_vip_tier_id' => $tiers[2]->id]);
    }

    public function test_missing_vip_schema_keeps_legacy_null_and_zero_without_relationship_query(): void
    {
        $this->assertApprovedMysqlTestConnection();app(CustomerVipReadContext::class)->invalidate();
        Schema::shouldReceive('hasTable')->once()->with('vip_tiers')->andReturn(false);
        $customer = new Customer(['vip_tier_id' => 123]);
        $this->assertNull($customer->next_vip_tier_name);$this->assertNull($customer->next_vip_threshold_vnd);$this->assertSame(0, $customer->vip_progress_percent);
    }
}
