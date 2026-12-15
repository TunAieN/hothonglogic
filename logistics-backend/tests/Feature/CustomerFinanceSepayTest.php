<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerBalanceLedger;
use App\Models\CustomerPaymentIntent;
use App\Models\PaymentAccount;
use App\Models\PaymentVoucher;
use App\Models\SepayWebhookEvent;
use App\Services\Payments\SepayWebhookService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class CustomerFinanceSepayTest extends TestCase
{
    use DatabaseTransactions;

    private CustomerAccount $account;

    private PaymentAccount $paymentAccount;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('sepay.enabled', true);
        Config::set('sepay.webhook_enabled', true);
        Config::set('sepay.deposit_auto_confirmation_enabled', true);
        Config::set('sepay.direct_voucher_payment_enabled', true);
        Config::set('sepay.webhook_secret', 'test-webhook-secret');
        Config::set('sepay.timestamp_tolerance_seconds', 300);
        Config::set('sepay.qr_base_url', 'https://img.vietqr.io/image');
        $customer = Customer::query()->create([
            'code' => 'CUS-FIN-'.bin2hex(random_bytes(3)), 'name' => 'Khách tài chính',
            'email' => bin2hex(random_bytes(4)).'@example.test', 'phone' => '0900000000', 'status' => 'active',
        ]);
        $this->account = CustomerAccount::query()->create([
            'customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => '+84900000000',
            'password' => 'VeryStrongPassword!123', 'status' => 'active', 'email_verified_at' => now(),
        ]);
        $this->paymentAccount = PaymentAccount::query()->create([
            'bank_name' => 'Ngân hàng QA', 'bank_code' => 'MB', 'account_number' => '123456789',
            'account_holder' => 'VIETTRUNG QA', 'is_default' => true, 'is_active' => true,
        ]);
        Config::set('sepay.verified_accounts', [[
            'enabled' => true, 'payment_account_id' => $this->paymentAccount->id,
            'sepay_account_id' => 'qa-sepay-account-1', 'bank_code' => 'MB', 'account_number' => '123456789',
        ]]);
    }

    public function test_topup_intent_is_idempotent_and_owned_by_authenticated_customer(): void
    {
        $this->authenticate();
        $payload = ['amount_vnd' => 500000, 'idempotency_key' => 'topup-idempotent-1'];
        $firstResponse = $this->postJson('/customer-portal/finance/top-up-intents', $payload)->assertCreated();
        $first = $firstResponse->json('intent.reference');
        $this->assertSame(
            'https://img.vietqr.io/image/MB-123456789-compact2.svg?amount=500000&addInfo='.rawurlencode($first).'&accountName=VIETTRUNG%20QA',
            $firstResponse->json('intent.qr_url'),
        );
        $this->assertSame('VIETTRUNG QA', $firstResponse->json('intent.bank.account_holder'));
        $second = $this->postJson('/customer-portal/finance/top-up-intents', $payload)->assertCreated()->json('intent.reference');
        $this->assertSame($first, $second);
        $this->assertSame(1, CustomerPaymentIntent::query()->where('customer_id', $this->account->customer_id)->count());
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_late_delivery_preserves_vietnam_bank_time_before_expiry_for_reconciliation(): void
    {
        Config::set('app.timezone', 'UTC');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-11T10:00:00Z'));
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 1325, 'idempotency_key' => 'qa-vietnam-late-time',
        ])->assertCreated()->json('intent.reference');
        CustomerPaymentIntent::where('reference', $reference)->update(['expires_at' => now()->addMinutes(4)]);
        $this->travelTo(now()->addMinutes(5));
        $payload = $this->payload('qa-vietnam-late-time', $reference, 1325);
        $payload['transactionDate'] = '2026-12-11 17:03:00'; // SePay's documented Vietnam local time.
        $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $event = SepayWebhookEvent::where('provider_transaction_id', 'qa-vietnam-late-time')->firstOrFail();
        $this->assertSame('2026-12-11 10:03:00', $event->getRawOriginal('occurred_at'));
        $this->assertSame('expired_intent_payment_before_expiry', $event->reconciliation_reason);
        $this->assertSame(0, CustomerBalanceLedger::where('customer_id', $this->account->customer_id)->count());
    }

    public function test_explicit_bank_time_offset_is_normalized_before_database_storage(): void
    {
        Config::set('app.timezone', 'UTC');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-11T10:00:00Z'));
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 1325, 'idempotency_key' => 'qa-vietnam-offset-time',
        ])->assertCreated()->json('intent.reference');
        $payload = $this->payload('qa-vietnam-offset-time', $reference, 1325);
        $payload['transactionDate'] = '2026-12-11T17:00:00+07:00';
        $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'processed');
        $event = SepayWebhookEvent::where('provider_transaction_id', 'qa-vietnam-offset-time')->firstOrFail();
        $this->assertSame('2026-12-11 10:00:00', $event->getRawOriginal('occurred_at'));
        $this->signedWebhook($payload)->assertOk();
        $this->assertSame(1, CustomerBalanceLedger::where('customer_id', $this->account->customer_id)->count());
    }

    public function test_changing_topup_amount_uses_a_distinct_intent_without_touching_ledger(): void
    {
        $this->authenticate();
        $first = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 10000, 'idempotency_key' => 'topup-amount-10000',
        ])->assertCreated()->json('intent');
        $second = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 100000, 'idempotency_key' => 'topup-amount-100000',
        ])->assertCreated()->json('intent');

        $this->assertNotSame($first['reference'], $second['reference']);
        $this->assertSame(10000, $first['amount_vnd']);
        $this->assertSame(100000, $second['amount_vnd']);
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_wallet_checkout_pays_multiple_vouchers_atomically_and_is_idempotent(): void
    {
        $this->authenticate();
        CustomerBalanceLedger::query()->create([
            'customer_id' => $this->account->customer_id,
            'type' => 'credit', 'amount' => '400000.00', 'balance_after' => '400000.00',
            'description' => 'Số dư fixture checkout cô lập',
        ]);
        $vouchers = collect([200000, 150000])->map(fn (int $amount, int $index) => PaymentVoucher::query()->create([
            'voucher_code' => 'PV-BATCH-'.bin2hex(random_bytes(3)).'-'.$index,
            'customer_id' => $this->account->customer_id,
            'voucher_type' => $index === 0 ? 'deposit' : 'shipping',
            'status' => PaymentVoucher::STATUS_WAITING_PAYMENT,
            'subtotal' => $amount, 'discount_amount' => 0,
            'total_amount' => $amount, 'paid_amount' => 0,
        ]));
        $payload = ['voucher_ids' => $vouchers->pluck('id')->all(), 'idempotency_key' => 'wallet-batch-1'];

        $first = $this->postJson('/customer-portal/finance/payment-vouchers/wallet-checkout', $payload)
            ->assertOk()->assertJsonCount(2, 'intents');
        $this->assertSame(['completed', 'completed'], $first->json('intents.*.status'));
        $this->assertSame(50000, (int) CustomerBalanceLedger::query()
            ->where('customer_id', $this->account->customer_id)->latest('id')->value('balance_after'));

        $this->postJson('/customer-portal/finance/payment-vouchers/wallet-checkout', $payload)
            ->assertOk()->assertJsonCount(2, 'intents');
        $this->assertSame(3, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
        foreach ($vouchers as $voucher) {
            $transaction = $voucher->transactions()->sole();
            $this->assertDatabaseHas('audit_logs', [
                'entity_type' => 'PaymentTransaction', 'entity_id' => $transaction->id,
                'action' => 'confirm_customer_payment_transaction', 'user_id' => null,
            ]);
        }
    }

    public function test_valid_signed_incoming_webhook_credits_once_and_duplicate_is_idempotent(): void
    {
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 250000, 'idempotency_key' => 'topup-webhook-1',
        ])->assertCreated()->json('intent.reference');
        $payload = $this->payload('provider-1001', $reference, 250000);

        $this->signedWebhook($payload)->assertOk()->assertJsonPath('success', true)->assertJsonPath('event_status', 'processed');
        $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'processed');

        $this->assertSame(1, SepayWebhookEvent::query()->where('provider_transaction_id', 'provider-1001')->count());
        $this->assertSame(1, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
        $this->assertSame(250000, (int) CustomerBalanceLedger::query()->latest('id')->value('balance_after'));
    }

    public function test_amount_mismatch_requires_reconciliation_and_does_not_credit(): void
    {
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 300000, 'idempotency_key' => 'topup-mismatch-1',
        ])->assertCreated()->json('intent.reference');

        $this->signedWebhook($this->payload('provider-1002', $reference, 299000))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertDatabaseHas('sepay_webhook_events', ['provider_transaction_id' => 'provider-1002', 'reconciliation_reason' => 'amount_mismatch']);
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_wrong_receiving_account_requires_reconciliation_and_does_not_credit(): void
    {
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 310000, 'idempotency_key' => 'topup-wrong-account-1',
        ])->assertCreated()->json('intent.reference');
        $payload = $this->payload('provider-wrong-account', $reference, 310000);
        $payload['accountNumber'] = '999999999';

        $this->signedWebhook($payload)
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertDatabaseHas('sepay_webhook_events', [
            'provider_transaction_id' => 'provider-wrong-account',
            'reconciliation_reason' => 'receiving_account_not_verified',
        ]);
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_unknown_reference_requires_reconciliation_and_does_not_credit(): void
    {
        $reference = 'VT'.str_repeat('C', 24);

        $this->signedWebhook($this->payload('provider-unknown-reference', $reference, 320000))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertDatabaseHas('sepay_webhook_events', [
            'provider_transaction_id' => 'provider-unknown-reference',
            'reconciliation_reason' => 'intent_not_found',
        ]);
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_invalid_signature_and_expired_timestamp_are_rejected_without_persistence(): void
    {
        $before = SepayWebhookEvent::query()->count();
        $payload = $this->payload('provider-1003', 'VT'.str_repeat('A', 24), 100000);
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->call('POST', '/api/webhooks/sepay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SEPAY_TIMESTAMP' => (string) now()->timestamp,
            'HTTP_X_SEPAY_SIGNATURE' => 'sha256=invalid',
        ], $raw)->assertUnauthorized();
        $timestamp = (string) now()->subHour()->timestamp;
        $this->call('POST', '/api/webhooks/sepay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SEPAY_TIMESTAMP' => $timestamp,
            'HTTP_X_SEPAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$raw, 'test-webhook-secret'),
        ], $raw)->assertUnauthorized();
        $this->assertSame($before, SepayWebhookEvent::query()->count());
    }

    public function test_unverified_payment_account_cannot_issue_real_qr(): void
    {
        Config::set('sepay.verified_accounts', []);
        $this->authenticate();

        $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 100000, 'idempotency_key' => 'unverified-account',
        ])->assertServiceUnavailable();
        $this->assertSame(0, CustomerPaymentIntent::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_same_provider_id_with_changed_payload_is_reconciled_without_double_credit(): void
    {
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 410000, 'idempotency_key' => 'payload-conflict',
        ])->assertCreated()->json('intent.reference');
        $this->signedWebhook($this->payload('provider-conflict', $reference, 410000))->assertOk();
        $this->signedWebhook($this->payload('provider-conflict', $reference, 420000))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');

        $this->assertDatabaseHas('sepay_webhook_events', [
            'provider_transaction_id' => 'provider-conflict',
            'reconciliation_reason' => 'provider_payload_conflict',
            'payload_conflict_count' => 1,
        ]);
        $this->assertSame(1, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_cancelled_or_expired_qr_payment_is_retained_for_reconciliation(): void
    {
        $this->authenticate();
        $cancelledReference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 120000, 'idempotency_key' => 'cancelled-late',
        ])->assertCreated()->json('intent.reference');
        CustomerPaymentIntent::query()->where('reference', $cancelledReference)->update(['status' => 'cancelled']);
        $this->signedWebhook($this->payload('provider-cancelled', $cancelledReference, 120000))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');

        $expiredReference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 130000, 'idempotency_key' => 'expired-late',
        ])->assertCreated()->json('intent.reference');
        CustomerPaymentIntent::query()->where('reference', $expiredReference)->update(['expires_at' => now()->subMinute()]);
        $payload = $this->payload('provider-expired', $expiredReference, 130000);
        $payload['transactionDate'] = now()->subMinutes(2)->format('Y-m-d H:i:s');
        $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');

        $this->assertDatabaseHas('sepay_webhook_events', ['provider_transaction_id' => 'provider-cancelled', 'reconciliation_reason' => 'intent_cancelled']);
        $this->assertDatabaseHas('sepay_webhook_events', ['provider_transaction_id' => 'provider-expired', 'reconciliation_reason' => 'expired_intent_payment_before_expiry']);
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_event_survives_processing_exception_and_retry_does_not_double_credit(): void
    {
        $this->authenticate();
        $reference = $this->postJson('/customer-portal/finance/top-up-intents', [
            'amount_vnd' => 220000, 'idempotency_key' => 'retry-after-error',
        ])->assertCreated()->json('intent.reference');
        $corrupt = CustomerBalanceLedger::query()->create([
            'customer_id' => $this->account->customer_id, 'type' => 'adjustment', 'amount' => '-1.00',
            'balance_after' => '-1.00', 'description' => 'Fixture phát hiện số dư âm',
        ]);
        $this->signedWebhook($this->payload('provider-retry', $reference, 220000))
            ->assertOk()->assertJsonPath('event_status', 'retryable_failed');
        $event = SepayWebhookEvent::query()->where('provider_transaction_id', 'provider-retry')->firstOrFail();
        $this->assertSame('retryable_failed', $event->status);

        $corrupt->update(['amount' => '0.00', 'balance_after' => '0.00']);
        app(SepayWebhookService::class)->processEvent((int) $event->id, true);
        app(SepayWebhookService::class)->processEvent((int) $event->id, true);

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(220000, (int) CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->latest('id')->value('balance_after'));
        $this->assertSame(2, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
    }

    public function test_financial_write_guard_rejects_webhook_before_event_is_accepted(): void
    {
        Config::set('business.financial_writes_enabled', false);
        $payload = $this->payload('provider-locked', 'VT'.str_repeat('B', 24), 100000);

        $this->signedWebhook($payload)->assertStatus(423);
        $this->assertSame(0, SepayWebhookEvent::query()->where('provider_transaction_id', 'provider-locked')->count());
    }

    private function shippingVoucher(int $amount = 518539): PaymentVoucher
    {
        return PaymentVoucher::query()->create([
            'voucher_code' => 'QA-SP-'.bin2hex(random_bytes(5)),
            'customer_id' => $this->account->customer_id, 'voucher_type' => 'shipping',
            'status' => PaymentVoucher::STATUS_WAITING_PAYMENT, 'subtotal' => $amount,
            'discount_amount' => 0, 'total_amount' => $amount, 'paid_amount' => 0,
            'payment_method_expected' => 'bank_transfer',
        ]);
    }

    private function voucherIntent(PaymentVoucher $voucher): string
    {
        $this->authenticate();
        return $this->postJson('/customer-portal/finance/payment-vouchers/'.$voucher->id.'/sepay-intents', [
            'idempotency_key' => 'qa-shipping-'.$voucher->id,
        ])->assertCreated()->json('intent.reference');
    }

    public function test_shipping_signed_webhook_pays_once_issues_invoice_and_notifies(): void
    {
        $voucher = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        $this->assertSame($reference, $this->postJson('/customer-portal/finance/payment-vouchers/'.$voucher->id.'/sepay-intents', [
            'idempotency_key' => 'qa-second-click-'.$voucher->id,
        ])->assertCreated()->json('intent.reference'));
        $payload = $this->payload('shipping-valid', $reference, 518539);
        for ($i = 0; $i < 3; $i++) {
            $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'processed');
        }
        $this->assertSame('paid', $voucher->fresh()->status);
        $this->assertSame(518539, (int) $voucher->fresh()->paid_amount);
        $this->assertSame(1, $voucher->transactions()->count());
        $this->assertSame('sepay_auto', $voucher->transactions()->first()->confirmation_source);
        $this->assertNotNull($voucher->fresh()->paid_at);
        $this->assertNotNull($voucher->fresh()->invoice);
        $this->assertSame(1, $voucher->customerNotifications()->where('type', 'voucher_paid')->count());
        $this->assertSame(0, CustomerBalanceLedger::query()->where('customer_id', $this->account->customer_id)->count());
        $this->signedWebhook($this->payload('shipping-second-transfer', $reference, 518539))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertSame(1, $voucher->transactions()->count());
    }

    public function test_shipping_reference_never_matches_legacy_amount_or_another_equal_voucher(): void
    {
        $voucher = $this->shippingVoucher();
        $other = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        $this->signedWebhook($this->payload('shipping-legacy', 'TT '.$voucher->voucher_code, 518539))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->signedWebhook($this->payload('shipping-correct', $reference, 518539))
            ->assertOk()->assertJsonPath('event_status', 'processed');
        $this->assertSame('waiting_payment', $other->fresh()->status);
        $this->assertSame(0, $other->transactions()->count());
    }

    public function test_shipping_mismatches_and_expired_intents_never_record_payment(): void
    {
        $voucher = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        foreach ([
            ['transferAmount' => 518538], ['accountNumber' => 'wrong'], ['transferType' => 'out'],
            ['code' => 'VT'.str_repeat('A', 24), 'content' => 'VT'.str_repeat('A', 24)],
            ['content' => 'VT'.str_repeat('B', 24)],
        ] as $i => $override) {
            $this->signedWebhook([...$this->payload('shipping-bad-'.$i, $reference, 518539), ...$override])
                ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        }
        CustomerPaymentIntent::query()->where('reference', $reference)->update(['expires_at' => now()->subMinute()]);
        $this->signedWebhook($this->payload('shipping-late', $reference, 518539))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertSame('waiting_payment', $voucher->fresh()->status);
        $this->assertSame(0, $voucher->transactions()->count());
    }

    public function test_shipping_paid_by_wallet_reconciles_late_bank_transfer(): void
    {
        $voucher = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        CustomerBalanceLedger::query()->create([
            'customer_id' => $this->account->customer_id, 'type' => 'credit',
            'amount' => 518539, 'balance_after' => 518539, 'description' => 'QA fixture',
        ]);
        app(\App\Services\Payments\CustomerFinanceService::class)->payVoucherFromWallet(
            $this->account->customer_id, $voucher->id, 'shipping-wallet',
        );
        $this->signedWebhook($this->payload('shipping-after-wallet', $reference, 518539))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertSame(1, $voucher->transactions()->count());
        $this->assertSame(518539, (int) $voucher->fresh()->paid_amount);
    }

    public function test_voucher_deep_link_reads_owned_history_outside_first_page_and_hides_foreign_vouchers(): void
    {
        $owned = $this->shippingVoucher();
        for ($i = 0; $i < 100; $i++) $this->shippingVoucher(1000);
        $foreign = $this->shippingVoucher();
        $other = Customer::create(['code' => 'QA-LINK-'.bin2hex(random_bytes(3)), 'name' => 'Other QA', 'phone' => '0900000001', 'status' => 'active']);
        $foreign->update(['customer_id' => $other->id]);
        $this->authenticate();
        $first = $this->getJson('/customer-portal/finance/payment-vouchers?per_page=100')->assertOk()->json('data');
        $this->assertCount(100, $first);
        $this->assertNotContains($owned->id, array_column($first, 'id'));
        $this->getJson('/customer-portal/finance/payment-vouchers/'.$owned->id)->assertOk()
            ->assertJsonPath('voucher.id', $owned->id)->assertJsonPath('voucher.remaining_vnd', 518539);
        $this->getJson('/customer-portal/finance/payment-vouchers/'.$foreign->id)->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy phiếu thanh toán thuộc tài khoản của bạn.');
        $this->getJson('/customer-portal/finance/payment-vouchers/0')->assertNotFound()
            ->assertJsonPath('message', 'Không tìm thấy phiếu thanh toán thuộc tài khoản của bạn.');
        $this->assertSame(0, $owned->transactions()->count());
        $this->assertSame(0, $owned->paymentIntents()->count());
        $this->assertSame(0, (int) $owned->fresh()->paid_amount);
    }

    public function test_voucher_deep_link_requires_customer_authentication(): void
    {
        $this->getJson('/customer-portal/finance/payment-vouchers/'.$this->shippingVoucher()->id)->assertUnauthorized();
    }

    public function test_customer_cannot_create_intent_for_another_customers_voucher(): void
    {
        $voucher = $this->shippingVoucher();
        $other = Customer::query()->create(['code' => 'QA-OTHER-'.bin2hex(random_bytes(3)), 'name' => 'Other QA', 'phone' => '0900000001', 'status' => 'active']);
        $voucher->update(['customer_id' => $other->id]);
        $this->authenticate();
        $this->postJson('/customer-portal/finance/payment-vouchers/'.$voucher->id.'/sepay-intents', [
            'idempotency_key' => 'foreign-voucher',
        ])->assertNotFound();
        $this->assertSame(0, $voucher->paymentIntents()->count());
    }

    public function test_receiving_account_change_cannot_retarget_an_existing_qr_or_webhook(): void
    {
        $voucher = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        $this->paymentAccount->update(['account_number' => '987654321']);
        config(['sepay.verified_accounts' => [[
            'enabled' => true, 'payment_account_id' => $this->paymentAccount->id,
            'sepay_account_id' => 'changed-qa', 'bank_code' => 'MB', 'account_number' => '987654321',
        ]]]);
        $this->getJson('/customer-portal/finance/payment-intents/'.$reference)
            ->assertOk()->assertJsonPath('intent.qr_url', null)->assertJsonPath('intent.bank.account_number', '123456789');
        $this->signedWebhook([...$this->payload('shipping-account-changed', $reference, 518539), 'accountNumber' => '987654321'])
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertSame(0, $voucher->transactions()->count());
    }

    public function test_existing_deposit_automation_still_confirms_order_and_invoice_once(): void
    {
        $order = \App\Models\Order::query()->create([
            'order_code' => 'QA-DC-'.bin2hex(random_bytes(4)), 'customer_id' => $this->account->customer_id,
            'status' => 'awaiting_deposit', 'total_amount' => 0, 'product_total_cny' => 50,
            'product_total_vnd' => 180000, 'exchange_rate' => 3600, 'exchange_rate_locked_at' => now(),
            'deposit_percent' => 70, 'deposit_amount_vnd' => 126000, 'deposit_status' => 'waiting_payment',
        ]);
        $voucher = $this->shippingVoucher(126000);
        $voucher->update(['voucher_type' => 'deposit', 'order_id' => $order->id, 'payment_account_id' => $this->paymentAccount->id]);
        $intent = app(\App\Services\Payments\DepositPaymentAutomationService::class)->prepare($voucher);
        $payload = $this->payload('deposit-regression', $intent->reference, 126000);
        $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'processed');
        $this->signedWebhook($payload)->assertOk()->assertJsonPath('event_status', 'processed');
        $this->assertSame('deposited', $order->fresh()->status);
        $this->assertSame('paid', $voucher->fresh()->status);
        $this->assertSame(1, $voucher->transactions()->count());
        $this->assertSame('deposit', $voucher->fresh()->invoice->invoice_type);
    }

    public function test_manual_bank_exception_requires_evidence_and_rejects_missing_permission(): void
    {
        $voucher = $this->shippingVoucher();
        $service = app(\App\Services\Payments\PaymentVoucherService::class);
        try {
            $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount' => 518539, 'payment_method' => 'cash']);
            $this->fail('Unauthenticated staff must be rejected');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->staff();
        try {
            $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount' => 518539, 'payment_method' => 'bank_transfer', 'bank_name' => 'QA']);
            $this->fail('Missing proof must be rejected');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame(0, $voucher->transactions()->count());
    }

    public function test_partial_paid_shipping_uses_only_the_remaining_amount(): void
    {
        $voucher = $this->shippingVoucher();
        $this->staff();
        app(\App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount' => 100000, 'payment_method' => 'cash',
        ]);
        $reference = $this->voucherIntent($voucher->fresh());
        $this->assertSame(418539, (int) CustomerPaymentIntent::query()->where('reference', $reference)->value('amount_vnd'));
        $this->signedWebhook($this->payload('shipping-partial-remaining', $reference, 418539))
            ->assertOk()->assertJsonPath('event_status', 'processed');
        $this->assertSame('paid', $voucher->fresh()->status);
        $this->assertSame(518539, (int) $voucher->fresh()->paid_amount);
        $this->assertSame(2, $voucher->transactions()->count());
    }

    public function test_order_payment_voucher_uses_the_same_exact_webhook_confirmation(): void
    {
        $voucher = $this->shippingVoucher(200000);
        $voucher->update(['voucher_type' => 'order_payment']);
        $reference = $this->voucherIntent($voucher);
        $this->signedWebhook($this->payload('order-payment-valid', $reference, 200000))
            ->assertOk()->assertJsonPath('event_status', 'processed');
        $this->assertSame('paid', $voucher->fresh()->status);
        $this->assertSame(1, $voucher->transactions()->count());
    }

    private function staff(): void
    {
        $role = \App\Models\Role::query()->create([
            'name' => 'QA finance '.bin2hex(random_bytes(4)), 'permissions' => ['payments.confirm', 'invoices.create'],
        ]);
        $user = \App\Models\User::query()->create([
            'name' => 'QA finance', 'email' => bin2hex(random_bytes(6)).'@example.test',
            'password' => 'QA-Password!123', 'role_id' => $role->id, 'status' => 'active',
        ]);
        $this->actingAs($user);
    }

    public function test_pending_sepay_blocks_manual_bank_but_allows_cash_and_reconciles_late_webhook(): void
    {
        $voucher = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        $this->staff();
        $service = app(\App\Services\Payments\PaymentVoucherService::class);
        try {
            $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount' => 518539, 'payment_method' => 'bank_transfer',
                'bank_name' => 'QA', 'bank_transaction_code' => 'QA-manual', 'proof_image_path' => 'qa/proof.png', 'note' => 'Đã kiểm tra chứng từ QA']);
            $this->fail('Pending SePay must block bank confirmation');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $service->confirmTransaction($voucher->id, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount' => 518539, 'payment_method' => 'cash']);
        $this->signedWebhook($this->payload('shipping-after-cash', $reference, 518539))
            ->assertOk()->assertJsonPath('event_status', 'reconciliation_needed');
        $this->assertSame(1, $voucher->transactions()->count());
        $this->assertSame('cash', $voucher->transactions()->first()->payment_method);
    }

    public function test_old_reconciliation_blocks_bank_even_after_a_newer_intent_exists(): void
    {
        $voucher = $this->shippingVoucher();
        $reference = $this->voucherIntent($voucher);
        $this->signedWebhook($this->payload('shipping-needs-review', $reference, 500000))->assertOk();
        CustomerPaymentIntent::query()->where('reference', $reference)->update(['status' => 'expired']);
        $this->assertTrue(app(\App\Services\Payments\PaymentVoucherService::class)->manualBankConfirmationBlocked($voucher));
    }

    private function authenticate(): void
    {
        $this->actingAs($this->account, 'customer')->withSession([
            'customer_password_fingerprint' => hash('sha256', $this->account->password),
        ]);
    }

    private function payload(string $id, string $reference, int $amount): array
    {
        return [
            'id' => $id, 'gateway' => 'MB', 'transactionDate' => now()->format('Y-m-d H:i:s'),
            'accountNumber' => '123456789', 'code' => $reference, 'content' => $reference,
            'transferType' => 'in', 'transferAmount' => $amount, 'referenceCode' => 'REF-'.$id,
        ];
    }

    private function signedWebhook(array $payload)
    {
        $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->timestamp;
        $signature = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$raw, 'test-webhook-secret');

        return $this->call('POST', '/api/webhooks/sepay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SEPAY_TIMESTAMP' => $timestamp,
            'HTTP_X_SEPAY_SIGNATURE' => $signature,
        ], $raw);
    }
}
