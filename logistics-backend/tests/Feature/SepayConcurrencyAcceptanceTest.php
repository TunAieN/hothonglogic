<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPaymentIntent;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SepayWebhookEvent;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Payments\SepayWebhookService;
use App\Services\Support\SupportCaseService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

class SepayConcurrencyAcceptanceTest extends TestCase
{
    public function test_non_duplicate_database_failure_is_not_acknowledged_as_an_existing_event(): void
    {
        $this->assertApprovedMysqlTestConnection();
        DB::beginTransaction();
        try {
            $providerId = 'qa-sc-reg-error-'.Str::uuid();
            $raw = json_encode(['id' => $providerId]);
            $event = SepayWebhookEvent::create(['provider_transaction_id' => $providerId, 'payload_hash' => hash('sha256', $raw), 'payload' => ['id' => $providerId], 'status' => 'processed']);
            $before = $event->fresh()->getAttributes();
            $injected = 0;
            DB::listen(function ($query) use ($providerId, &$injected) {
                if ($injected || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'provider_transaction_id') || ($query->bindings[0] ?? null) !== $providerId) {
                    return;
                }
                $injected++;
                $driver = new \PDOException('QA injected non-duplicate database failure');
                $driver->errorInfo = ['42000', 1142, 'QA injected non-duplicate database failure'];
                throw new QueryException('mysql', $query->sql, $query->bindings, $driver);
            });
            try {
                app(SepayWebhookService::class)->ingest(['id' => $providerId], $raw);
                $this->fail('An existing provider ID must not hide an unrelated database failure.');
            } catch (QueryException $e) {
                $this->assertSame(1142, (int) $e->errorInfo[1]);
                $this->assertSame(1, $injected);
            }
            $this->assertSame($before, $event->fresh()->getAttributes());
        } finally {
            DB::rollBack();
        }
    }

    public static function scenarios(): array
    {
        $names = ['duplicate', 'distinct', 'different_amounts', 'exact', 'under', 'over', 'expired', 'already_paid',
            'wallet', 'deposit', 'deposit_prepare', 'cancelled', 'deadlock_retry', 'technical_retry', 'repeat', 'same_reference',
            'duplicate_topup', 'distinct_topup', 'exhaust_retry'];
        $filter = getenv('SC_REG02_SCENARIOS') ? explode(',', getenv('SC_REG02_SCENARIOS')) : $names;

        return array_combine(array_values(array_intersect($names, $filter)), array_map(fn ($name) => [$name], array_values(array_intersect($names, $filter))));
    }

    #[DataProvider('scenarios')]
    public function test_parallel_bank_events_preserve_money_and_reconciliation(string $scenario): void
    {
        $this->assertApprovedMysqlTestConnection();
        $repetitions = max(1, (int) (getenv('SC_REG02_REPETITIONS') ?: 1));
        $label = getenv('SC_REG02_LABEL') ?: 'working-tree';
        $directory = getenv('SC_REG02_EVIDENCE_DIR') ?: storage_path('logs/sc-reg02');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $runs = [];
        for ($iteration = 1; $iteration <= $repetitions; $iteration++) {
            $runs[] = $this->runScenario($scenario, $iteration);
            file_put_contents($directory.'/'.$label.'-'.$scenario.'.json', json_encode($runs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $failures = array_values(array_filter($runs, fn ($r) => $r['outcome'] !== 'PASS'));
        $this->assertCount(0, $failures, json_encode(array_map(fn ($r) => ['iteration' => $r['iteration'], 'error' => $r['failure'] ?? null], $failures)));
    }

    private function runScenario(string $scenario, int $iteration): array
    {
        $run = ['scenario' => $scenario, 'iteration' => $iteration, 'started_utc' => gmdate('c'), 'outcome' => 'FAIL'];
        $customer = $auxiliary = $account = $role = $user = $order = $voucher = $intent = null;
        $processes = $temporary = $caseIds = [];
        try {
            $suffix = strtolower(Str::random(16));
            $customer = Customer::create(['code' => 'QA-SCREG-'.$suffix, 'name' => 'QA SePay concurrency', 'phone' => '0900000000', 'status' => 'active']);
            $auxiliary = Customer::create(['code' => 'QA-SCREG-AUX-'.$suffix, 'name' => 'QA deadlock auxiliary', 'phone' => '0900000000', 'status' => 'active']);
            $account = PaymentAccount::create(['bank_name' => 'QA bank', 'bank_code' => 'MB', 'account_number' => 'QA'.strtoupper($suffix), 'account_holder' => 'QA ONLY', 'is_active' => true]);
            $role = Role::create(['key' => 'qa_sc_reg_'.$suffix, 'name' => 'QA SC REG '.$suffix, 'permissions' => ['all']]);
            $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
            Auth::login($user);
            $deposit = in_array($scenario, ['deposit', 'deposit_prepare', 'cancelled'], true);
            $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-SCREG-'.$suffix, 'status' => $deposit ? 'awaiting_deposit' : 'pending', 'total_amount' => 0]);
            $voucher = PaymentVoucher::create(['voucher_code' => 'QA-SCREG-'.$suffix, 'customer_id' => $customer->id, 'order_id' => $order->id,
                'voucher_type' => $deposit ? 'deposit' : 'shipping', 'status' => 'waiting_payment', 'subtotal' => 100000, 'total_amount' => 100000, 'paid_amount' => 0]);
            $topup = str_contains($scenario, 'topup');
            $intent = CustomerPaymentIntent::create(['customer_id' => $customer->id, 'payment_voucher_id' => $topup ? null : $voucher->id, 'payment_account_id' => $account->id,
                'type' => $topup ? 'wallet_topup' : 'voucher_payment', 'provider' => 'sepay', 'reference' => 'VT'.strtoupper(bin2hex(random_bytes(12))), 'amount_vnd' => 100000,
                'idempotency_key' => 'qa-sc-reg-'.$suffix, 'status' => 'pending', 'expires_at' => now()->addHour(),
                'metadata' => ['verified_bank_code' => 'MB', 'verified_account_number' => $account->account_number, 'sepay_account_id' => 'qa-only']]);
            if ($scenario === 'wallet') {
                DB::transaction(fn () => app(CustomerLedgerService::class)->credit($customer->id, 100000, 'deposit', 'QA wallet race initial credit'));
            }
            if ($scenario === 'expired') {
                $intent->update(['expires_at' => now()->subMinute()]);
            }
            if ($scenario === 'already_paid') {
                app(PaymentVoucherService::class)->confirmExactCustomerPayment($voucher->id, 100000, 'cash', 'QA-PRIOR-'.$suffix);
            }
            if ($scenario === 'cancelled') {
                $intent->update(['status' => 'cancelled']); // Resolved payment request in this disposable fixture.
                $case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'order', 'title' => 'QA late webhook after approved cancel', 'description' => 'QA disposable fixture', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $user, $customer->id, null);
                $caseIds[] = $case->id;
                $case->update(['status' => 'pending_approval']);
                app(SupportCaseService::class)->cancelOrder($case, $user, $case->version, 'QA approved cancellation before late payment');
            }
            $modes = match ($scenario) {
                'wallet' => ['webhook', 'wallet'], 'deposit' => ['webhook', 'deposit'], 'deposit_prepare' => ['webhook', 'deposit_prepare'],
                'technical_retry' => ['technical_retry', 'technical_retry'], 'repeat' => ['repeat', 'repeat'],
                'exhaust_retry' => ['webhook', 'exhaust_retry'], default => ['webhook', 'webhook'],
            };
            $distinct = in_array($scenario, ['distinct', 'different_amounts', 'under', 'over', 'expired', 'already_paid', 'deadlock_retry', 'same_reference', 'distinct_topup', 'exhaust_retry'], true);
            $queryBarrier = getenv('SC_REG02_QUERY_BARRIER') !== 'off' && ! in_array($scenario, ['wallet', 'deposit', 'deposit_prepare', 'technical_retry', 'repeat', 'exhaust_retry'], true);
            $depositProbe = $scenario === 'deposit' && getenv('SC_REG02_DEPOSIT_LOCK_PROBE') === '1';
            $queryBarrier = $queryBarrier || $depositProbe;
            $base = tempnam(sys_get_temp_dir(), 'sc-reg02-');
            $temporary[] = $base;
            $startGate = $base.'.start';
            $queryGate = $base.'.query';
            $temporary = [...$temporary, $startGate, $queryGate];
            $backend = getenv('SC_REG02_SOURCE_BACKEND') ?: base_path();
            foreach ($modes as $i => $mode) {
                $input = ['mode' => $mode, 'intent_id' => $intent->id, 'user_id' => $user->id, 'order_id' => $order->id, 'voucher_id' => $voucher->id,
                    'legacy_alias' => getenv('SC_REG02_LEGACY_ALIAS') === '1',
                    'deposit_lock_probe' => $depositProbe,
                    'provider_id' => 'qa-sc-reg-'.$suffix.($distinct ? '-'.$i : ''),
                    'amount' => match ($scenario) {
                        'under' => 90000, 'over' => 110000, 'different_amounts' => $i ? 90000 : 100000, default => 100000
                    },
                    'query_barrier' => $queryBarrier, 'actual_deadlock' => $scenario === 'deadlock_retry',
                    'first_lock' => $i ? $auxiliary->id : $customer->id, 'second_lock' => $i ? $customer->id : $auxiliary->id,
                    'start_ready' => $base.'.'.$i.'.ready', 'start_gate' => $startGate,
                    'query_ready' => $base.'.'.$i.'.query', 'query_gate' => $queryGate, 'result' => $base.'.'.$i.'.result'];
                $path = $base.'.'.$i.'.json';
                file_put_contents($path, json_encode($input));
                $temporary = [...$temporary, $path, $input['start_ready'], $input['query_ready'], $input['result']];
                $process = new Process([PHP_BINARY, dirname(__DIR__).'/Support/SepayConcurrencyWorker.php', $path], $backend, [
                    'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.sc-reg02-worker.php', 'LARAVEL_STORAGE_PATH' => 'storage/qa',
                    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3311', 'DB_DATABASE' => 'logistics_system_test', 'DB_USERNAME' => 'viettrung_qa_runner',
                    'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1', 'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner',
                ]);
                $process->setTimeout(30);
                $process->start();
                $processes[] = ['process' => $process, 'input' => $input];
            }
            $this->waitForWorkers($processes, 'start_ready');
            file_put_contents($startGate, 'go');
            if ($queryBarrier) {
                $this->waitForWorkers($processes, 'query_ready');
                file_put_contents($queryGate, 'go');
            }
            $workers = [];
            foreach ($processes as $entry) {
                $entry['process']->wait();
                $this->assertSame(0, $entry['process']->getExitCode(), $entry['process']->getErrorOutput());
                $workers[] = json_decode(file_get_contents($entry['input']['result']), true, flags: JSON_THROW_ON_ERROR);
            }
            $run['workers'] = $workers;
            $transactionIds = $voucher->transactions()->pluck('id');
            $invoiceIds = DB::table('invoices')->where('payment_voucher_id', $voucher->id)->pluck('id');
            $run['final'] = [
                'intent' => $intent->fresh()->only(['id', 'status', 'payment_transaction_id', 'ledger_id']),
                'intents' => CustomerPaymentIntent::where('customer_id', $customer->id)->get()->toArray(),
                'events' => DB::table('sepay_webhook_events')->where('reference', $intent->reference)->get()->toArray(),
                'voucher' => $voucher->fresh()->only(['id', 'status', 'paid_amount', 'total_amount', 'cancelled_at']),
                'order_status' => $order->fresh()->status,
                'transactions' => $voucher->transactions()->get()->toArray(),
                'ledger' => DB::table('customer_balance_ledgers')->where('customer_id', $customer->id)->get()->toArray(),
                'audit' => DB::table('audit_logs')->where('user_id', $user->id)
                    ->orWhere(fn ($q) => $q->where('entity_type', 'PaymentVoucher')->where('entity_id', $voucher->id))
                    ->orWhere(fn ($q) => $q->where('entity_type', 'PaymentTransaction')->whereIn('entity_id', $transactionIds))
                    ->orWhere(fn ($q) => $q->where('entity_type', 'Invoice')->whereIn('entity_id', $invoiceIds))->get()->toArray(),
                'notifications' => DB::table('customer_notifications')->where('customer_id', $customer->id)->get()->toArray(),
            ];
            foreach ($workers as $worker) {
                $this->assertArrayNotHasKey('error', $worker, json_encode($worker['error'] ?? []));
            }
            $events = collect($run['final']['events']);
            $this->assertCount($distinct ? 2 : 1, $events, 'Every distinct bank transaction must remain traceable.');
            $this->assertCount($distinct ? 2 : 1, $events->pluck('provider_transaction_id')->unique());
            $reviewOnly = in_array($scenario, ['under', 'over', 'expired', 'cancelled'], true);
            $this->assertSame($reviewOnly || $topup ? 0 : 100000, (int) $voucher->fresh()->paid_amount);
            $this->assertSame($scenario === 'cancelled' ? 'cancelled' : ($reviewOnly || $topup ? 'waiting_payment' : 'paid'), $voucher->fresh()->status);
            if (in_array($scenario, ['deposit', 'deposit_prepare'], true)) {
                $this->assertSame('deposited', $order->fresh()->status);
            }
            $this->assertCount($reviewOnly || $topup ? 0 : 1, $run['final']['transactions']);
            $this->assertSame($reviewOnly || $scenario === 'already_paid' ? 0 : ($scenario === 'wallet' ? (int) ($events->where('status', 'processed')->count() > 0) : 1), $events->where('status', 'processed')->count());
            $this->assertTrue($events->every(fn ($e) => in_array($e->status, ['processed', 'reconciliation_needed'], true)), 'No stranded received/processing/retryable event after successful retry.');
            if ($reviewOnly) {
                $this->assertTrue($events->every(fn ($e) => $e->reconciliation_reason !== null));
            }
            $ledger = collect($run['final']['ledger']);
            $this->assertSame($topup || $scenario === 'wallet' ? 100000 : 0, (int) $ledger->where('type', 'deposit')->sum('amount'));
            if ($scenario === 'wallet') {
                $walletPaid = collect($run['final']['transactions'])->first()['payment_method'] === 'customer_balance';
                $this->assertSame($walletPaid ? 100000 : 0, (int) $ledger->where('type', 'debit')->sum('amount'));
                $this->assertSame($walletPaid ? 'cancelled' : 'completed', $intent->fresh()->status);
            } elseif ($topup) {
                $this->assertCount(1, $ledger);
                $this->assertSame('completed', $intent->fresh()->status);
            } else {
                $this->assertCount(0, $ledger);
                if (! $reviewOnly && $scenario !== 'already_paid') {
                    $this->assertSame($scenario === 'deposit' && $events->where('status', 'processed')->isEmpty() ? 'pending' : 'completed', $intent->fresh()->status);
                }
            }
            if ($scenario === 'technical_retry') {
                $failure = collect($workers)->first(fn ($w) => isset($w['before_retry']));
                $this->assertNotNull($failure);
                $this->assertSame(0, $failure['before_retry']['transactions']);
                $this->assertSame('waiting_payment', $failure['before_retry']['voucher_status']);
            }
            if ($scenario === 'exhaust_retry') {
                $this->assertSame(3, $workers[1]['exhaustion']['attempts'] ?? 0);
            }
            if ($scenario === 'deadlock_retry') {
                $this->assertSame([1, 2], collect($workers)->pluck('receive_transaction_attempts')->sort()->values()->all(), 'A real MySQL deadlock victim must safely retry once.');
            }
            $expectedPayments = $reviewOnly || $topup ? 0 : 1;
            $this->assertSame($expectedPayments, DB::table('invoices')->where('payment_voucher_id', $voucher->id)->count());
            $audits = collect($run['final']['audit']);
            $this->assertSame($expectedPayments, $audits->where('action', 'issue_invoice')->count());
            $this->assertSame($expectedPayments, $audits->whereIn('action', ['confirm_customer_payment_transaction', 'confirm_payment_transaction', 'confirm_deposit_payment_manual', 'confirm_deposit_payment_auto'])->count());
            $this->assertLessThanOrEqual(1, collect($run['final']['notifications'])->whereIn('type', ['voucher_paid', 'deposit_paid'])->count());
            $run['outcome'] = 'PASS';
        } catch (Throwable $e) {
            $run['failure'] = ['type' => get_class($e), 'message' => $e->getMessage()];
        } finally {
            foreach ($processes as $entry) {
                if ($entry['process']->isRunning()) {
                    $entry['process']->stop();
                }
            }
            while (DB::transactionLevel()) {
                DB::rollBack();
            }
            if ($customer) {
                DB::table('customer_notifications')->where('customer_id', $customer->id)->delete();
                if ($intent) {
                    DB::table('sepay_webhook_events')->where('reference', $intent->reference)->delete();
                }
                DB::table('customer_payment_intents')->where('customer_id', $customer->id)->delete();
                DB::table('customer_balance_ledgers')->where('customer_id', $customer->id)->delete();
            }
            if ($voucher) {
                $invoiceIds = DB::table('invoices')->where('payment_voucher_id', $voucher->id)->pluck('id');
                $transactionIds = $voucher->transactions()->pluck('id');
                foreach (['PaymentVoucher' => [$voucher->id], 'PaymentTransaction' => $transactionIds, 'Invoice' => $invoiceIds, 'SupportCase' => $caseIds] as $type => $ids) {
                    DB::table('audit_logs')->where('entity_type', $type)->whereIn('entity_id', $ids)->delete();
                }
                DB::table('invoice_items')->whereIn('invoice_id', $invoiceIds)->delete();
                DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
                foreach (['case_staff_notifications', 'case_actions', 'case_messages', 'case_attachments'] as $table) {
                    DB::table($table)->whereIn('support_case_id', $caseIds)->delete();
                }
                SupportCase::whereIn('id', $caseIds)->delete();
                $voucher->transactions()->delete();
                $voucher->delete();
            }
            if ($user) {
                DB::table('audit_logs')->where('user_id', $user->id)->delete();
            }
            $order?->delete();
            $user?->delete();
            $role?->delete();
            $account?->delete();
            $customer?->delete();
            $auxiliary?->delete();
            foreach ($temporary as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $run['ended_utc'] = gmdate('c');
        }

        return $run;
    }

    private function waitForWorkers(array $entries, string $signal): void
    {
        $deadline = microtime(true) + 12;
        foreach ($entries as $entry) {
            while (! is_file($entry['input'][$signal]) && $entry['process']->isRunning() && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($entry['input'][$signal], $entry['process']->getErrorOutput());
        }
    }
}
