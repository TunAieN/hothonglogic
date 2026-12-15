<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ListPayloadPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_order_summary_aliases_and_fragments_keep_values_without_loading_unselected_detail_tables(): void
    {
        $this->assertApprovedMysqlTestConnection(); $tag = 'PERF-LIST-'.Str::random(8);
        $role = Role::create(['name' => $tag, 'key' => strtolower($tag), 'permissions' => ['orders.read', 'customers.read']]);
        $actor = User::create(['name' => $tag, 'email' => strtolower($tag).'@example.test', 'password' => 'not-used', 'role_id' => $role->id, 'status' => 'active']);
        $customer = Customer::create(['code' => $tag, 'name' => $tag, 'phone' => '0900000000']);
        for ($i = 0; $i < 15; $i++) Order::create(['order_code' => $tag.$i, 'customer_id' => $customer->id, 'product_total_vnd' => 1234 + $i, 'deposit_remaining_amount_vnd' => 234, 'status' => 'pending']);
        $expected = Order::where('customer_id', $customer->id)->latest('created_at')->latest('id')->limit(10)->get()->map(fn ($o) => [
            'id' => (string) $o->id, 'code' => $o->order_code, 'product_total_vnd' => (float) $o->product_total_vnd,
            'deposit_remaining_amount_vnd' => (float) $o->deposit_remaining_amount_vnd,
            'buyer' => ['id' => (string) $customer->id, 'name' => $customer->name],
        ])->all();
        DB::enableQueryLog(); DB::flushQueryLog();
        $r = $this->actingAs($actor, 'api')->postJson('/graphql', ['query' => 'query($filter:OrderFilterInput){ rows:orders(first:10,page:1,filter:$filter){data{...Summary}paginatorInfo{total}} } fragment Summary on Order { id code:order_code product_total_vnd deposit_remaining_amount_vnd buyer:customer{id name} }', 'variables' => ['filter' => ['customer_id' => (string) $customer->id]]]);
        $queries = DB::getQueryLog(); DB::disableQueryLog();
        $r->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.rows.paginatorInfo.total', 15);
        $this->assertEquals($expected, $r->json('data.rows.data'));
        foreach ($queries as $query) {
            foreach (['order_items', 'order_trackings', 'cn_packages', 'payment_vouchers', 'delivery_requests'] as $table) {
                $this->assertStringNotContainsString('`'.$table.'`', $query['query']);
            }
        }
        $this->assertLessThanOrEqual(8, count($queries));
        DB::enableQueryLog(); DB::flushQueryLog();
        $this->postJson('/graphql', ['query' => 'query($filter:CustomerFilterInput){customers(first:10,page:1,filter:$filter){data{id name}paginatorInfo{total}}}', 'variables' => ['filter' => ['search' => $tag]]])->assertOk()->assertJsonMissingPath('errors');
        $optionQueries = DB::getQueryLog(); DB::disableQueryLog();
        foreach ($optionQueries as $query) {
            $this->assertStringNotContainsString('information_schema', $query['query']);
            $this->assertStringNotContainsString('`vip_tiers`', $query['query']);
            $this->assertStringNotContainsString('`orders`', $query['query']);
        }
    }
}
