<?php

namespace Tests\Unit;

use App\Services\Orders\PurchaseCheckout;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class CustomerAddressWorkflowSafetyTest extends TestCase
{
    public function test_delivery_requires_an_address_but_confirmed_warehouse_pickup_does_not(): void
    {
        $rules = PurchaseCheckout::rules();
        $delivery = ['delivery_method' => 'delivery', 'collection_method' => 'prepaid'];
        $pickup = [
            'delivery_method' => 'pickup_at_warehouse', 'collection_method' => 'pickup',
            'vn_warehouse_id' => 5, 'warehouse_confirmed' => true,
        ];

        $this->assertTrue(Validator::make([], $rules)->errors()->has('customer_address_id'));
        $this->assertTrue(Validator::make($delivery, $rules)->errors()->has('customer_address_id'));
        $this->assertTrue(Validator::make($delivery + ['customer_address_id' => 10], $rules)->passes());
        $this->assertTrue(Validator::make($pickup, $rules)->passes());
        $this->assertTrue(Validator::make([...$pickup, 'warehouse_confirmed' => false], $rules)->errors()->has('warehouse_confirmed'));
    }

    public function test_migration_is_additive_and_enforces_one_default_per_customer(): void
    {
        $migration = file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_11_27_000054_add_customer_order_delivery_address_support.php');

        $this->assertStringContainsString("string('delivery_note', 500)", $migration);
        $this->assertStringContainsString('customer_addresses_one_default_unique', $migration);
        $this->assertStringNotContainsString('dropIfExists', $migration);
    }
}
