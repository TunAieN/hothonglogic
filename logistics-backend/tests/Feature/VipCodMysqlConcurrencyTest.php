<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Models\VipTier;
use App\Services\Payments\VipCodPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class VipCodMysqlConcurrencyTest extends TestCase
{
    public function test_parallel_assessment_observes_the_committed_cod_hold(): void
    {
        $this->assertApprovedMysqlTestConnection();
        if (! Schema::hasColumn('payment_collection_authorizations', 'vip_cod_snapshot')) {
            $this->markTestSkipped('Migration 063 must be installed on QA.');
        }
        $suffix = Str::lower(Str::random(10));
        $signal = tempnam(sys_get_temp_dir(), 'vip-cod-');
        $process = null;
        $tier = $customer = $order = null;
        $voucherIds = [];
        try {
            $tier = VipTier::query()->forceCreate([
                'code' => 'qa-'.$suffix, 'name' => 'QA '.$suffix, 'priority' => (int) VipTier::query()->max('priority') + 1,
                'minimum_spend_vnd' => 0, 'is_active' => true, 'cod_enabled' => true, 'cod_effective_at' => now()->subMinute(),
                'cod_total_limit_vnd' => 5_000_000, 'cod_shipment_limit_vnd' => 5_000_000,
            ]);
            $customer = Customer::query()->create([
                'code' => 'COD-'.$suffix, 'name' => 'COD QA', 'status' => 'active',
                'phone' => (string) random_int(100000000, 199999999), 'email' => 'cod-'.$suffix.'@example.test',
            ]);
            $customer->update(['vip_tier_id' => $tier->id]);
            CustomerAccount::query()->forceCreate(['customer_id' => $customer->id, 'email' => $suffix.'@example.test',
                'password' => 'unused-qa', 'status' => 'active', 'phone_verified_at' => now()]);
            DB::table('customer_collection_policies')->insert(['customer_id' => $customer->id, 'cod_allowed' => true]);
            $order = Order::query()->create(['customer_id' => $customer->id, 'order_code' => 'COD-'.$suffix, 'status' => 'pending', 'total_amount' => 0]);
            foreach ([3_000_000, 4_000_000] as $amount) {
                $voucherIds[] = PaymentVoucher::query()->create([
                    'customer_id' => $customer->id, 'order_id' => $order->id,
                    'voucher_code' => 'QA-'.$suffix.'-'.$amount, 'voucher_type' => 'shipping', 'status' => PaymentVoucher::STATUS_WAITING_PAYMENT,
                    'subtotal' => $amount, 'total_amount' => $amount, 'paid_amount' => 0,
                ])->id;
            }
            config(['services.ghn.mode' => 'test', 'payment_collection.vip_cod_staging_limit_vnd' => 5_000_000]);
            DB::beginTransaction();
            $snapshot = app(VipCodPolicy::class)->authorize(PaymentVoucher::query()->findOrFail($voucherIds[0]), 3_000_000, lock: true);
            PaymentCollectionAuthorization::query()->forceCreate([
                'customer_id' => $customer->id, 'payment_voucher_id' => $voucherIds[0], 'method' => 'cod', 'status' => 'approved',
                'requested_vnd' => 3_000_000, 'approved_vnd' => 3_000_000, 'approval_expires_at' => now()->addDay(), 'vip_cod_snapshot' => $snapshot,
            ]);

            $worker = <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                $db = Illuminate\Support\Facades\DB::connection();
                $target = $db->selectOne("SELECT @@port AS port, DATABASE() AS db, SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS account");
                $serverPort = getenv('GITHUB_ACTIONS') === 'true' ? 3306 : 3311;
                if ((int) $target->port !== $serverPort || $target->db !== 'logistics_system_test' || $target->account !== 'viettrung_qa_runner') { exit(9); }
                config(['services.ghn.mode' => 'test', 'payment_collection.vip_cod_staging_limit_vnd' => 5000000]);
                $voucher = App\Models\PaymentVoucher::query()->findOrFail((int) $argv[1]);
                file_put_contents($argv[2], 'ready');
                try {
                    $db->transaction(fn () => $app->make(App\Services\Payments\VipCodPolicy::class)->authorize($voucher, 4000000, true));
                } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    echo $e->getMessage();
                    exit($e->getStatusCode() === 422 ? 0 : 8);
                }
                exit(7);
                PHP;
            $process = new Process([PHP_BINARY, '-r', $worker, (string) $voucherIds[1], $signal], base_path(), [
                'APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.vip-cod-worker.php',
                'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'logistics_system_test', 'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '3311', 'DB_USERNAME' => 'viettrung_qa_runner',
                'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1',
                'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner',
            ]);
            $process->setTimeout(15);
            $process->start();
            $deadline = microtime(true) + 8;
            while (file_get_contents($signal) !== 'ready' && $process->isRunning() && microtime(true) < $deadline) {
                usleep(20_000);
            }
            $this->assertSame('ready', file_get_contents($signal), $process->getErrorOutput());
            usleep(150_000);
            $this->assertTrue($process->isRunning(), 'The second request must wait on the customer row.');
            DB::commit();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertStringContainsString('2.000.000', $process->getOutput());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $process?->stop();
            PaymentCollectionAuthorization::query()->whereIn('payment_voucher_id', $voucherIds)->delete();
            PaymentVoucher::query()->whereIn('id', $voucherIds)->delete();
            $order?->delete();
            if ($customer) {
                DB::table('customer_collection_policies')->where('customer_id', $customer->id)->delete();
                $customer->account()->delete();
                $customer->delete();
            }
            $tier?->delete();
            unlink($signal);
        }
    }
}
