<?php

namespace Tests\Feature;

use App\GraphQL\Resolvers\SepayReconciliationResolver;
use App\Models\Customer;
use App\Models\CustomerPaymentIntent;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SepayWebhookEvent;
use App\Models\User;
use App\Services\Payments\SepayWebhookService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SepayReconciliationDashboardTest extends TestCase
{
    use DatabaseTransactions;

    private string $prefix;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $this->prefix = 'RECON-'.uniqid();
        $this->customer = Customer::create(['code' => $this->prefix, 'name' => $this->prefix.' customer', 'phone' => '0900000000']);
    }

    private function event(array $extra = []): SepayWebhookEvent
    {
        $event = (new SepayWebhookEvent)->forceFill(array_replace([
            'provider_transaction_id' => $this->prefix.'-'.uniqid(), 'payload_hash' => str_repeat('a', 64),
            'payload' => [], 'reference' => $this->prefix, 'status' => 'processed', 'amount_vnd' => 100,
            'created_at' => '2026-11-30 18:00:00', 'occurred_at' => '2026-11-29 18:00:00',
            'account_number' => '123456789', 'processing_history' => [],
        ], $extra));
        $event->save();
        return $event;
    }

    private function filter(array $extra = []): array
    {
        return ['filter' => array_replace(['reference' => $this->prefix], $extra)];
    }

    private function reader(array $permissions = ['payments.read']): void
    {
        $role = Role::create(['name' => $this->prefix.' reader '.uniqid(), 'permissions' => $permissions]);
        $this->actingAs(User::create(['name' => 'Anonymous reconciliation reader', 'email' => uniqid().'@example.test',
            'password' => 'password', 'role_id' => $role->id, 'status' => 'active']), 'api');
    }

    private function intent(string $type, ?PaymentVoucher $voucher = null): CustomerPaymentIntent
    {
        return CustomerPaymentIntent::create(['customer_id' => $this->customer->id, 'type' => $type, 'provider' => 'sepay',
            'reference' => $this->prefix.'-'.uniqid(), 'amount_vnd' => 100, 'idempotency_key' => uniqid(),
            'status' => 'pending', 'expires_at' => now()->addHour(), 'payment_voucher_id' => $voucher?->id]);
    }

    public function test_summary_counts_all_pages_once_without_touching_financial_records(): void
    {
        for ($i = 0; $i < 25; $i++) $this->event();
        $this->event(['status' => 'retryable_failed', 'amount_vnd' => 200]);
        $this->event(['status' => 'retryable_failed', 'amount_vnd' => 200]);
        $this->event(['status' => 'received', 'amount_vnd' => 0]);
        $this->event(['status' => 'processing', 'amount_vnd' => 300]);
        $this->event(['status' => 'reconciliation_needed', 'amount_vnd' => null]);
        $counts = [DB::table('payment_transactions')->count(), DB::table('customer_balance_ledgers')->count()];
        $resolver = app(SepayReconciliationResolver::class);
        $summary = $resolver->summary(null, $this->filter());
        $this->assertSame(30, $summary['total_count']);
        $this->assertSame('3200', $summary['total_amount']);
        $this->assertSame('2500', $summary['processed_amount']);
        $this->assertSame(25, $summary['processed_count']);
        $this->assertSame(1, $summary['review_count']);
        $this->assertSame(1, $summary['received_count']);
        $this->assertSame(1, $summary['processing_count']);
        $this->assertSame(2, $summary['failed_count']);
        $this->assertSame(3, $summary['retryable_count']);
        $this->assertCount(20, $resolver->list(null, $this->filter())->paginate(20)->items());
        $this->assertSame($counts, [DB::table('payment_transactions')->count(), DB::table('customer_balance_ledgers')->count()]);
        $this->assertSame(30, $resolver->list(null, $this->filter())->count());
        $this->assertSame(2, $resolver->summary(null, $this->filter(['status' => 'retryable_failed']))['total_count']);
    }

    public function test_filters_share_receipt_time_and_real_database_sort_and_pagination(): void
    {
        $first = $this->event(['amount_vnd' => 700]);
        $second = $this->event(['amount_vnd' => 300]);
        $this->event(['created_at' => '2026-11-29 18:00:00']);
        $resolver = app(SepayReconciliationResolver::class);
        $args = $this->filter(['date_from' => '2026-11-30 17:00:00', 'date_to' => '2026-12-01 16:59:59', 'sort_by' => 'amount_vnd', 'sort_direction' => 'asc']);
        $this->assertSame([$second->id, $first->id], $resolver->list(null, $args)->pluck('id')->all());
        $this->assertSame(2, $resolver->summary(null, $args)['total_count']);
        $this->assertSame($first->id, $resolver->list(null, $args)->paginate(1, ['*'], 'page', 2)->items()[0]->id);
    }

    public function test_linked_context_classifies_deposit_wallet_and_unknown_without_guessing(): void
    {
        $voucher = PaymentVoucher::create(['voucher_code' => $this->prefix.'-PV', 'voucher_type' => 'deposit', 'customer_id' => $this->customer->id,
            'status' => 'waiting_payment', 'total_amount' => 100, 'paid_amount' => 0]);
        $deposit = $this->event(['payment_intent_id' => $this->intent('voucher_payment', $voucher)->id]);
        $wallet = $this->event(['payment_intent_id' => $this->intent('wallet_topup')->id]);
        $unknown = $this->event();
        $unsupported = $this->event(['payment_intent_id' => $this->intent('unsupported')->id]);
        $resolver = app(SepayReconciliationResolver::class);
        $this->assertSame('deposit', $resolver->context($deposit)['transaction_type']);
        $this->assertSame($voucher->voucher_code, $resolver->context($deposit)['voucher_code']);
        $this->assertSame('wallet_topup', $resolver->context($wallet)['transaction_type']);
        $this->assertNull($resolver->context($unknown)['customer_name']);
        $this->assertNull($resolver->context($unknown)['voucher_code']);
        $this->assertSame('•••• 6789', $resolver->context($unknown)['masked_account']);
        foreach (['deposit' => [$deposit->id], 'wallet_topup' => [$wallet->id], 'unknown' => [$unsupported->id, $unknown->id], 'voucher_payment' => []] as $type => $ids) {
            $args = $this->filter(['transaction_type' => $type]);
            $this->assertSame($ids, $resolver->list(null, $args)->pluck('id')->all());
            $this->assertSame(count($ids), $resolver->summary(null, $args)['total_count']);
        }
        $this->assertSame(3, $resolver->summary(null, ['filter' => ['reference' => $this->customer->name]])['total_count']);
    }

    public function test_graphql_summary_and_context_require_payment_read_permission(): void
    {
        $event = $this->event();
        $query = 'query($filter: SepayWebhookEventFilterInput) { sepayReconciliationSummary(filter:$filter) { total_count total_amount } sepayWebhookEvents(first:20,filter:$filter) { data { id context { transaction_type customer_name voucher_code masked_account } } } }';
        $variables = $this->filter();
        $this->reader([]);
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonStructure(['errors']);
        $this->reader();
        $response = $this->postJson('/graphql', compact('query', 'variables'))->assertJsonMissingPath('errors');
        $response->assertJsonPath('data.sepayReconciliationSummary.total_count', 1)
            ->assertJsonPath('data.sepayWebhookEvents.data.0.id', (string) $event->id)
            ->assertJsonPath('data.sepayWebhookEvents.data.0.context.customer_name', null);
    }

    public function test_retry_requires_confirm_permission_and_processed_or_review_events_are_rejected(): void
    {
        $event = $this->event(['status' => 'received']);
        $query = 'mutation($id:ID!) { retrySepayWebhookEvent(id:$id) { id status } }';
        $variables = ['id' => (string) $event->id];
        $service = \Mockery::mock(SepayWebhookService::class);
        $service->shouldNotReceive('processEvent');
        $this->app->instance(SepayWebhookService::class, $service);
        $this->reader();
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonStructure(['errors']);
        $this->reader(['payments.read', 'payments.confirm']);
        foreach (['processed', 'reconciliation_needed', 'processing'] as $status) {
            $event->update(['status' => $status]);
            $this->postJson('/graphql', compact('query', 'variables'))->assertJsonStructure(['errors']);
            $this->assertSame($status, $event->fresh()->status);
        }
    }

    public function test_retry_preserves_backend_outcome_and_existing_audit_logging(): void
    {
        $this->reader(['payments.read', 'payments.confirm']);
        foreach (['received', 'retryable_failed'] as $status) {
            $event = $this->event(['status' => $status]);
            $service = \Mockery::mock(SepayWebhookService::class);
            $service->shouldReceive('processEvent')->once()->with($event->id, true)->andReturn($event);
            $this->app->instance(SepayWebhookService::class, $service);
            $this->app->forgetInstance(SepayReconciliationResolver::class);
            $result = app(SepayReconciliationResolver::class)->retry(null, ['id' => $event->id]);
            $this->assertSame($status, $result->status);
            $this->assertDatabaseHas('audit_logs', ['action' => 'retry_sepay_webhook_event', 'entity_id' => $event->id]);
        }
    }
}
