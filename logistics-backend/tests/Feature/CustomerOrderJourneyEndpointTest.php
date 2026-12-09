<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerAccount, Order, CnPackage, CnWarehouse, OrderTracking};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerOrderJourneyEndpointTest extends TestCase
{
    use DatabaseTransactions;

    public function test_owner_gets_projection_without_foreign_conflicting_packages_or_private_notes(): void
    {
        $account = $this->account();
        $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
        $owned = $this->order($account->customer_id);
        $foreign = $this->order($this->account()->customer_id);
        $warehouse = CnWarehouse::query()->create(['code' => 'J'.Str::random(8), 'name' => 'Kho QA', 'address' => 'China', 'status' => 'active']);
        $tracking = OrderTracking::query()->create(['order_id' => $owned->id, 'tracking_number' => 'TRACK-QA-'.Str::random(8), 'status' => 'received']);
        $package = CnPackage::query()->create(['warehouse_id' => $warehouse->id, 'order_id' => $owned->id, 'order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number, 'status' => 'matched', 'received_at' => now(), 'note' => 'INTERNAL-PRIVATE-NOTE']);
        $conflicting = CnPackage::query()->create(['warehouse_id' => $warehouse->id, 'order_id' => $foreign->id, 'order_tracking_id' => $tracking->id, 'tracking_number' => 'FOREIGN-'.Str::random(8), 'status' => 'matched']);
        $publicCase = $this->supportCase($owned, null);
        $foreignCase = $this->supportCase($foreign, null);
        $incident = $this->supportCase($owned, 'incident:journey-'.Str::random(8));
        $publicAction = null;
        foreach ([[$publicCase, false], [$publicCase, true], [$foreignCase, false], [$incident, false]] as [$case, $internal]) {
            $action = \App\Models\CaseAction::query()->create(['support_case_id' => $case->id, 'action' => 'refund_execute', 'internal' => $internal, 'data' => ['secret' => 'PRIVATE-REFUND-DATA']]);
            if ($case->id === $publicCase->id && ! $internal) $publicAction = $action;
        }
        $response = $this->getJson('/customer-portal/orders/'.$owned->id.'/history')->assertOk()
            ->assertJsonPath('journey.order_id', $owned->id)->assertJsonPath('journey.version', 1);
        $this->assertSame([$package->id], array_column($response->json('journey.packages'), 'id'));
        $this->assertNotContains($conflicting->id, array_column($response->json('journey.packages'), 'id'));
        $this->assertStringNotContainsString('INTERNAL-PRIVATE-NOTE', $response->getContent());
        $this->assertStringNotContainsString('FOREIGN-', $response->getContent());
        $this->assertContains('cn_matched', array_column($response->json('journey.events'), 'type'));
        $this->assertNotContains('cn_received', array_column($response->json('journey.events'), 'type'));
        $refunds = collect($response->json('journey.events'))->where('type', 'refund_executed')->values();
        $this->assertCount(1, $refunds);
        $this->assertSame('case_actions:'.$publicAction->id.':refund_executed', $refunds[0]['id']);
        $this->assertStringNotContainsString('PRIVATE-REFUND-DATA', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson('/customer-portal/orders/'.$foreign->id.'/history')->assertNotFound();
    }

    public function test_guest_cannot_read_history(): void
    {
        $this->getJson('/customer-portal/orders/91/history')->assertUnauthorized();
    }

    private function account(): CustomerAccount
    {
        $customer = Customer::query()->create(['code' => 'J'.Str::random(10), 'name' => 'Khách QA lịch sử', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => Str::uuid().'@example.test', 'status' => 'active']);
        return CustomerAccount::query()->create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => 'Matkhauantoan123', 'status' => 'active', 'email_verified_at' => now()]);
    }

    private function supportCase(Order $order, ?string $source): \App\Models\SupportCase
    {
        return \App\Models\SupportCase::query()->create(['code' => 'JOURNEY-'.Str::random(8), 'type' => 'refund', 'category' => 'payment', 'customer_id' => $order->customer_id,
            'order_id' => $order->id, 'source_key' => $source, 'idempotency_key' => Str::uuid(), 'request_hash' => str_repeat('a', 64), 'title' => 'QA hoàn tiền', 'description' => 'QA fixture']);
    }

    private function order(int $customerId): Order
    {
        return Order::query()->create(['order_code' => 'REQ-JOURNEY-QA-'.Str::random(10), 'customer_id' => $customerId, 'status' => 'pending', 'total_amount' => 0]);
    }
}
