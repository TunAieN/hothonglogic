<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPaymentIntent;
use App\Models\PaymentAccount;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\User;
use App\Services\Payments\CustomerFinanceService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SepayVoucherMysqlConcurrencyTest extends TestCase
{
    public function test_two_webhook_workers_pay_one_voucher_once(): void
    {
        $this->race(['webhook', 'webhook']);
    }

    public function test_two_distinct_bank_transfers_for_one_intent_record_one_payment(): void
    {
        $this->race(['webhook', 'other_webhook']);
    }

    public function test_cash_confirmation_racing_webhook_never_records_two_payments(): void
    {
        $this->race(['webhook', 'cash']);
    }

    private function race(array $modes): void
    {
        $this->assertApprovedMysqlTestConnection();
        $suffix = bin2hex(random_bytes(6));
        $customer = $account = $voucher = $user = $role = null;
        $processes = $signals = [];
        try {
            $customer = Customer::query()->create(['code' => 'RACE-'.$suffix, 'name' => 'SePay race QA', 'phone' => '0900000000', 'status' => 'active']);
            $account = PaymentAccount::query()->create(['bank_name' => 'QA Bank', 'bank_code' => 'MB',
                'account_number' => 'QA'.$suffix, 'account_holder' => 'QA ONLY', 'is_active' => true, 'is_default' => false]);
            $role = Role::query()->create(['name' => 'Race '.$suffix, 'permissions' => ['payments.confirm', 'invoices.create']]);
            $user = User::query()->create(['name' => 'QA Race', 'email' => $suffix.'@example.test', 'password' => 'unused-qa', 'role_id' => $role->id, 'status' => 'active']);
            config(['sepay.enabled' => true, 'sepay.verified_accounts' => [['enabled' => true,
                'payment_account_id' => $account->id, 'sepay_account_id' => 'qa-'.$suffix, 'bank_code' => 'MB', 'account_number' => $account->account_number]]]);
            $voucher = PaymentVoucher::query()->create(['voucher_code' => 'RACE-'.$suffix, 'customer_id' => $customer->id,
                'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'subtotal' => 518539, 'total_amount' => 518539, 'paid_amount' => 0]);
            $intent = app(CustomerFinanceService::class)->createSepayIntent($customer->id, 'voucher_payment', 518539, 'race-'.$suffix, $voucher->id);
            DB::beginTransaction();
            Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $worker = <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                $identity = Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() AS db, @@port AS port, CURRENT_USER() AS account');
                if ($identity->db !== 'logistics_system_test' || (int)$identity->port !== (getenv('GITHUB_ACTIONS') === 'true' ? 3306 : 3311)
                    || !str_starts_with($identity->account, 'viettrung_qa_runner@')) exit(9);
                $intent = App\Models\CustomerPaymentIntent::query()->findOrFail((int)$argv[1]);
                $account = $intent->paymentAccount;
                config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true,
                    'sepay.enabled' => true, 'sepay.direct_voucher_payment_enabled' => true,
                    'sepay.verified_accounts' => [['enabled' => true, 'payment_account_id' => $account->id,
                        'sepay_account_id' => 'qa', 'bank_code' => $account->bank_code, 'account_number' => $account->account_number]]]);
                file_put_contents($argv[4], 'ready');
                try {
                    if ($argv[2] === 'cash') {
                        Illuminate\Support\Facades\Auth::loginUsingId((int)$argv[3]);
                        app(App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($intent->payment_voucher_id,
                            ['idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'amount' => 518539, 'payment_method' => 'cash']);
                        echo 'cash';
                    } else {
                        $payload = ['id' => 'race-'.$intent->id.($argv[2] === 'other_webhook' ? '-second' : ''),
                            'gateway' => $account->bank_code, 'accountNumber' => $account->account_number,
                            'code' => $intent->reference, 'transferAmount' => 518539, 'transferType' => 'in'];
                        $event = app(App\Services\Payments\SepayWebhookService::class)->ingest($payload, json_encode($payload));
                        echo $event->status;
                    }
                } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    if ($argv[2] !== 'cash' || $e->getStatusCode() !== 422) throw $e;
                    echo 'already_paid';
                }
                PHP;
            foreach ($modes as $mode) {
                $signal = tempnam(sys_get_temp_dir(), 'sepay-race-');
                $signals[] = $signal;
                $process = new Process([PHP_BINARY, '-r', $worker, (string)$intent->id, $mode, (string)$user->id, $signal], base_path(), [
                    'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.sepay-race-worker.php',
                    'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'logistics_system_test', 'DB_HOST' => '127.0.0.1',
                    'DB_PORT' => '3311', 'DB_USERNAME' => 'viettrung_qa_runner',
                    'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1',
                    'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner',
                ]);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            foreach ($signals as $i => $signal) {
                while (file_get_contents($signal) !== 'ready' && $processes[$i]->isRunning() && microtime(true) < $deadline) usleep(20000);
                $this->assertSame('ready', file_get_contents($signal), $processes[$i]->getErrorOutput());
                $this->assertTrue($processes[$i]->isRunning(), 'Worker must wait on the customer lock.');
            }
            DB::commit();
            foreach ($processes as $process) $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertSame('paid', $voucher->fresh()->status);
            $this->assertSame(518539, (int)$voucher->fresh()->paid_amount);
            $this->assertSame(1, $voucher->transactions()->count());
            $this->assertSame(0, DB::table('customer_balance_ledgers')->where('customer_id', $customer->id)->count());
            $this->assertSame(1, DB::table('invoices')->where('payment_voucher_id', $voucher->id)->count());
        } finally {
            if (DB::transactionLevel() > 0) DB::rollBack();
            foreach ($processes as $process) $process->stop();
            foreach ($signals as $signal) unlink($signal);
            if ($voucher) {
                $transactionIds = $voucher->transactions()->pluck('id');
                $invoiceIds = DB::table('invoices')->where('payment_voucher_id', $voucher->id)->pluck('id');
                foreach (['PaymentVoucher' => [$voucher->id], 'PaymentTransaction' => $transactionIds, 'Invoice' => $invoiceIds] as $type => $ids)
                    DB::table('audit_logs')->where('entity_type', $type)->whereIn('entity_id', $ids)->delete();
                DB::table('customer_notifications')->where('payment_voucher_id', $voucher->id)->delete();
                DB::table('sepay_webhook_events')->whereIn('payment_intent_id', $voucher->paymentIntents()->pluck('id'))->delete();
                $voucher->paymentIntents()->delete();
                DB::table('invoice_items')->whereIn('invoice_id', $invoiceIds)->delete();
                DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
                $voucher->transactions()->delete();
                $voucher->delete();
            }
            $user?->delete(); $role?->delete(); $account?->delete(); $customer?->delete();
        }
    }
}
