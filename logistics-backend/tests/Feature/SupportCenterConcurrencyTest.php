<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Support\SupportCaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SupportCenterConcurrencyTest extends TestCase
{
    public function test_parallel_refund_proposals_share_one_locked_receipt_budget(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $customer = $role = $user = $order = $voucher = $receipt = null;
        $caseIds = $processes = $signals = [];
        try {
            $suffix = Str::random(10);
            $customer = Customer::create(['code' => 'QA-RACE-'.$suffix, 'name' => 'Support concurrency QA', 'phone' => '0900000000', 'status' => 'active']);
            $role = Role::create(['key' => 'qa_sc_'.$suffix, 'name' => 'Support concurrency '.$suffix, 'permissions' => ['all']]);
            $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
            $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-SC-'.$suffix, 'status' => 'pending', 'total_amount' => 0]);
            $voucher = PaymentVoucher::create(['voucher_code' => 'QA-SC-'.$suffix, 'customer_id' => $customer->id, 'order_id' => $order->id, 'voucher_type' => 'deposit', 'status' => 'paid', 'total_amount' => 100000, 'paid_amount' => 100000]);
            $receipt = PaymentTransaction::create(['transaction_code' => 'QA-SC-'.$suffix, 'payment_voucher_id' => $voucher->id, 'amount' => 100000, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'confirmed']);
            foreach ([1, 2] as $i) {
                $caseIds[] = app(SupportCaseService::class)->create(['type' => 'refund', 'category' => 'payment', 'title' => 'QA concurrent refund '.$i, 'description' => 'Independent requests sharing one original receipt.', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $user, $customer->id, null)->id;
            }
            $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.testing');
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
            config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true]);
            file_put_contents($argv[4], 'ready');
            try {
                app(App\Services\Support\CaseRefundService::class)->propose(App\Models\SupportCase::findOrFail($argv[1]), ['payment_transaction_id' => (int) $argv[2], 'amount_vnd' => 60000, 'reason' => 'QA concurrent refund budget test', 'idempotency_key' => (string) Illuminate\Support\Str::uuid()], App\Models\User::findOrFail($argv[3]));
                echo 'admitted';
            } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
                if ($e->getStatusCode() !== 422) throw $e;
                echo 'rejected';
            }
            PHP;
            DB::beginTransaction();
            PaymentTransaction::lockForUpdate()->findOrFail($receipt->id);
            foreach ($caseIds as $caseId) {
                $signal = tempnam(sys_get_temp_dir(), 'support-race-');
                $signals[] = $signal;
                $process = new Process([PHP_BINARY, '-r', $worker, (string) $caseId, (string) $receipt->id, (string) $user->id, $signal], base_path(), [
                    'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.support-race.php',
                    'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'logistics_system_test', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3311', 'DB_USERNAME' => 'viettrung_qa_runner',
                    'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1', 'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner',
                ]);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 8;
            foreach ($signals as $i => $signal) {
                while (file_get_contents($signal) !== 'ready' && $processes[$i]->isRunning() && microtime(true) < $deadline) {
                    usleep(20000);
                }
                $this->assertSame('ready', file_get_contents($signal), $processes[$i]->getErrorOutput());
            }
            DB::commit();
            $outputs = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
                $outputs[] = $process->getOutput();
            }
            sort($outputs);
            $this->assertSame(['admitted', 'rejected'], $outputs);
            $this->assertSame(60000, (int) DB::table('refund_requests')->where('payment_transaction_id', $receipt->id)->sum('amount_vnd'));
            $this->assertSame(1, DB::table('refund_requests')->where('payment_transaction_id', $receipt->id)->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            while (DB::transactionLevel()) {
                DB::rollBack();
            }
            if ($caseIds) {
                DB::table('case_staff_notifications')->whereIn('support_case_id', $caseIds)->delete();
                foreach (['refund_requests', 'case_actions', 'case_messages', 'case_attachments'] as $table) {
                    DB::table($table)->whereIn('support_case_id', $caseIds)->delete();
                }
                DB::table('audit_logs')->where('entity_type', 'SupportCase')->whereIn('entity_id', $caseIds)->delete();
                SupportCase::whereIn('id', $caseIds)->delete();
            }
            if ($customer) {
                DB::table('customer_notifications')->where('customer_id', $customer->id)->delete();
            }
            $receipt?->delete();
            $voucher?->delete();
            $order?->delete();
            $user?->delete();
            $role?->delete();
            $customer?->delete();
            foreach ($signals as $signal) {
                if (is_file($signal)) {
                    unlink($signal);
                }
            }
        }
    }
}
