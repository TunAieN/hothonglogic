<?php

namespace Tests\Feature;

use App\Models\{CnBatch, CnPackage, Customer, Order, PaymentAccount, Role, User};
use App\Services\Orders\{ConsignmentIntake, CrossBorderShipping};
use App\Services\Payments\{ConsignmentShippingDeposit, PaymentVoucherService};
use App\Services\Warehouses\China\ConsignmentReceiving;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Committed QA-only fixtures are retained with an ID manifest for real parallel workers. */
class ConsignmentBatchConcurrencyTest extends TestCase
{
    public function test_two_staff_workers_cannot_split_the_same_consignment_group_across_batches(): void
    {
        $this->assertApprovedMysqlTestConnection();
        config(['cross_border.enabled' => true, 'consignment.enabled' => true, 'sepay.deposit_auto_confirmation_enabled' => false]);
        $tag = Str::random(12);
        $fixture = DB::transaction(function () use ($tag) {
            foreach ([['cn_warehouses', 'QC', 'Quang Chau'], ['vn_warehouses', 'VN', 'Hà Nội']] as [$table, $code, $name]) {
                if (! DB::table($table)->where('code', $code)->exists()) DB::table($table)->insert(['code' => $code, 'name' => $name, 'address' => 'QA TEST ONLY', 'status' => 'active']);
            }
            $this->seed(\Database\Seeders\CrossBorderFoundationSeeder::class);
            $role = Role::create(['name' => 'QA TEST consignment race '.$tag, 'permissions' => ['all']]);
            $actors = [User::factory()->create(['role_id' => $role->id, 'status' => 'active']), User::factory()->create(['role_id' => $role->id, 'status' => 'active'])];
            Auth::login($actors[0]);
            $customer = Customer::create(['code' => 'QA-KG-RACE-'.$tag, 'name' => 'QA TEST ONLY parallel consignment', 'phone' => '0900000090', 'status' => 'active']);
            $offering = app(CrossBorderShipping::class)->offerings()->with(['route', 'service'])->whereHas('service', fn ($q) => $q->where('code', 'normal'))->orderBy('id')->firstOrFail();
            $warehouse = DB::table('cn_warehouses')->where('id', $offering->route->cn_warehouse_id)->lockForUpdate()->first();
            DB::table('cn_warehouses')->where('id', $warehouse->id)->update(['consignment_enabled' => true,
                'consignment_address' => json_encode(['recipient' => 'QA TEST warehouse', 'phone' => 'QA-NOT-LIVE', 'address_zh' => 'QA TEST ONLY'])]);
            $rates = DB::table('shipping_rates')->where('cross_border_route_id', $offering->route_id)->where('cross_border_service_id', $offering->service_id)->get(['id', 'status']);
            abort_if($rates->isEmpty(), 422, 'QA retail tariff fixture missing.');
            DB::table('shipping_rates')->whereIn('id', $rates->pluck('id'))->update(['status' => 'active']);
            $oldDefaults = PaymentAccount::where('is_default', true)->pluck('id');
            PaymentAccount::whereIn('id', $oldDefaults)->update(['is_default' => false]);
            $bank = PaymentAccount::create(['bank_name' => 'QA TEST ONLY', 'bank_code' => 'QA', 'account_number' => 'QA-NOT-LIVE-'.$tag,
                'account_holder' => 'QA TEST ONLY', 'is_default' => true, 'is_active' => true]);
            $order = app(ConsignmentIntake::class)->create($customer->id, null, ['idempotency_key' => (string) Str::uuid(),
                'cn_warehouse_id' => $warehouse->id, 'cross_border_service_id' => $offering->service_id, 'cross_border_route_id' => $offering->route_id,
                'terms_version' => 'qa-race-v1', 'accept_terms' => true, 'consent_evidence' => 'QA TEST fixture consent, no live customer request.',
                'items' => [['product_name' => 'QA TEST parallel SKU', 'quantity' => 2,
                    'trackings' => [['code' => 'QA-TRACK-'.$tag.'-0', 'quantity' => 1], ['code' => 'QA-TRACK-'.$tag.'-1', 'quantity' => 1]]]]], $actors[0]->id);
            $receiving = app(ConsignmentReceiving::class); $packages = [];
            for ($i = 0; $i < 2; $i++) {
                $tracking = $order->orderTrackings()->where('tracking_number', strtoupper('QA-TRACK-'.$tag.'-'.$i))->firstOrFail();
                $package = CnPackage::create(['order_id' => $order->id, 'order_tracking_id' => $tracking->id, 'warehouse_id' => $warehouse->id,
                    'tracking_number' => $tracking->tracking_number, 'status' => 'matched', 'received_at' => now(), 'package_condition' => 'intact',
                    'weight' => 5, 'actual_length' => 10, 'actual_width' => 20, 'actual_height' => 30]);
                $package->packageItems()->create(['order_item_id' => $order->items()->value('id'), 'quantity' => 1]);
                app(CrossBorderShipping::class)->inherit($package);
                $receiving->verify($package->id, $actors[0]->id, ['evidence' => 'QA TEST verified physical SKU fixture.', 'items' => [['order_item_id' => $order->items()->value('id'), 'quantity' => 1]]]);
                $receiving->finish($package->id, $actors[0]->id);
                $packages[] = $package->id;
            }
            $deposit = app(ConsignmentShippingDeposit::class);
            $quote = $deposit->quote($order);
            $voucher = $deposit->create($order->id, ['idempotency_key' => (string) Str::uuid(), 'scope_hash' => $quote['scope_hash'], 'quote_hash' => $quote['quote_hash']]);
            app(PaymentVoucherService::class)->confirmTransaction($voucher->id, ['amount' => $quote['deposit_amount_vnd'], 'payment_method' => 'cash',
                'idempotency_key' => (string) Str::uuid(), 'note' => 'QA TEST ONLY synthetic receipt; no real cash.']);
            $batches = [];
            foreach (range(0, 1) as $i) {
                $batch = new CnBatch(['batch_code' => 'QA-KG-RACE-'.$tag.'-'.$i, 'warehouse_id' => $warehouse->id,
                    'destination_warehouse_id' => $offering->route->vn_warehouse_id, 'shipping_type' => 'normal', 'status' => 'pending']);
                $batch->forceFill(['cross_border_service_id' => $offering->service_id, 'cross_border_route_id' => $offering->route_id,
                    'logistics_partner_id' => $offering->partner_id])->save();
                $batches[] = $batch->id;
            }
            // Restore shared QA configuration before committing fixtures. No worker needs a live tariff or bank configuration.
            DB::table('cn_warehouses')->where('id', $warehouse->id)->update(['consignment_enabled' => $warehouse->consignment_enabled, 'consignment_address' => $warehouse->consignment_address]);
            foreach ($rates as $rate) DB::table('shipping_rates')->where('id', $rate->id)->update(['status' => $rate->status]);
            $bank->update(['is_default' => false]); PaymentAccount::whereIn('id', $oldDefaults)->update(['is_default' => true]);
            return ['order_id' => $order->id, 'customer_id' => $customer->id, 'actors' => array_map(fn ($actor) => $actor->id, $actors),
                'package_ids' => $packages, 'batch_ids' => $batches, 'voucher_id' => $voucher->id];
        });
        $worker = <<<'PHP'
require 'vendor/autoload.php'; $app=require 'bootstrap/app.php'; $app->loadEnvironmentFrom('.env.testing'); $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db=config('database.connections.mysql'); App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql',$db['database'],'logistics_system_test',$db['host'],$db['port'],'127.0.0.1',3311,$db['username'],'viettrung_qa_runner');
config(['business.writes_enabled'=>true,'business.financial_writes_enabled'=>true,'cross_border.enabled'=>true,'consignment.enabled'=>true]);
Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail((int)$argv[1])); file_put_contents($argv[4],'ready');
try { $batch=app(App\GraphQL\Resolvers\CnBatchResolver::class)->addPackages(null,['input'=>['cn_batch_id'=>(int)$argv[2],'cn_package_ids'=>json_decode($argv[3],true)]]); echo json_encode(['ok'=>true,'batch_id'=>$batch->id]); }
catch(App\Exceptions\CnPackageInputException $error) { echo json_encode(['ok'=>false,'http'=>$error->status,'code'=>$error->errorCode,'message'=>$error->getMessage()]); }
catch(Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) { echo json_encode(['ok'=>false,'http'=>$error->getStatusCode(),'message'=>$error->getMessage()]); }
PHP;
        $processes = []; $signals = []; $results = [];
        try {
            DB::beginTransaction(); Order::lockForUpdate()->findOrFail($fixture['order_id']);
            foreach ([0, 1] as $i) {
                $signals[] = storage_path('qa-consignment-race-'.$tag.'-'.$i);
                $process = new Process([PHP_BINARY, '-r', $worker, (string) $fixture['actors'][$i], (string) $fixture['batch_ids'][$i], json_encode($fixture['package_ids']), $signals[$i]], base_path());
                $process->setTimeout(40); $process->start(); $processes[] = $process;
            }
            $until = microtime(true) + 15;
            while (count(array_filter($signals, 'is_file')) !== 2 && microtime(true) < $until) usleep(20000);
            foreach ($signals as $signal) $this->assertFileExists($signal);
            DB::commit();
            foreach ($processes as $process) { $this->assertSame(0, $process->wait(), $process->getErrorOutput()); $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR); }
            $this->assertSame(1, count(array_filter($results, fn ($result) => $result['ok'])));
            $this->assertSame(1, count(array_filter($results, fn ($result) => ! $result['ok'] && in_array($result['http'], [409, 422], true))));
            $links = DB::table('cn_batch_packages')->whereIn('cn_package_id', $fixture['package_ids'])->get();
            $this->assertCount(2, $links);
            $this->assertSame(1, $links->pluck('cn_batch_id')->unique()->count());
        } finally {
            if (DB::transactionLevel()) DB::rollBack();
            foreach ($processes as $process) if ($process->isRunning()) $process->stop();
            foreach ($signals as $signal) if (is_file($signal)) unlink($signal);
            $evidenceDir = base_path('../artifacts/consignment-vas-race');
            if (! is_dir($evidenceDir)) mkdir($evidenceDir, 0777, true);
            file_put_contents($evidenceDir.'/qa-consignment-race-'.$tag.'.json', json_encode(['fixture' => $fixture, 'results' => $results], JSON_PRETTY_PRINT));
        }
    }
}
