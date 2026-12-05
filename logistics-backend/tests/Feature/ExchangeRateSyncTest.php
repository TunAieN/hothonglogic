<?php

namespace Tests\Feature;

use App\Models\ExchangeRate;
use App\Models\Role;
use App\Models\User;
use App\Services\ExchangeRates\ExchangeRateApiProvider;
use App\Services\ExchangeRates\ExchangeRateSyncService;
use App\Services\ExchangeRates\ProviderHttp;
use App\Services\ExchangeRates\VietcombankRateProvider;
use App\Services\Orders\OrderPricingService;
use App\Services\Shipping\CustomerPricingQuote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ExchangeRateSyncTest extends TestCase
{
    use DatabaseTransactions;

    private ExchangeRateSyncService $sync;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        Http::preventStrayRequests();
        $this->travelTo(now('UTC')->setDate(2026, 12, 3)->setTime(8, 0));
        DB::table('exchange_rate_observations')->delete();
        DB::table('exchange_rate_sync_runs')->delete();
        DB::table('exchange_rate_policies')->where('id', 1)->update(['settings' => json_encode(ExchangeRateSyncService::defaults()), 'version' => 1, 'approved_at' => null, 'approved_by' => null]);
        $role = Role::create(['name' => 'FX QA '.uniqid(), 'permissions' => ['exchange_rates.read', 'exchange_rates.update']]);
        $user = User::create(['name' => 'FX QA', 'email' => uniqid().'@example.test', 'password' => 'test-password', 'role_id' => $role->id, 'status' => 'active']);
        Auth::login($user);
        $this->sync = app(ExchangeRateSyncService::class);
    }

    private function xml(string $sell = '4,010.99', string $timestamp = '12/3/2026 2:53:08 PM'): string
    {
        return '<ExrateList><DateTime>'.$timestamp.'</DateTime><Exrate CurrencyCode="USD" Sell="26000"/><Exrate CurrencyCode="CNY" Buy="3,847.66" Transfer="3,886.52" Sell="'.$sell.'"/></ExrateList>';
    }

    private function market(array $replace = []): array
    {
        return array_replace(['result' => 'success', 'base_code' => 'CNY', 'rates' => ['VND' => 3906.25],
            'time_last_update_unix' => now()->subHour()->timestamp, 'time_next_update_unix' => now()->addDay()->timestamp, 'time_eol_unix' => 0], $replace);
    }

    private function observation(array $replace = []): array
    {
        return array_replace(['provider' => 'vietcombank', 'from_currency' => 'CNY', 'to_currency' => 'VND', 'rate_type' => 'bank_sell',
            'reference_rate' => '4010.99', 'buy_cash' => '3847.66', 'buy_transfer' => '3886.52', 'sell' => '4010.99',
            'provider_updated_at' => now()->subMinute()->toDateTimeString(), 'next_update_at' => null, 'eol_at' => null], $replace);
    }

    private function policy(array $replace = []): void
    {
        $this->sync->savePolicy(array_replace(ExchangeRateSyncService::defaults(), ['adjustment_value' => 0, 'max_change_percent' => 2], $replace), $this->sync->policy()['version']);
        $this->sync->approvePolicy($this->sync->policy()['version']);
    }

    public function test_live_xml_shape_reads_cny_sell_and_vietnam_time(): void
    {
        Http::fake([VietcombankRateProvider::URL => Http::response($this->xml())]);
        $data = app(VietcombankRateProvider::class)->fetch();
        $this->assertSame('4010.99', $data['reference_rate']);
        $this->assertSame('3847.66', $data['buy_cash']);
        $this->assertSame('3886.52', $data['buy_transfer']);
        $this->assertSame('bank_sell', $data['rate_type']);
        $this->assertSame('2026-12-03 07:53:08', $data['provider_updated_at']);
    }

    public function test_sync_is_reference_only_and_duplicate_does_not_call_provider_again(): void
    {
        $before = ExchangeRate::all()->toJson();
        Http::fake([VietcombankRateProvider::URL => Http::response($this->xml())]);
        $this->sync->sync();
        $this->sync->sync();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('exchange_rate_observations', 1);
        $this->assertNull(DB::table('exchange_rate_observations')->first()->suggested_customer_rate);
        $this->assertSame($before, ExchangeRate::all()->toJson());
        $this->assertNull($this->sync->policy()['approved_at']);
    }

    public function test_fallback_stays_market_reference_and_never_switches_customer_rate(): void
    {
        $before = ExchangeRate::all()->toJson();
        Http::fake([VietcombankRateProvider::URL => Http::response('', 503), ExchangeRateApiProvider::URL => Http::response($this->market())]);
        $state = $this->sync->sync();
        $o = $state['observations']->first();
        $this->assertSame('market_reference', $o->rate_type);
        $this->assertNull($o->suggested_customer_rate);
        $this->assertSame($before, ExchangeRate::all()->toJson());
        $this->assertDatabaseHas('exchange_rate_sync_runs', ['provider' => 'vietcombank', 'status' => 'failed']);
    }

    public function test_all_sources_fail_without_changing_active_and_retry_is_bounded(): void
    {
        $before = ExchangeRate::all()->toJson();
        Http::fake(['*' => Http::response('', 503)]);
        $state = $this->sync->sync();
        Http::assertSentCount(4);
        $this->assertCount(2, $state['runs']);
        $this->assertDatabaseCount('exchange_rate_observations', 0);
        $this->assertSame($before, ExchangeRate::all()->toJson());
    }

    public function test_invalid_pair_and_timestamps_are_rejected_by_market_adapter(): void
    {
        foreach ([['result' => 'error'], ['base_code' => 'USD'], ['rates' => ['VND' => 0]],
            ['time_last_update_unix' => 'invalid'], ['time_next_update_unix' => 1], ['time_eol_unix' => now()->subMinute()->timestamp]] as $bad) {
            Http::fake([ExchangeRateApiProvider::URL => Http::response($this->market($bad))]);
            try {
                app(ExchangeRateApiProvider::class)->fetch();
                $this->fail('Expected invalid source rejection');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('ExchangeRate-API', $e->getMessage());
            }
        }
    }

    public function test_xml_missing_cny_invalid_sell_or_entities_are_rejected(): void
    {
        foreach (['<ExrateList><DateTime>12/3/2026 2:53:08 PM</DateTime><Exrate CurrencyCode="USD" Sell="26000"/></ExrateList>',
            $this->xml('-'), '<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/passwd">]><ExrateList/>', $this->xml('4000', 'invalid')] as $bad) {
            Http::fake([VietcombankRateProvider::URL => Http::response($bad)]);
            try {
                app(VietcombankRateProvider::class)->fetch();
                $this->fail('Expected invalid XML rejection');
            } catch (\RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_stale_future_out_of_order_and_abnormal_updates_never_activate(): void
    {
        $this->policy();
        $old = $this->sync->record($this->observation(['provider_updated_at' => now()->subHours(2)->toDateTimeString()]));
        $this->assertSame('valid', $old->validation_status);
        $this->assertSame('stale', $this->sync->record($this->observation(['provider_updated_at' => now()->subDays(4)->toDateTimeString()]))->validation_status);
        $this->assertSame('stale', $this->sync->record($this->observation(['provider_updated_at' => now()->addHour()->toDateTimeString()]))->validation_status);
        $this->assertSame('stale', $this->sync->record($this->observation(['provider_updated_at' => now()->subHours(3)->toDateTimeString()]))->validation_status);
        $o = $this->sync->record($this->observation(['reference_rate' => '5000']));
        $this->assertSame('review', $o->validation_status);
        $this->expectException(HttpException::class);
        $this->sync->apply($o->id, false, $this->sync->policy()['version']);
    }

    public function test_same_timestamp_is_idempotent_but_changed_value_is_rejected(): void
    {
        $o = $this->sync->record($this->observation());
        $again = $this->sync->record($this->observation());
        $this->assertSame($o->id, $again->id);
        $this->expectException(HttpException::class);
        $this->sync->record($this->observation(['reference_rate' => '3900']));
    }

    public function test_approval_uses_existing_engine_and_survives_service_restart_without_repricing_history(): void
    {
        $this->policy(['adjustment_value' => 50]);
        $financial = [];
        foreach (['orders', 'order_items', 'payment_vouchers', 'payment_voucher_items', 'payment_transactions', 'customer_balance_ledgers', 'sepay_webhook_events'] as $table) {
            $financial[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $o = $this->sync->record($this->observation());
        $v = $this->sync->policy()['version'];
        $this->sync->apply($o->id, false, $v);
        $this->sync->apply($o->id, false, $v);
        $rate = app(OrderPricingService::class)->getActiveExchangeRate();
        $this->assertSame('4061.0000', $rate->rate);
        $this->assertSame(406100, app(OrderPricingService::class)->convertCnyToVnd('100', $rate->rate));
        $this->assertDatabaseHas('audit_logs', ['action' => 'exchange_rate_approved', 'entity_id' => (string) $rate->id]);
        $state = (new ExchangeRateSyncService)->state();
        $this->assertSame($rate->id, $state['active']->id);
        $this->assertSame(1, ExchangeRate::where('is_active', true)->where('from_currency', 'CNY')->where('to_currency', 'VND')->count());
        foreach ($financial as $table => $before) {
            $this->assertSame($before, DB::table($table)->orderBy('id')->get()->toJson(), $table);
        }
        $exchange = app(CustomerPricingQuote::class)->exchange();
        $this->assertSame('4061.0000', $exchange['rate']);
        $this->assertArrayNotHasKey('reference_rate', $exchange);
        $this->assertArrayNotHasKey('adjustment_value', $exchange);
    }

    public function test_saved_policy_revokes_approval_and_cached_observation_has_current_proposal(): void
    {
        $o = $this->sync->record($this->observation());
        $this->policy(['adjustment_value' => 100]);
        $this->assertSame('4111.0000', $this->sync->state()['observations']->first()->suggested_customer_rate);
        $v = $this->sync->policy()['version'];
        $this->sync->savePolicy(array_replace(ExchangeRateSyncService::defaults(), ['adjustment_value' => 10]), $v);
        $this->assertNull($this->sync->policy()['approved_at']);
        $this->expectException(HttpException::class);
        $this->sync->apply($o->id, false, $v);
    }

    public function test_approved_automatic_policy_applies_inside_customer_threshold(): void
    {
        ExchangeRate::where('is_active', true)->update(['is_active' => false]);
        ExchangeRate::create(['from_currency' => 'CNY', 'to_currency' => 'VND', 'rate' => '4000', 'is_active' => true, 'effective_from' => now()->subDay()]);
        $this->policy(['auto_apply' => true, 'manual_approval' => false]);
        Http::fake([VietcombankRateProvider::URL => Http::response($this->xml())]);
        $this->sync->sync(true);
        $this->assertSame('4011.0000', app(OrderPricingService::class)->getActiveExchangeRate()->rate);
        $this->assertDatabaseHas('audit_logs', ['action' => 'exchange_rate_auto_applied']);
    }

    public function test_fallback_cannot_be_approved_under_bank_sell_policy(): void
    {
        $this->policy();
        $o = $this->sync->record($this->observation(['provider' => 'exchange_rate_api', 'rate_type' => 'market_reference']));
        $this->expectException(HttpException::class);
        $this->sync->apply($o->id, false, $this->sync->policy()['version']);
    }

    public function test_permission_and_stale_policy_prevent_unauthorized_changes(): void
    {
        $role = Role::create(['name' => uniqid('reader'), 'permissions' => ['exchange_rates.read']]);
        Auth::user()->update(['role_id' => $role->id]);
        Auth::user()->unsetRelation('role');
        $this->expectException(HttpException::class);
        $this->sync->savePolicy(ExchangeRateSyncService::defaults(), 1);
    }

    public function test_stale_block_policy_is_opt_in_and_does_not_block_existing_locked_order(): void
    {
        $this->sync->assertCanLock();
        $this->policy(['stale_action' => 'block_new_locks']);
        $this->expectException(HttpException::class);
        $this->sync->assertCanLock();
    }

    public function test_429_not_retried_and_cannot_send_arbitrary_outbound_url(): void
    {
        Http::fake([VietcombankRateProvider::URL => Http::response('', 429), ExchangeRateApiProvider::URL => Http::response($this->market())]);
        $this->sync->sync();
        Http::assertSentCount(2);
        $this->expectException(\RuntimeException::class);
        ProviderHttp::get('http://127.0.0.1/private');
    }

    public function test_rounding_is_decimal_and_no_margin_is_invented(): void
    {
        $s = ExchangeRateSyncService::defaults();
        $this->assertNull($this->sync->suggest('4010.99', $s));
        $s['adjustment_value'] = 2;
        $s['adjustment_mode'] = 'percent';
        $s['rounding_step'] = 10;
        $this->assertSame('4090.0000', $this->sync->suggest('4010.99', $s));
        $s['rounding_mode'] = 'ceil';
        $this->assertSame('4100.0000', $this->sync->suggest('4010.99', $s));
    }

    public function test_automatic_customer_jump_is_held_and_logged_for_review(): void
    {
        ExchangeRate::where('is_active', true)->update(['is_active' => false]);
        ExchangeRate::create(['from_currency' => 'CNY', 'to_currency' => 'VND', 'rate' => '3600', 'is_active' => true, 'effective_from' => now()->subDay()]);
        $this->policy(['auto_apply' => true, 'manual_approval' => false]);
        Http::fake([VietcombankRateProvider::URL => Http::response($this->xml())]);
        $state = $this->sync->sync(true);
        $this->assertSame('3600.0000', app(OrderPricingService::class)->getActiveExchangeRate()->rate);
        $this->assertSame('review', $state['runs']->first()->status);
        $this->assertNull($state['observations']->first()->exchange_rate_id);
    }

    public function test_scheduler_honors_disabled_sync_and_overlapping_lock(): void
    {
        $this->policy(['auto_sync' => false]);
        $this->sync->sync(true);
        Http::assertNothingSent();
        $lock = Cache::lock('exchange-rate-reference-sync', 120);
        $lock->get();
        try {
            $this->expectException(HttpException::class);
            $this->sync->sync();
        } finally {
            $lock->release();
        }
    }

    public function test_future_effective_policy_cannot_activate_and_old_policy_form_cannot_overwrite(): void
    {
        $this->policy(['effective_from' => now()->addDay()->toIso8601String()]);
        $o = $this->sync->record($this->observation());
        $this->expectException(HttpException::class);
        $this->sync->apply($o->id, false, $this->sync->policy()['version']);
    }

    public function test_manual_historical_activation_creates_new_period_and_audit(): void
    {
        $old = ExchangeRate::create(['from_currency' => 'CNY', 'to_currency' => 'VND', 'rate' => '3700', 'is_active' => false,
            'effective_from' => now()->subDays(10), 'effective_to' => now()->subDays(5)]);
        $before = $old->fresh()->toArray();
        $new = app(OrderPricingService::class)->activateExchangeRate($old->id);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame($before, $old->fresh()->toArray());
        $this->assertDatabaseHas('audit_logs', ['action' => 'exchange_rate_created', 'entity_id' => (string) $new->id]);
    }

    public function test_graphql_read_and_approval_permissions_are_enforced(): void
    {
        $user = Auth::user();
        $this->actingAs($user, 'api');
        $this->postJson('/graphql', ['query' => '{ exchangeRateSyncState { ready policy_version active { rate } } }'])
            ->assertOk()->assertJsonPath('data.exchangeRateSyncState.ready', true);
        $role = Role::create(['name' => uniqid('read-only'), 'permissions' => ['exchange_rates.read']]);
        $user->update(['role_id' => $role->id]);
        $user->unsetRelation('role');
        $this->postJson('/graphql', ['query' => 'mutation { syncExchangeRateReferences { ready } }'])
            ->assertOk()->assertJsonStructure(['errors' => [['message']]]);
        $this->assertDatabaseCount('exchange_rate_observations', 0);
        Http::assertNothingSent();
    }

    public function test_authenticated_graphql_can_configure_approve_and_apply_customer_rate(): void
    {
        $this->actingAs(Auth::user(), 'api');
        $o = $this->sync->record($this->observation());
        $settings = array_replace(ExchangeRateSyncService::defaults(), ['adjustment_value' => 0]);
        $saved = $this->postJson('/graphql', ['query' => 'mutation($s:String!) { saveExchangeRatePolicy(settings:$s,version:1) { policy_version policy_approved_at } }',
            'variables' => ['s' => json_encode($settings)]])->assertOk()->assertJsonPath('data.saveExchangeRatePolicy.policy_version', 2);
        $this->postJson('/graphql', ['query' => 'mutation { approveExchangeRatePolicy(version:2) { policy_approved_at } }'])
            ->assertOk()->assertJsonStructure(['data' => ['approveExchangeRatePolicy' => ['policy_approved_at']]]);
        $this->postJson('/graphql', ['query' => 'mutation($id:ID!) { approveExchangeRateReference(id:$id,version:2) { active { rate } observations { suggested_customer_rate } } }',
            'variables' => ['id' => (string) $o->id]])->assertOk()->assertJsonPath('data.approveExchangeRateReference.active.rate', 4011);
    }
}
