<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PaymentAccount;
use App\Models\RefundRequest;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\CustomerLedgerService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\SupportWalletFixture;
use Tests\TestCase;

class SupportWalletConcurrencyTest extends TestCase
{
    public static function modes(): array
    {
        return ['duplicate_execute' => ['execute'], 'wallet_checkout' => ['wallet'], 'sepay_webhook' => ['webhook']];
    }

    #[DataProvider('modes')]
    public function test_parallel_settlement_shares_customer_mutex_with_existing_financial_writers(string $mode): void
    {
        $this->assertApprovedMysqlTestConnection();
        $s = SupportWalletFixture::create();
        $account = null;
        $workers = $signals = [];
        try {
            $intentId = 0;
            if ($mode === 'webhook') {
                $account = PaymentAccount::create(['bank_name' => 'QA Bank', 'bank_code' => 'MB', 'account_number' => 'QA'.bin2hex(random_bytes(8)), 'account_holder' => 'QA ONLY', 'is_active' => true, 'is_default' => false]);
                config(['sepay.enabled' => true, 'sepay.verified_accounts' => [['enabled' => true, 'payment_account_id' => $account->id, 'sepay_account_id' => 'qa', 'bank_code' => 'MB', 'account_number' => $account->account_number]]]);
                $intentId = app(CustomerFinanceService::class)->createSepayIntent($s['customer_id'], 'wallet_topup', 100000, 'qa-rf-topup-'.$s['case_id'])->id;
            }
            DB::beginTransaction();
            Customer::lockForUpdate()->findOrFail($s['customer_id']);
            $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.testing');
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
            config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true]);
            $s = json_decode($argv[1], true);
            file_put_contents($argv[3], 'ready');
            if ($argv[2] === 'execute') {
                app(App\Services\Support\CaseRefundService::class)->advance(App\Models\SupportCase::findOrFail($s['case_id']), $s['refund_id'], ['action' => 'execute', 'note' => 'QA real concurrent refund execution'], App\Models\User::findOrFail($s['actors'][3]['id']));
                echo 'executed';
            } elseif ($argv[2] === 'wallet') {
                try {
                    app(App\Services\Payments\CustomerFinanceService::class)->payVoucherFromWallet($s['customer_id'], $s['next_voucher_id'], 'qa-race-pay-'.$s['case_id']);
                    echo 'paid';
                } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    if ($e->getStatusCode() !== 422) throw $e;
                    echo 'insufficient';
                }
            } else {
                $intent = App\Models\CustomerPaymentIntent::findOrFail($s['intent_id']);
                $account = $intent->paymentAccount;
                config(['sepay.enabled' => true, 'sepay.verified_accounts' => [['enabled' => true, 'payment_account_id' => $account->id, 'sepay_account_id' => 'qa', 'bank_code' => 'MB', 'account_number' => $account->account_number]]]);
                $payload = ['id' => 'qa-refund-race-'.$intent->id, 'gateway' => 'MB', 'accountNumber' => $account->account_number, 'code' => $intent->reference, 'transferAmount' => 100000, 'transferType' => 'in'];
                $event = app(App\Services\Payments\SepayWebhookService::class)->ingest($payload, json_encode($payload));
                if ($event->status !== 'processed') throw new RuntimeException($event->status);
                echo 'processed';
            }
            PHP;
            foreach (['execute', $mode] as $operation) {
                $signal = tempnam(sys_get_temp_dir(), 'qa-wallet-race-');
                $signals[] = $signal;
                $process = new Process([PHP_BINARY, '-r', $worker, json_encode([...$s, 'intent_id' => $intentId]), $operation, $signal], base_path(), [
                    'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.wallet-race.php',
                    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3311', 'DB_DATABASE' => 'logistics_system_test', 'DB_USERNAME' => 'viettrung_qa_runner',
                    'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1', 'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner',
                ]);
                $process->setTimeout(25)->start();
                $workers[] = $process;
            }
            $deadline = microtime(true) + 10;
            foreach ($signals as $i => $signal) {
                while (file_get_contents($signal) !== 'ready' && $workers[$i]->isRunning() && microtime(true) < $deadline) {
                    usleep(20000);
                }
                $this->assertSame('ready', file_get_contents($signal), $workers[$i]->getErrorOutput());
                $this->assertTrue($workers[$i]->isRunning());
            }
            DB::commit();
            foreach ($workers as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            }
            if ($mode === 'wallet') {
                app(CustomerFinanceService::class)->payVoucherFromWallet($s['customer_id'], $s['next_voucher_id'], 'qa-race-pay-'.$s['case_id']);
            }
            $this->assertSame(match ($mode) {
                'wallet' => 250000, 'webhook' => 550000, default => 450000
            }, app(CustomerLedgerService::class)->balance($s['customer_id']));
            $this->assertSame(1, DB::table('customer_balance_ledgers')->where('customer_id', $s['customer_id'])->where('type', 'refund')->count());
            $this->assertSame('executed', RefundRequest::findOrFail($s['refund_id'])->status);
            $this->assertSame(1, DB::table('case_actions')->where('support_case_id', $s['case_id'])->where('action', 'refund_execute')->count());
        } finally {
            while (DB::transactionLevel()) {
                DB::rollBack();
            }
            foreach ($workers as $process) {
                $process->stop();
            }
            SupportWalletFixture::cleanup($s);
            $account?->delete();
            foreach ($signals as $signal) {
                unlink($signal);
            }
        }
    }
}
