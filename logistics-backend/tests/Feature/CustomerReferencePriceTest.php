<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\VnWarehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerReferencePriceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        Config::set('business.writes_enabled', true);
        $customer = Customer::create(['code' => 'KH'.Str::upper(Str::random(8)), 'name' => 'Reference QA',
            'phone' => '+849'.random_int(10000000, 99999999), 'email' => Str::uuid().'@example.test', 'status' => 'active']);
        $account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email,
            'phone_e164' => $customer->phone, 'password' => 'ReferenceQa123!', 'status' => 'active', 'email_verified_at' => now()]);
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
    }

    private function payload(): array
    {
        $warehouse = VnWarehouse::create(['code' => 'QA-'.Str::upper(Str::random(8)), 'name' => 'Reference QA', 'address' => 'QA']);
        $warehouse->forceFill(['status' => 'active'])->save();
        return ['idempotency_key' => (string) Str::uuid(), 'delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'prepaid',
            'vn_warehouse_id' => $warehouse->id, 'warehouse_confirmed' => true,
            'items' => [['local_item_id' => 'qa-'.Str::uuid(), 'platform' => 'Taobao',
                'product_url' => 'https://item.taobao.com/item.htm?id=1097328143858&skuId=6321264759719',
                'title' => 'Reference only', 'sku_id' => '6321264759719', 'selected_attributes' => ['香味' => '2块装升级装'],
                'quantity' => 2, 'reference_price_cny' => 1.71, 'reference_price_source' => 'extension', 'sku_required' => true]]];
    }

    public static function forgedFields(): array
    {
        return [['status', 'purchasing'], ['approved_by', 1], ['exchange_rate_locked_at', '2026-12-12'],
            ['exchange_rate', 1], ['deposit_percent', 0], ['deposit_amount_vnd', 1], ['product_total_vnd', 1]];
    }

    #[DataProvider('forgedFields')]
    public function test_api_rejects_customer_financial_authority_fields(string $field, mixed $value): void
    {
        $payload = $this->payload();
        $payload[$field] = $value;
        $this->postJson('/customer-portal/purchase-requests', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_api_rejects_official_item_price_and_fake_verification(): void
    {
        $payload = $this->payload();
        $payload['items'][0] += ['price_cny' => 0.01, 'price_verified' => true];
        $this->postJson('/customer-portal/purchase-requests', $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.price_cny', 'items.0.price_verified']);
    }

    public function test_tampered_storage_or_extension_claim_cannot_create_a_payable_price(): void
    {
        $payload = $this->payload();
        $payload['items'][0]['reference_price_cny'] = 0.01; // DevTools/localStorage/API are equally untrusted.
        $payload['items'][0]['price_status'] = 'verified'; // Existing 1688 quote metadata cannot authorize billing.
        $response = $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated()
            ->assertJsonPath('order.status', 'pending')->assertJsonPath('order.items.0.price_authority', 'reference_only')
            ->assertJsonPath('order.items.0.reference_price_source', 'extension');
        $order = Order::findOrFail($response->json('order.id'));
        $this->assertNull($order->exchange_rate_locked_at);
        $this->assertNull($order->approved_by);
        $this->assertSame(0, (int) $order->product_total_vnd);
        $this->assertSame(0, (int) $order->deposit_amount_vnd);
        $this->assertDatabaseMissing('payment_voucher_items', ['reference_type' => 'Order', 'reference_id' => $order->id]);
        $this->assertDatabaseMissing('order_service_charges', ['order_id' => $order->id, 'status' => 'confirmed']);
    }

    public function test_manual_reference_source_stays_separate_and_unknown_price_stays_null(): void
    {
        $payload = $this->payload();
        $payload['items'][0]['reference_price_cny'] = null;
        $payload['items'][0]['reference_price_source'] = 'customer';
        $payload['items'][0]['product_note'] = "Khách nhập tay\nGiá tham khảo - nguồn khai báo: extension";
        $this->postJson('/customer-portal/purchase-requests', $payload)->assertCreated()
            ->assertJsonPath('order.items.0.reference_price_source', 'customer')
            ->assertJsonPath('order.items.0.price_cny', null)->assertJsonPath('order.items.0.reference_subtotal_cny', null)
            ->assertJsonPath('order.items.0.price_authority', 'reference_only');
    }
}
