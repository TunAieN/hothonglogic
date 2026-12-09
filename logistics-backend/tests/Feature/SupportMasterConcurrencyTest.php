<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerPaymentIntent;
use App\Models\Order;
use App\Models\OrderPurchaseAssignment;
use App\Models\PaymentAccount;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\SepayWebhookEvent;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Orders\PurchaseOwnershipService;
use App\Services\Support\CaseHandlingService;
use App\Services\Support\SupportCaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SupportMasterConcurrencyTest extends TestCase
{
    public static function modes(): array
    {
        return [['owner'], ['cancel'], ['accept_cancel'], ['work_claim'], ['webhook_cancel'], ['case_claim'], ['cancel_request']];
    }

    #[DataProvider('modes')]
    public function test_real_workers_share_locks_and_keep_single_ownership_or_cancellation(string $mode): void
    {
        $this->assertApprovedMysqlTestConnection();
        config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true]);
        $suffix = Str::random(12);
        $role = Role::create(['key' => 'qa_race_'.$suffix, 'name' => 'QA support race '.$suffix, 'permissions' => ['all']]);
        $actors = collect(range(1, 3))->map(fn () => User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'department' => in_array($mode, ['case_claim', 'work_claim'], true) ? 'customer_service' : 'sales']));
        $customer = Customer::create(['code' => 'QA-RACE-'.$suffix, 'name' => 'QA isolated concurrency', 'phone' => '0900000000', 'email' => $suffix.'@example.test', 'status' => 'active']);
        $account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => '+849'.random_int(10000000, 99999999), 'password' => 'QA-only-password', 'status' => 'active', 'email_verified_at' => now()]);
        $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-RACE-'.$suffix, 'status' => 'pending', 'creation_source' => 'customer_portal', 'submitted_at' => now(), 'submitted_by_customer_account_id' => $account->id, 'total_amount' => 0]);
        $case = null;
        $work = null;
        $bank = null;
        $intent = null;
        $voucher = null;
        $workers = [];
        $signals = [];
        $key = (string) Str::uuid();
        try {
            if ($mode === 'accept_cancel') {
                app(PurchaseOwnershipService::class)->change($order, ['action' => 'assign', 'version' => 0, 'owner_id' => $actors[1]->id, 'reason' => 'QA race initial assignment', 'idempotency_key' => (string) Str::uuid()], $actors[0]);
            }
            if (in_array($mode, ['work_claim', 'case_claim'], true)) {
                $case = app(SupportCaseService::class)->create(['type' => 'support', 'category' => 'consultation', 'title' => 'QA concurrent work claim', 'description' => 'Receive exactly one copy of department work.', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $actors[0], $customer->id, null);
                if ($mode === 'work_claim') {
                app(SupportCaseService::class)->update($case, ['version' => $case->version, 'assigned_to' => $actors[0]->id, 'status' => 'verifying'], $actors[0]);
                $work = app(CaseHandlingService::class)->work($case, ['kind' => 'shop_verification', 'department' => 'sales', 'title' => 'QA one department work', 'assignment_mode' => 'queue', 'idempotency_key' => (string) Str::uuid()], $actors[0]);
                }
            }
            if ($mode === 'webhook_cancel') {
                $bank = PaymentAccount::create(['bank_name' => 'QA Bank', 'bank_code' => 'MB', 'account_number' => 'QA'.Str::random(10), 'account_holder' => 'QA ONLY', 'is_active' => true, 'is_default' => false]);
                $order->update(['status' => 'awaiting_deposit', 'deposit_amount_vnd' => 10000, 'deposit_paid_amount_vnd' => 0, 'deposit_remaining_amount_vnd' => 10000, 'deposit_status' => 'pending']);
                $voucher = PaymentVoucher::create(['voucher_code' => 'QA-RACE-'.Str::random(10), 'order_id' => $order->id, 'customer_id' => $customer->id, 'voucher_type' => 'deposit', 'status' => 'waiting_payment', 'total_amount' => 10000, 'paid_amount' => 0]);
                $intent = CustomerPaymentIntent::create(['customer_id' => $customer->id, 'payment_voucher_id' => $voucher->id, 'payment_account_id' => $bank->id, 'type' => 'voucher_payment', 'reference' => 'VT'.strtoupper(bin2hex(random_bytes(12))), 'amount_vnd' => 10000, 'idempotency_key' => (string) Str::uuid(), 'status' => 'pending', 'expires_at' => now()->addHour(), 'metadata' => ['verified_bank_code' => 'MB', 'verified_account_number' => $bank->account_number]]);
            }
            DB::beginTransaction();
            Customer::lockForUpdate()->findOrFail($customer->id);
            if ($case) {
                SupportCase::lockForUpdate()->findOrFail($case->id);
            }
            $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app=require 'bootstrap/app.php';$app->loadEnvironmentFrom('.env.testing');$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql',config('database.connections.mysql.database'),config('database.test_database_name'),config('database.connections.mysql.host'),config('database.connections.mysql.port'),config('database.test_database_host'),config('database.test_database_port'),config('database.connections.mysql.username'),config('database.test_database_username'));
            config(['business.writes_enabled'=>true,'business.financial_writes_enabled'=>true]);$s=json_decode($argv[1],true);$index=(int)$argv[2];file_put_contents($argv[3],'ready');
            try {
              $order=App\Models\Order::findOrFail($s['order']);
              if($s['mode']==='webhook_cancel' && $index===1) {
                $bank=App\Models\PaymentAccount::findOrFail($s['bank']);$intent=App\Models\CustomerPaymentIntent::findOrFail($s['intent']);
                config(['sepay.enabled'=>true,'sepay.deposit_auto_confirmation_enabled'=>true,'sepay.verified_accounts'=>[['enabled'=>true,'payment_account_id'=>$bank->id,'sepay_account_id'=>'qa','bank_code'=>'MB','account_number'=>$bank->account_number]]]);
                $payload=['id'=>'qa-cancel-race-'.$intent->id,'gateway'=>'MB','accountNumber'=>$bank->account_number,'code'=>$intent->reference,'transferAmount'=>10000,'transferType'=>'in'];
                $event=app(App\Services\Payments\SepayWebhookService::class)->ingest($payload,json_encode($payload));
                if(!in_array($event->status,['processed','reconciliation_needed'],true))throw new RuntimeException($event->status);
              }
              elseif($s['mode']==='owner')app(App\Services\Orders\PurchaseOwnershipService::class)->change($order,['action'=>'assign','version'=>0,'owner_id'=>$s['actors'][$index+1],'reason'=>'QA simultaneous owner claim','idempotency_key'=>$s['keys'][$index]],App\Models\User::findOrFail($s['actors'][0]));
              elseif($s['mode']==='case_claim')app(App\Services\Support\SupportCaseService::class)->claim(App\Models\SupportCase::findOrFail($s['case']),['version'=>1],App\Models\User::findOrFail($s['actors'][$index+1]));
              elseif($s['mode']==='work_claim'){$r=Illuminate\Http\Request::create('/api/support-cases/my-work/'.$s['work'].'/claim','POST',['version'=>1]);$r->setUserResolver(fn()=>App\Models\User::findOrFail($s['actors'][$index+1]));app(App\Http\Controllers\AssignedSupportWorkController::class)->claim($r,$s['work'],app(App\Services\Support\SupportWorkAccess::class));}
              elseif($s['mode']==='cancel_request')app(App\Services\Support\SupportCaseService::class)->create(['type'=>'cancel','category'=>'cancel','order_id'=>$order->id,'title'=>'QA duplicate cancel request','description'=>'QA concurrent cancellation support request','request_context'=>[],'idempotency_key'=>$s['keys'][$index]],null,$order->customer_id,$s['account']);
              elseif($s['mode']==='accept_cancel' && $index===0)app(App\Services\Orders\PurchaseOwnershipService::class)->change($order,['action'=>'accept','version'=>1,'idempotency_key'=>$s['keys'][0]],App\Models\User::findOrFail($s['actors'][1]));
              else app(App\Services\Orders\CustomerOrderCancellation::class)->cancel($order,App\Models\CustomerAccount::findOrFail($s['account']),['reason'=>'QA two tabs cancellation','idempotency_key'=>$s['cancel_key']]);
              echo 'ok';
            } catch(Symfony\Component\HttpKernel\Exception\HttpException $e){echo 'http:'.$e->getStatusCode();}
            PHP;
            $data = ['mode' => $mode, 'order' => $order->id, 'account' => $account->id, 'actors' => $actors->pluck('id')->all(), 'case' => $case?->id, 'work' => $work?->id, 'keys' => [(string) Str::uuid(), (string) Str::uuid()], 'cancel_key' => $key, 'bank' => $bank?->id, 'intent' => $intent?->id];
            for ($i = 0; $i < 2; $i++) {
                $signal = tempnam(sys_get_temp_dir(), 'support-master-');
                $signals[] = $signal;
                $p = new Process([PHP_BINARY, '-r', $code, json_encode($data), (string) $i, $signal], base_path(), ['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.support-master-race.php']);
                $p->setTimeout(30)->start();
                $workers[] = $p;
            }
            foreach ($signals as $i => $signal) {
                $until = microtime(true) + 10;
                while (file_get_contents($signal) !== 'ready' && $workers[$i]->isRunning() && microtime(true) < $until) {
                    usleep(20000);
                }$this->assertSame('ready', file_get_contents($signal), $workers[$i]->getErrorOutput());
            }
            DB::commit();
            $outputs = [];
            foreach ($workers as $p) {
                $this->assertSame(0, $p->wait(), $p->getErrorOutput());
                $outputs[] = trim($p->getOutput());
            }
            if ($mode === 'cancel_request') {
                $case = SupportCase::where('order_id', $order->id)->where('type', 'cancel')->first();
                $this->assertSame(['ok', 'ok'], $outputs);
                $this->assertSame(1, SupportCase::where('order_id', $order->id)->where('type', 'cancel')->count());
                $this->assertSame('pending', $order->fresh()->status);
            } elseif ($mode === 'cancel') {
                $this->assertSame(['ok', 'ok'], $outputs);
                $this->assertSame(1, AuditLog::where('action', 'customer_self_cancel')->where('entity_id', $order->id)->count());
            } else {
                $this->assertSame(1, count(array_filter($outputs, fn ($v) => $v === 'ok')));
                $this->assertSame(1, count(array_filter($outputs, fn ($v) => in_array($v, ['http:409', 'http:422', 'http:404'], true))));
            }
            if ($mode === 'webhook_cancel') {
                $this->assertNotSame('cancelled', $order->fresh()->status);
                $event = SepayWebhookEvent::where('payment_intent_id', $intent->id)->firstOrFail();
                $this->assertSame(10000, (int) $event->amount_vnd);
                $this->assertContains($event->status, ['processed', 'reconciliation_needed']);
                if ($event->status === 'processed') {
                    $this->assertSame(10000, (int) $voucher->transactions()->where('status', 'confirmed')->sum('amount'));
                } else {
                    $this->assertSame(0, (int) $voucher->transactions()->where('status', 'confirmed')->sum('amount'));
                }
            }
            if ($mode === 'owner') {
                $this->assertSame(1, OrderPurchaseAssignment::where('order_id', $order->id)->count());
            }
            if ($mode === 'accept_cancel') {
                $this->assertNotSame($order->fresh()->status === 'cancelled', (bool) OrderPurchaseAssignment::findOrFail($order->id)->accepted_at);
            }
            if ($mode === 'work_claim') {
                $this->assertContains($work->fresh()->assigned_to, $actors->pluck('id')->all());
                $this->assertSame(2, $work->fresh()->version);
            }
            if ($mode === 'case_claim') {
                $this->assertContains($case->fresh()->assigned_to, [$actors[1]->id, $actors[2]->id]);
                $this->assertSame(2, $case->fresh()->version);
                $this->assertSame(1, $case->actions()->where('action', 'case_claimed')->count());
            }
        } finally {
            while (DB::transactionLevel()) {
                DB::rollBack();
            }foreach ($workers as $p) {
                $p->stop();
            }foreach ($signals as $f) {
                unlink($f);
            }
            if ($case) {
                DB::table('case_staff_notifications')->where('support_case_id', $case->id)->delete();
                DB::table('case_work_items')->where('support_case_id', $case->id)->delete();
                DB::table('case_actions')->where('support_case_id', $case->id)->delete();
                DB::table('support_cases')->where('id', $case->id)->delete();
                AuditLog::where('entity_type', 'SupportCase')->where('entity_id', $case->id)->delete();
            }
            DB::table('customer_notifications')->where('customer_id', $customer->id)->delete();
            if ($intent) {
                DB::table('sepay_webhook_events')->where(fn ($q) => $q->where('payment_intent_id', $intent->id)->orWhere('provider_transaction_id', 'qa-cancel-race-'.$intent->id))->delete();
                $intent->delete();
            }
            if ($voucher) {
                $invoiceIds = DB::table('invoices')->where('payment_voucher_id', $voucher->id)->pluck('id');
                DB::table('invoice_items')->whereIn('invoice_id', $invoiceIds)->delete();
                DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
                DB::table('payment_transactions')->where('payment_voucher_id', $voucher->id)->delete();
                $voucher->delete();
            }
            $bank?->delete();
            DB::table('customer_notifications')->where('customer_id', $customer->id)->delete();
            OrderPurchaseAssignment::where('order_id', $order->id)->delete();
            AuditLog::whereIn('entity_type', ['Order', 'OrderPurchaseAssignment'])->where('entity_id', $order->id)->delete();
            $order->delete();
            $account->delete();
            $customer->delete();
            DB::table('case_staff_notifications')->whereIn('user_id', $actors->pluck('id'))->delete();
            User::whereIn('id',$actors->pluck('id'))->delete();
            $role->delete();
        }
    }
}
