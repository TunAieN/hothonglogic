<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceCharge;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\ShippingRate;
use App\Models\ShippingRateDetail;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PurchaseFeeVoucherConcurrencyTest extends TestCase
{
    public function test_concurrent_full_voucher_requests_for_disjoint_packages_cannot_double_bill_order_fee(): void
    {
        $this->race(false);
    }

    public function test_concurrent_vouchers_use_one_locked_progressive_fee(): void
    {
        $this->race(true);
    }

    private function race(bool $progressive): void
    {
        $this->assertApprovedMysqlTestConnection();
        $tag = bin2hex(random_bytes(6));
        $workers = [];
        $signals = [];
        $rows = [];
        $cnIds = [];
        $vnIds = [];
        try {
            $rows['role'] = Role::create(['name' => 'Full fee race '.$tag, 'permissions' => ['all']]);
            $rows['user'] = User::factory()->create(['role_id' => $rows['role']->id, 'status' => 'active']);
            $rows['customer'] = Customer::create(['code' => 'FEE-FULL-'.$tag, 'name' => 'QA full voucher race', 'phone' => '0900000000', 'status' => 'active']);
            $rows['cn'] = CnWarehouse::create(['code' => 'FC'.$tag, 'name' => 'QA fee CN', 'status' => 'active']);
            $rows['vn'] = VnWarehouse::create(['code' => 'FV'.$tag, 'name' => 'QA fee VN']);
            $rows['batch'] = CnBatch::create(['batch_code' => 'FF-'.$tag, 'warehouse_id' => $rows['cn']->id, 'destination_warehouse_name' => $rows['vn']->name, 'total_packages' => 2, 'status' => CnBatch::STATUS_ARRIVED_VN, 'shipping_type' => 'normal']);
            // Legacy batch fixture, no customs tax component in this fee race.
            $rows['batch']->forceFill(['tax_confirmation_required' => false])->save();
            $rows['receipt'] = VnBatchReceipt::create(['cn_batch_id' => $rows['batch']->id, 'vn_warehouse_id' => $rows['vn']->id, 'batch_code' => $rows['batch']->batch_code, 'status' => VnBatchReceipt::STATUS_CONFIRMED, 'received_at' => now(), 'confirmed_at' => now(), 'total_expected_packages' => 2]);
            $rows['rate'] = ShippingRate::create(['name' => 'QA full fee race', 'warehouse_id' => $rows['vn']->id, 'valid_from' => now()->subDay(), 'valid_to' => now()->addYear(), 'effective_from' => now()->subDay(), 'effective_to' => now()->addYear(), 'status' => 'active']);
            $rows['tier'] = ShippingRateDetail::create(['rate_id' => $rows['rate']->id, 'shipping_rate_id' => $rows['rate']->id, 'weight_from' => 0, 'weight_to' => 999999, 'min_weight' => 0, 'max_weight' => 999999, 'price_per_kg' => 400000, 'price' => 400000, 'price_type' => 'fixed']);
            $rows['order'] = Order::create(['order_code' => 'FF-'.$tag, 'customer_id' => $rows['customer']->id, 'created_by' => $rows['user']->id, 'status' => 'receiving', 'product_total_vnd' => 1000000, 'product_total_cny' => 400, 'exchange_rate' => 2500, 'exchange_rate_locked_at' => now()]);
            $order = $rows['order'];
            $order->forceFill(['service_order_kind' => 'purchase', 'purchase_fee_eligible' => true])->save();
            $card = FeeRateCard::with('details')->firstOrFail();
            $snapshot = $progressive
                ? app(\App\Services\Fees\PurchaseFeeCalculator::class)->calculate(1000000, [
                    ['amount_from_vnd'=>0, 'amount_to_vnd'=>500000, 'percentage'=>'3'],
                    ['amount_from_vnd'=>500001, 'amount_to_vnd'=>null, 'percentage'=>'2.5'],
                ], 'progressive_tier')
                : ['calculation_method' => 'flat_tier', 'rounding' => 'HALF_UP'];
            $amount = $progressive ? 27500 : 30000;
            $rows['charge'] = OrderServiceCharge::create(['order_id' => $order->id, 'service_id' => $card->service_id, 'rate_card_id' => $card->id, 'rate_detail_id' => $progressive ? null : $card->details->first()->id, 'charge_key' => 'PURCHASE:'.$order->id, 'base_amount_vnd' => 1000000, 'percentage' => $progressive ? null : '3.0000', 'gross_amount_vnd' => $amount, 'final_amount_vnd' => $amount, 'status' => 'confirmed', 'confirmed_by' => $rows['user']->id, 'confirmed_at' => now(), 'calculation_snapshot' => $snapshot]);
            for ($i = 0; $i < 2; $i++) {
                $cn = CnPackage::create(['warehouse_id' => $rows['cn']->id, 'order_id' => $order->id, 'tracking_number' => 'FF-'.$tag.'-'.$i, 'carrier' => 'QA', 'weight' => 1, 'status' => 'matched', 'created_by' => $rows['user']->id]);
                $cnIds[] = $cn->id;
                $rows['batch']->packages()->attach($cn->id);
                $vn = VnPackage::create(['vn_batch_receipt_id' => $rows['receipt']->id, 'cn_batch_id' => $rows['batch']->id, 'cn_package_id' => $cn->id, 'tracking_number_snapshot' => $cn->tracking_number, 'actual_weight' => 1, 'inspection_status' => VnPackage::STATUS_INSPECTED, 'payment_status' => 'unpaid', 'delivery_status' => 'inspected', 'received_at' => now()]);
                $vnIds[] = $vn->id;
            }
            $quotes = [];
            foreach ($vnIds as $id) {
                $preview = app(\App\Services\Payments\PaymentVoucherService::class)->preview(['package_ids' => [$id]]);
                $quotes[$id] = json_encode(['storage_quote_hash' => $preview['storage_quote_hash'],
                    'customs_tax_quote_hash' => $preview['customs_tax_quote_hash'] ?? null], JSON_THROW_ON_ERROR);
            }
            DB::beginTransaction();
            Customer::lockForUpdate()->findOrFail($rows['customer']->id);
            $code = <<<'PHP'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->loadEnvironmentFrom('.env.testing');$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql',config('database.connections.mysql.database'),config('database.test_database_name'),config('database.connections.mysql.host'),config('database.connections.mysql.port'),config('database.test_database_host'),config('database.test_database_port'),config('database.connections.mysql.username'),config('database.test_database_username'));
config(['business.writes_enabled'=>true,'business.financial_writes_enabled'=>true]);Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail((int)$argv[2]));
$service = app(App\Services\Payments\PaymentVoucherService::class);
$input = ['package_ids'=>[(int)$argv[1]], 'request_uuid'=>(string)Illuminate\Support\Str::uuid(),
    'delivery_method'=>'pickup_at_warehouse', 'payment_method_expected'=>'cash'];
$preview = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
file_put_contents($argv[3], 'ready');
try {
    $v = $service->create($input + ['storage_quote_hash'=>$preview['storage_quote_hash'],
        'customs_tax_quote_hash'=>$preview['customs_tax_quote_hash'] ?? null]);
    echo 'ok:'.$v->id;
} catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    echo 'http:'.$e->getStatusCode().':'.$e->getMessage();
}
PHP;
            foreach ($vnIds as $i => $id) {
                $signals[$i] = storage_path('full-fee-race-'.$tag.'-'.$i);
                $workers[$i] = new Process([PHP_BINARY, '-r', $code, (string) $id, (string) $rows['user']->id, $signals[$i], $quotes[$id]], base_path());
                $workers[$i]->setTimeout(40);
                $workers[$i]->start();
            }
            $until = microtime(true) + 15;
            while ((! is_file($signals[0]) || ! is_file($signals[1])) && microtime(true) < $until) {
                usleep(20000);
            }
            $this->assertFileExists($signals[0]);
            $this->assertFileExists($signals[1]);
            DB::commit();
            $out = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $out[] = trim($worker->getOutput());
            }
            $this->assertSame(1, count(array_filter($out, fn ($s) => str_starts_with($s, 'ok:'))), json_encode($out));
            $this->assertSame(1, count(array_filter($out, fn ($s) => in_array(substr($s,0,8), ['http:409', 'http:422'], true))), json_encode($out));
            $voucher = PaymentVoucher::where('customer_id', $rows['customer']->id)->sole();
            $this->assertSame(1400000 + $amount, (int) $voucher->total_amount);
            $this->assertSame($amount, (int) $voucher->items()->where('item_type', 'purchase_fee')->sum('amount'));
            $this->assertSame(1, $voucher->items()->where('item_type', 'purchase_fee')->count());
            $this->assertSame($voucher->id, $rows['charge']->fresh()->active_voucher_id);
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
            $customer = $rows['customer'] ?? null;
            $voucherIds = $customer ? PaymentVoucher::where('customer_id', $customer->id)->pluck('id') : [];
            if (isset($rows['charge'])) {
                DB::table('order_service_charges')->where('id', $rows['charge']->id)->update(['active_voucher_id' => null]);
            }
            DB::table('vn_packages')->whereIn('id', $vnIds)->update(['payment_voucher_id' => null]);
            $deliveryIds = DB::table('delivery_requests')->whereIn('payment_voucher_id', $voucherIds)->pluck('id');
            DB::table('delivery_addresses')->whereIn('delivery_request_id', $deliveryIds)->delete();
            DB::table('delivery_requests')->whereIn('id', $deliveryIds)->delete();
            DB::table('payment_voucher_items')->whereIn('payment_voucher_id', $voucherIds)->delete();
            DB::table('payment_voucher_packages')->whereIn('payment_voucher_id', $voucherIds)->delete();
            DB::table('payment_vouchers')->whereIn('id', $voucherIds)->delete();
            DB::table('vn_packages')->whereIn('id', $vnIds)->delete();
            DB::table('cn_batch_packages')->whereIn('cn_package_id', $cnIds)->delete();
            DB::table('cn_packages')->whereIn('id', $cnIds)->delete();
            if (isset($rows['charge'])) {
                DB::table('order_service_charges')->where('id', $rows['charge']->id)->delete();
            }if (isset($rows['order'])) {
                DB::table('orders')->where('id', $rows['order']->id)->delete();
            }
            foreach (['tier', 'rate', 'receipt', 'batch', 'vn', 'cn'] as $key) {
                if (isset($rows[$key])) {
                    $rows[$key]->delete();
                }
            }
            if (isset($rows['user'])) {
                AuditLog::where('user_id', $rows['user']->id)->delete();
            }foreach (['user', 'role', 'customer'] as $key) {
                if (isset($rows[$key])) {
                    $rows[$key]->delete();
                }
            }
        }
    }
}
