<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceCharge;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PurchaseFeeConcurrencyTest extends TestCase
{
    public function test_two_voucher_transactions_reserve_one_order_fee_once(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $tag = bin2hex(random_bytes(6));
        $workers = [];
        $signals = [];
        $order = $customer = $role = $user = $charge = null;
        $vouchers = [];
        try {
            $role = Role::create(['name' => 'QA fee race '.$tag, 'permissions' => ['all']]);
            $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
            Auth::login($user);
            $customer = Customer::create(['code' => 'FEE-RACE-'.$tag, 'name' => 'QA fee race', 'phone' => '0900000000', 'status' => 'active']);
            $order = Order::create(['customer_id' => $customer->id, 'created_by' => $user->id, 'order_code' => 'FEE-RACE-'.$tag, 'status' => 'receiving', 'product_total_vnd' => 1000000]);
            $card = FeeRateCard::with('details')->firstOrFail();
            $detail = $card->details->first();
            // A committed confirmed agreement is the fixture; workers exercise the actual billing critical section.
            $charge = OrderServiceCharge::create(['order_id' => $order->id, 'service_id' => $card->service_id, 'rate_card_id' => $card->id, 'rate_detail_id' => $detail->id, 'charge_key' => 'PURCHASE:'.$order->id, 'base_amount_vnd' => 1000000, 'percentage' => '3.0000', 'gross_amount_vnd' => 30000, 'final_amount_vnd' => 30000, 'status' => 'confirmed', 'confirmed_by' => $user->id, 'confirmed_at' => now(), 'calculation_snapshot' => ['calculation_method' => 'flat_tier', 'rounding' => 'HALF_UP']]);
            foreach ([0, 1] as $i) {
                $vouchers[] = PaymentVoucher::create(['voucher_code' => 'FEE-RACE-'.$tag.'-'.$i, 'customer_id' => $customer->id, 'created_by' => $user->id, 'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'subtotal' => 30000, 'total_amount' => 30000, 'paid_amount' => 0]);
            }
            DB::beginTransaction();
            OrderServiceCharge::whereKey($charge->id)->lockForUpdate()->first();
            $code = <<<'PHP'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->loadEnvironmentFrom('.env.testing');$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql',config('database.connections.mysql.database'),config('database.test_database_name'),config('database.connections.mysql.host'),config('database.connections.mysql.port'),config('database.test_database_host'),config('database.test_database_port'),config('database.connections.mysql.username'),config('database.test_database_username'));
$identity=Illuminate\Support\Facades\DB::selectOne('SELECT @@port p, DATABASE() d');if((int)$identity->p!==3311||$identity->d!=='logistics_system_test')exit(9);
Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail((int)$argv[3]));file_put_contents($argv[4],'ready');
try{Illuminate\Support\Facades\DB::transaction(function()use($argv){$voucher=App\Models\PaymentVoucher::findOrFail((int)$argv[1]);app(App\Services\Fees\PurchaseFeeService::class)->bill($voucher,[['id'=>(int)$argv[2]]]);});echo 'ok';}catch(Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){echo 'http:'.$e->getStatusCode();}
PHP;
            foreach ($vouchers as $i => $voucher) {
                $signals[$i] = storage_path('fee-race-'.$tag.'-'.$i);
                $workers[$i] = new Process([PHP_BINARY, '-r', $code, (string) $voucher->id, (string) $charge->id, (string) $user->id, $signals[$i]], base_path());
                $workers[$i]->setTimeout(35);
                $workers[$i]->start();
            }
            $until = microtime(true) + 12;
            while ((! is_file($signals[0]) || ! is_file($signals[1])) && microtime(true) < $until) {
                usleep(20000);
            }
            $this->assertFileExists($signals[0]);
            $this->assertFileExists($signals[1]);
            DB::commit();
            $out = [];
            foreach ($workers as $w) {
                $this->assertSame(0, $w->wait(), $w->getErrorOutput());
                $out[] = trim($w->getOutput());
            }
            sort($out);
            $this->assertSame(['http:409', 'ok'], $out);
            $this->assertSame(1, DB::table('payment_voucher_items')->where('service_charge_id', $charge->id)->count());
            $this->assertSame(30000, (int) DB::table('payment_voucher_items')->where('service_charge_id', $charge->id)->sum('amount'));
            $this->assertContains($charge->fresh()->active_voucher_id, array_map(fn ($v) => $v->id, $vouchers));
        } finally {
            while (DB::transactionLevel()) {
                DB::rollBack();
            }foreach ($workers as $w) {
                $w->stop();
            }foreach ($signals as $s) {
                if (is_file($s)) {
                    unlink($s);
                }
            }
            $ids = array_map(fn ($v) => $v->id, $vouchers);
            if ($charge) {
                DB::table('order_service_charges')->where('id', $charge->id)->update(['active_voucher_id' => null]);
            }
            DB::table('payment_voucher_items')->whereIn('payment_voucher_id', $ids)->delete();
            DB::table('payment_vouchers')->whereIn('id', $ids)->delete();
            if ($charge) {
                DB::table('order_service_charges')->where('id', $charge->id)->delete();
            }if ($order) {
                DB::table('orders')->where('id', $order->id)->delete();
            }
            if ($user) {
                DB::table('audit_logs')->where('user_id', $user->id)->delete();
            }$user?->delete();
            $role?->delete();
            $customer?->delete();
        }
    }
}
