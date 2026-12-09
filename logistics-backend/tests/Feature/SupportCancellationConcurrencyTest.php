<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Support\CaseRefundService;
use App\Services\Support\SupportCaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SupportCancellationConcurrencyTest extends TestCase
{
    public static function competitors(): array
    {
        return ['B9 double cancel' => ['cancel'], 'B9 cancel against refund' => ['refund'], 'cancel against late payment' => ['payment'], 'cancel against recalculation' => ['recalculate']];
    }

    #[DataProvider('competitors')]
    public function test_financial_writers_serialize_without_duplicate_cancel_or_refund(string $competitor): void
    {
        $this->assertApprovedMysqlTestConnection();
        $customer = $role = $order = $voucher = $receipt = null;
        $users = $cases = $processes = $signals = [];
        try {
            $suffix = Str::random(12);
            $customer = Customer::create(['code' => 'QA-CCR-'.$suffix, 'name' => 'QA cancellation race', 'phone' => '0900000000', 'status' => 'active']);
            $role = Role::create(['key' => 'qa_ccr_'.$suffix, 'name' => 'QA cancellation race '.$suffix, 'permissions' => ['all']]);
            for ($i = 0; $i < 3; $i++) {
                $users[] = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
            }
            $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-CCR-'.$suffix, 'status' => 'awaiting_deposit', 'total_amount' => 0]);
            $voucher = PaymentVoucher::create(['voucher_code' => 'QA-CCR-'.$suffix, 'customer_id' => $customer->id, 'order_id' => $order->id, 'voucher_type' => 'deposit', 'status' => 'partial_paid', 'total_amount' => 100000, 'paid_amount' => 50000]);
            $receipt = PaymentTransaction::create(['transaction_code' => 'QA-CCR-'.$suffix, 'payment_voucher_id' => $voucher->id, 'amount' => 50000, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'confirmed']);
            foreach (['cancel', 'refund'] as $type) {
                $cases[] = app(SupportCaseService::class)->create(['type' => $type, 'category' => 'payment', 'title' => 'QA cancellation race', 'description' => 'Disposable QA concurrency fixture', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $users[0], $customer->id, null);
            }
            $basis = $cases[0]->attachments()->create(['path' => 'qa/basis.pdf', 'name' => 'basis.pdf', 'mime' => 'application/pdf', 'size' => 100, 'internal' => true]);
            $refunds = app(CaseRefundService::class);
            $refund = $refunds->propose($cases[0], ['payment_transaction_id' => $receipt->id, 'amount_vnd' => 50000, 'reason' => 'QA full refund before cancellation race', 'idempotency_key' => (string) Str::uuid()], $users[0]);
            foreach (['review', 'approve', 'execute', 'reconcile'] as $action) {
                $refunds->advance($cases[0], $refund->id, ['action' => $action, 'note' => 'QA independent evidence verification', 'reviewed_eligible_vnd' => 50000, 'basis_attachment_id' => $basis->id, 'receipt_attachment_id' => $basis->id, 'payment_reference' => 'QA-CCR-'.Str::uuid()], $users[match ($action) {
                    'review' => 0, 'execute' => 2, default => 1
                }]);
            }
            $cases[0]->update(['status' => 'pending_approval']);
            $receiptBefore = $receipt->fresh()->getAttributes();
            $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->loadEnvironmentFrom('.env.testing');
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
            config(['business.writes_enabled'=>true,'business.financial_writes_enabled'=>true]);
            $case = App\Models\SupportCase::findOrFail($argv[2]);
            $user = App\Models\User::findOrFail($argv[3]);
            file_put_contents($argv[5], 'ready');
            try {
                if ($argv[1] === 'cancel') {
                    app(App\Services\Support\SupportCaseService::class)->cancelOrder($case, $user, 1, 'QA concurrent approved cancellation');
                } elseif ($argv[1] === 'refund') {
                    app(App\Services\Support\CaseRefundService::class)->propose($case, ['payment_transaction_id'=>(int)$argv[4], 'amount_vnd'=>1, 'reason'=>'QA race must not refund settled receipt twice', 'idempotency_key'=>(string)Illuminate\Support\Str::uuid()], $user);
                } else {
                    $receipt = App\Models\PaymentTransaction::findOrFail($argv[4]);
                    if ($argv[1] === 'payment') {
                        app(App\Services\Payments\PaymentVoucherService::class)->confirmExactCustomerPayment($receipt->payment_voucher_id, 50000, 'bank_transfer', 'QA-LATE-'.Illuminate\Support\Str::uuid());
                    } else {
                        app(App\Services\Payments\PaymentVoucherService::class)->recalculateVoucherStatus($receipt->voucher);
                    }
                }
                echo 'admitted';
            } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
                if (!in_array($e->getStatusCode(), [409,422], true)) throw $e;
                echo 'rejected';
            }
            PHP;
            DB::beginTransaction();
            Customer::lockForUpdate()->findOrFail($customer->id);
            // Recalculation locks the voucher directly; hold it too to expose both paths.
            PaymentVoucher::lockForUpdate()->findOrFail($voucher->id);
            foreach (['cancel', $competitor] as $i => $action) {
                $signal = tempnam(sys_get_temp_dir(), 'sc-cancel-race-');
                $signals[] = $signal;
                $process = new Process([PHP_BINARY, '-r', $worker, $action, (string) $cases[$action === 'refund' ? 1 : 0]->id, (string) $users[1]->id, (string) $receipt->id, $signal], base_path(), [
                    'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.support-cancel-race.php',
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
                $this->assertTrue($processes[$i]->isRunning(), 'Writer bypassed the held source locks.');
            }
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
                $results[] = $process->getOutput();
            }
            if ($competitor === 'cancel') {
                sort($results);
                $this->assertSame(['admitted', 'rejected'], $results);
            } else {
                $this->assertSame('admitted', $results[0]);
                if ($competitor === 'recalculate') {
                    $this->assertContains($results[1], ['admitted', 'rejected']);
                } else {
                    $this->assertSame('rejected', $results[1]);
                }
            }
            $this->assertSame('cancelled', $order->fresh()->status);
            $this->assertSame('cancelled', $voucher->fresh()->status);
            $this->assertSame($receiptBefore, $receipt->fresh()->getAttributes());
            $this->assertSame(1, DB::table('refund_requests')->where('payment_transaction_id', $receipt->id)->count());
            $this->assertSame(1, DB::table('case_actions')->where('support_case_id', $cases[0]->id)->where('action', 'order_cancelled')->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            while (DB::transactionLevel()) {
                DB::rollBack();
            }
            $caseIds = array_map(fn ($c) => $c->id, $cases);
            foreach (['case_staff_notifications', 'refund_requests', 'case_actions', 'case_messages', 'case_attachments'] as $table) {
                DB::table($table)->whereIn('support_case_id', $caseIds)->delete();
            }
            DB::table('audit_logs')->where('entity_type', 'SupportCase')->whereIn('entity_id', $caseIds)->delete();
            SupportCase::whereIn('id', $caseIds)->delete();
            if ($customer) {
                DB::table('customer_notifications')->where('customer_id', $customer->id)->delete();
            }
            $receipt?->delete();
            $voucher?->delete();
            $order?->delete();
            // A parallel QA request can notify these temporary all-role coordinators
            // about a different case. Remove only notifications owned by our disposable users.
            DB::table('case_staff_notifications')->whereIn('user_id', array_map(fn ($u) => $u->id, $users))->delete();
            foreach ($users as $user) {
                $user->delete();
            }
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
