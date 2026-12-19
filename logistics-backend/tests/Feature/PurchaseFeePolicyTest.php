<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceCharge;
use App\Models\Role;
use App\Models\User;
use App\Services\Fees\PurchaseFeeCalculator;
use App\Services\Fees\PurchaseFeeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PurchaseFeePolicyTest extends TestCase
{
    use DatabaseTransactions;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $role = Role::create(['name' => 'Purchase fee QA '.uniqid(), 'permissions' => ['purchase_fees.read', 'purchase_fees.update', 'purchase_fees.publish', 'orders.read']]);
        $this->actor = User::create(['name' => 'Fee QA', 'email' => uniqid().'@fee.test', 'password' => 'password', 'role_id' => $role->id, 'status' => 'active']);
        Auth::login($this->actor);
        $this->actingAs($this->actor, 'api');
        config(['purchase_fees.enabled' => true]);
    }

    private function bands(): array
    {
        return [['amount_from_vnd' => 0, 'amount_to_vnd' => 2000000, 'percentage' => '3.0000'], ['amount_from_vnd' => 2000001, 'amount_to_vnd' => null, 'percentage' => '2.5000']];
    }

    private function card(): FeeRateCard
    {
        FeeRateCard::where('status', 'published')->update(['status' => 'retired']);
        $card = FeeRateCard::first()->replicate();
        $card->version = FeeRateCard::max('version') + 1;
        $card->status = 'published';
        $card->effective_from = now()->subDay();
        $card->save();
        foreach ($this->bands() as $i => $b) {
            $card->details()->create($b + ['sort_order' => $i]);
        }

return $card;
    }

    private function order(): Order
    {
        $customer = Customer::create(['code' => 'FEE-'.uniqid(), 'name' => 'Fee customer', 'phone' => '0900000000', 'status' => 'active']);
        $order = Order::create(['order_code' => 'FEE-'.uniqid(), 'customer_id' => $customer->id, 'created_by' => $this->actor->id, 'status' => 'pending', 'total_amount' => 400, 'product_total_vnd' => 1000000, 'product_total_cny' => 400, 'exchange_rate' => '2500.0000', 'exchange_rate_locked_at' => now()]);
        $order->items()->create(['product_name' => 'Shop A', 'product_link' => 'https://item.taobao.com/item.htm?id=123', 'price_cny' => 100, 'quantity' => 2, 'shop_id' => 'A', 'subtotal_vnd' => 500000]);
        $order->items()->create(['product_name' => 'Shop B', 'product_link' => 'https://item.taobao.com/item.htm?id=456', 'price_cny' => 200, 'quantity' => 1, 'shop_id' => 'B', 'subtotal_vnd' => 500000]);
        app(PurchaseFeeService::class)->enrollPurchase($order);

        return $order;
    }

    public function test_confirmation_is_idempotent_and_snapshot_survives_new_policy_and_disable(): void
    {
        $this->card();
        $order = $this->order();
        $fees = app(PurchaseFeeService::class);
        $first = DB::transaction(fn () => $fees->confirm($order));
        $this->assertSame(30000, $first->final_amount_vnd);
        $this->card();
        config(['purchase_fees.enabled' => false]);
        $this->assertSame($first->id, DB::transaction(fn () => $fees->confirm($order))->id);
        $this->assertSame(30000, $fees->forOrder($order)['final_amount_vnd']);
        $this->assertSame(1, OrderServiceCharge::where('order_id', $order->id)->count());
        $this->assertSame('400.00', $order->fresh()->total_amount);
        $this->assertSame(1000000, $order->fresh()->product_total_vnd);
    }

    public function test_legacy_and_consignment_and_disabled_intake_never_enroll(): void
    {
        $fees = app(PurchaseFeeService::class);
        $order = $this->order();
        $order->forceFill(['purchase_fee_eligible' => false, 'service_order_kind' => 'consignment'])->save();
        $this->assertNull($fees->confirm($order));
        $this->assertSame('not_applicable', $fees->forOrder($order)['status']);
        config(['purchase_fees.enabled' => false]);
        $fees->enrollPurchase($order);
        $this->assertFalse((bool) $order->fresh()->purchase_fee_eligible);
        $this->assertSame('disabled', $fees->quote(1000000)['status']);
    }

    public function test_missing_rate_card_blocks_confirmation(): void
    {
        FeeRateCard::where('status', 'published')->update(['status' => 'retired']);
        $order = $this->order();
        $this->expectException(HttpException::class);
        DB::transaction(fn () => app(PurchaseFeeService::class)->confirm($order));
    }

    public function test_unknown_price_blocks_confirmation(): void
    {
        $this->card();
        $order = $this->order();
        $order->items()->first()->update(['price_cny' => 0]);
        $this->expectException(HttpException::class);
        DB::transaction(fn () => app(PurchaseFeeService::class)->confirm($order));
    }

    public function test_confirmed_financial_change_is_blocked(): void
    {
        $this->card();
        $order = $this->order();
        DB::transaction(fn () => app(PurchaseFeeService::class)->confirm($order));
        $this->expectException(HttpException::class);
        $order->update(['product_total_vnd' => 2000000]);
    }

    public function test_invalid_tiers_are_rejected(): void
    {
        foreach ([[], [['amount_from_vnd' => 1, 'amount_to_vnd' => null, 'percentage' => 3]], [['amount_from_vnd' => 0, 'amount_to_vnd' => 5, 'percentage' => 3], ['amount_from_vnd' => 5, 'amount_to_vnd' => null, 'percentage' => 2]], [['amount_from_vnd' => 0, 'amount_to_vnd' => null, 'percentage' => '100.0001']], [['amount_from_vnd' => 0, 'amount_to_vnd' => null, 'percentage' => '-1']], [['amount_from_vnd' => '0.5', 'amount_to_vnd' => null, 'percentage' => 1]], [['amount_from_vnd' => 0, 'amount_to_vnd' => 50, 'percentage' => 1]]] as $bands) {
            try {
                app(PurchaseFeeCalculator::class)->validate($bands);
                $this->fail('Accepted invalid tiers');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
    }

    public function test_permissions_and_published_version_immutability_and_overlap(): void
    {
        $card = $this->card();
        $payload = ['name' => 'changed', 'id' => $card->id, 'effective_from' => now()->subDay()->toDateTimeString(), 'details' => $this->bands()];
        $this->postJson('/api/purchase-fees/save', $payload)->assertStatus(409);
        unset($payload['id']);
        $id = $this->postJson('/api/purchase-fees/save', $payload)->assertCreated()->json('id');
        $this->postJson('/api/purchase-fees/'.$id.'/transition', ['action' => 'publish'])->assertStatus(409);
        $this->actor->role->update(['permissions' => ['purchase_fees.read']]);
        $this->actor->unsetRelation('role');
        $this->postJson('/api/purchase-fees/'.$card->id.'/transition', ['action' => 'retire'])->assertForbidden();
        $this->postJson('/api/purchase-fees/save', $payload)->assertForbidden();
    }

    public function test_public_quote_recalculates_all_selected_products_and_missing_price_is_unknown(): void
    {
        $this->card();
        ExchangeRate::query()->update(['is_active' => false]);
        ExchangeRate::create(['from_currency' => 'CNY', 'to_currency' => 'VND', 'rate' => '2500.0000', 'effective_from' => now()->subDay(), 'is_active' => true, 'created_by' => $this->actor->id]);
        $this->postJson('/customer-portal/public-pricing/purchase-fee', ['items' => [['price_cny' => '100', 'quantity' => 2], ['price_cny' => '200', 'quantity' => 1]]])->assertOk()->assertJsonPath('product_total_vnd', 1000000)->assertJsonPath('purchase_fee.final_amount_vnd', 30000);
        $this->postJson('/customer-portal/public-pricing/purchase-fee', ['items' => [['price_cny' => null, 'quantity' => 2]]])->assertOk()->assertJsonPath('product_total_vnd', null)->assertJsonPath('purchase_fee.status', 'unavailable');
        ExchangeRate::query()->update(['is_active' => false]);
        $this->postJson('/customer-portal/public-pricing/purchase-fee', ['items' => [['price_cny' => '100', 'quantity' => 2]]])->assertOk()->assertJsonPath('product_total_vnd', null);
    }

    public function test_fee_report_keeps_accrual_separate_from_cash_and_net_profit(): void
    {
        $this->card();
        $order = $this->order();
        app(PurchaseFeeService::class)->confirm($order);
        $date = now('Asia/Bangkok')->toDateString();
        $url = '/api/purchase-fees/report?dateFrom='.$date.'&dateTo='.$date.'&customerId='.$order->customer_id;
        $this->getJson($url)->assertForbidden();
        $this->actor->role->update(['permissions' => ['revenue_report.read']]);
        $this->actor->unsetRelation('role');
        $result = $this->getJson($url)->assertOk()->assertJsonPath('cash_collected', null)->assertJsonPath('net_profit', null)->json();
        $this->assertSame(30000, (int) $result['totals']['incurred']);
        $this->assertSame(0, (int) $result['totals']['billed']);
        $this->assertSame(1, (int) $result['totals']['orders']);
        $this->assertSame($order->order_code, $result['details']['data'][0]['order_code']);
        $this->assertSame(30000, (int) $result['timeline'][0]['amount']);
    }

    public function test_cancellation_before_purchase_keeps_charge_history_and_cannot_reconfirm(): void
    {
        $this->card();
        $order = $this->order();
        $charge = app(PurchaseFeeService::class)->confirm($order);
        DB::transaction(fn () => $order->update(['status' => 'cancelled']));
        $this->assertSame('cancelled', $charge->fresh()->status);
        $this->assertSame(30000, $charge->fresh()->final_amount_vnd);
        $this->expectException(HttpException::class);
        app(PurchaseFeeService::class)->confirm($order->fresh());
    }

    public function test_cancellation_after_purchase_is_blocked_and_charge_is_preserved(): void
    {
        $this->card();
        $order = $this->order();
        $charge = app(PurchaseFeeService::class)->confirm($order);
        \App\Models\TaobaoPurchaseOrder::create(['order_id' => $order->id, 'external_order_code' => 'FEE-'.uniqid(), 'status' => 'confirmed']);
        try {
            DB::transaction(fn () => $order->update(['status' => 'cancelled']));
            $this->fail('Purchased order cancellation bypassed financial review');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame('confirmed', $charge->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_disabling_new_intake_does_not_hide_an_enrolled_order_quote(): void
    {
        $this->card();
        $order = $this->order();
        config(['purchase_fees.enabled' => false]);
        $this->assertSame('estimated', app(PurchaseFeeService::class)->forOrder($order)['status']);
        $this->assertSame('disabled', app(PurchaseFeeService::class)->quote(1000000)['status']);
    }

    public function test_progressive_quote_confirmation_and_version_conflict(): void
    {
        $service = app(PurchaseFeeService::class);
        $this->card();
        $order = $this->order();
        $order->forceFill(['product_total_vnd'=>5000000, 'product_total_cny'=>2000])->save();
        $order->items()->update(['price_cny'=>1000,'quantity'=>1,'subtotal_vnd'=>2500000]);
        $old = $service->forOrder($order);
        $card = $this->card();
        DB::table('fee_rate_cards')->where('id',$card->id)->update(['calculation_method'=>'progressive_tier']);
        $fee = $service->forOrder($order);
        $this->assertSame(135000, $fee['final_amount_vnd']);
        $this->postJson('/api/purchase-fees/preview', ['card_id'=>$card->id,'base_amount_vnd'=>5000000])
            ->assertOk()->assertJsonPath('gross_amount_vnd',135000)->assertJsonPath('tiers.1.portion_vnd',3000000);
        foreach ([null, $old['quote_token'], $service->quote(5000001)['quote_token']] as $token) {
            try {
                $service->confirm($order,$token);
                $this->fail('Stale quote accepted');
            } catch (HttpException $e) {
                $this->assertSame(409,$e->getStatusCode());
            }
        }
        $charge = $service->confirm($order,$fee['quote_token']);
        $this->assertSame(135000,$charge->final_amount_vnd);
        $this->assertNull($charge->percentage);
        $this->assertSame(75000,$charge->calculation_snapshot['tiers'][1]['fee_vnd']);
        $this->card();
        $this->assertSame($charge->id,$service->confirm($order,$fee['quote_token'])->id);
        $this->assertSame(135000,$service->forOrder($order)['final_amount_vnd']);
        $this->assertSame(135000,(int)$service->forVoucher([$order->id,$order->id],true)['purchase_fee_total']);
        $date = now('Asia/Bangkok')->toDateString();
        $this->actor->role->update(['permissions'=>['revenue_report.read']]);
        $this->actor->unsetRelation('role');
        $result=$this->getJson('/api/purchase-fees/report?dateFrom='.$date.'&dateTo='.$date.'&customerId='.$order->customer_id)->assertOk();
        $this->assertSame(135000,(int)$result->json('totals.incurred'));
    }

    public function test_rejects_reordered_bands(): void
    {
        $this->expectException(HttpException::class);
        app(PurchaseFeeCalculator::class)->calculate(1,array_reverse($this->bands()),'progressive_tier');
    }
}
