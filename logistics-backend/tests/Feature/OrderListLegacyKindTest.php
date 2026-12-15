<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderListLegacyKindTest extends TestCase
{
    use DatabaseTransactions;

    private const LIST_QUERY = <<<'GRAPHQL'
        query Orders($filter: OrderFilterInput, $page: Int!) {
            orders(first: 1, page: $page, filter: $filter) {
                data { id service_order_kind }
                paginatorInfo { total }
            }
            orderStatusCounts(filter: $filter) { pending purchasing }
        }
        GRAPHQL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
    }

    public function test_legacy_orders_are_purchase_and_status_counts_use_all_filtered_rows(): void
    {
        $this->actingAs($this->staff(['orders.read']), 'api');
        $customer = Customer::create([
            'code' => 'OL'.Str::random(8),
            'name' => 'Order list QA',
            'phone' => '0900000061',
            'status' => 'active',
        ]);
        $legacy = $this->order($customer, null, 'pending');
        $purchase = $this->order($customer, 'purchase', 'purchasing');
        $consignment = $this->order($customer, 'consignment', 'waiting_cn_warehouse');
        $scope = ['customer_id' => (string) $customer->id];

        $all = $this->list($scope);
        $all->assertJsonPath('data.orders.paginatorInfo.total', 3)
            ->assertJsonCount(1, 'data.orders.data')
            ->assertJsonPath('data.orderStatusCounts', ['pending' => 1, 'purchasing' => 1]);

        $purchaseOnly = $scope + ['service_order_kind' => 'purchase'];
        $this->list($purchaseOnly)->assertJsonPath('data.orders.paginatorInfo.total', 2)
            ->assertJsonPath('data.orders.data.0.id', (string) $purchase->id);
        $this->list($purchaseOnly, 2)->assertJsonPath('data.orders.data.0.id', (string) $legacy->id)
            ->assertJsonPath('data.orders.data.0.service_order_kind', 'purchase')
            ->assertJsonPath('data.orderStatusCounts', ['pending' => 1, 'purchasing' => 1]);

        $this->list($scope + ['service_order_kind' => 'consignment'])
            ->assertJsonPath('data.orders.paginatorInfo.total', 1)
            ->assertJsonPath('data.orders.data.0.id', (string) $consignment->id)
            ->assertJsonPath('data.orders.data.0.service_order_kind', 'consignment')
            ->assertJsonPath('data.orderStatusCounts', ['pending' => 0, 'purchasing' => 0]);

        $this->list($scope + ['order_code' => $legacy->order_code])
            ->assertJsonPath('data.orders.paginatorInfo.total', 1)
            ->assertJsonPath('data.orderStatusCounts', ['pending' => 1, 'purchasing' => 0]);

        $this->assertNull($legacy->fresh()->getRawOriginal('service_order_kind'));
    }

    public function test_counts_and_list_respect_the_same_read_permission(): void
    {
        $this->actingAs($this->staff(['customers.read']), 'api');
        $this->postJson('/graphql', ['query' => '{ orderStatusCounts { pending purchasing } }'])
            ->assertOk()->assertJsonStructure(['errors']);
        $this->postJson('/graphql', ['query' => '{ orders(first: 1) { paginatorInfo { total } } }'])
            ->assertOk()->assertJsonStructure(['errors']);
    }

    private function list(array $filter, int $page = 1): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/graphql', [
            'query' => self::LIST_QUERY,
            'variables' => ['filter' => $filter, 'page' => $page],
        ])->assertOk()->assertJsonMissingPath('errors');
    }

    private function staff(array $permissions): User
    {
        $role = Role::create(['name' => 'Order list QA '.Str::random(8), 'permissions' => $permissions]);

        return User::create([
            'name' => 'Order list QA',
            'email' => Str::uuid().'@example.test',
            'password' => bcrypt('test-only'),
            'status' => 'active',
            'role_id' => $role->id,
        ]);
    }

    private function order(Customer $customer, ?string $kind, string $status): Order
    {
        $order = new Order([
            'order_code' => 'ORDER-QA-'.Str::random(12),
            'customer_id' => $customer->id,
            'status' => $status,
            'total_amount' => 0,
        ]);
        $order->forceFill(['service_order_kind' => $kind])->save();

        return $order;
    }
}
