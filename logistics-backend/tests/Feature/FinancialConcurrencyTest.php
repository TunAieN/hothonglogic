<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerBalanceLedger, FinancialAdjustment, FinancialActionReceipt, Order, OrderServiceCharge, PaymentVoucher, Role, SupportCase, User};
use App\Services\Fees\PurchaseFeeService;
use App\Services\Finance\{FinancialAdjustmentService, PaymentAllocationService};
use App\Services\Payments\PaymentVoucherService;
use App\Services\Support\CaseRefundService;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Committed, explicitly tagged QA3311 fixtures are retained with an ID manifest. */
class FinancialConcurrencyTest extends TestCase
{
    private array $workers=[];
    private function race(array $jobs, Customer $customer, User $actor): array
    {
        $paths=[];$tag=Str::random(12);$results=[];
        DB::beginTransaction();Customer::lockForUpdate()->findOrFail($customer->id);
        $code= <<<'PHP'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->loadEnvironmentFrom('.env.testing');$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql',config('database.connections.mysql.database'),config('database.test_database_name'),config('database.connections.mysql.host'),config('database.connections.mysql.port'),config('database.test_database_host'),config('database.test_database_port'),config('database.connections.mysql.username'),config('database.test_database_username'));
config(['business.writes_enabled'=>true,'business.financial_writes_enabled'=>true,'financial_adjustments.enabled'=>true,'purchase_fees.enabled'=>true]);
$actor=App\Models\User::findOrFail((int)$argv[1]);Illuminate\Support\Facades\Auth::login($actor);$job=json_decode($argv[2],true,512,JSON_THROW_ON_ERROR);file_put_contents($argv[3],'ready');
try{
 if($job['type']==='receipt')$result=app(App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($job['voucher'],$job['input']);
 elseif($job['type']==='post')$result=app(App\Services\Finance\FinancialAdjustmentService::class)->act(App\Models\SupportCase::findOrFail($job['case']),App\Models\FinancialAdjustment::findOrFail($job['document']),$job['input'],$actor);
 else $result=app(App\Services\Support\CaseRefundService::class)->advance(App\Models\SupportCase::findOrFail($job['case']),$job['refund'],$job['input'],$actor);
 echo json_encode(['ok'=>true,'id'=>$result->id]);
}catch(Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){echo json_encode(['http'=>$e->getStatusCode(),'message'=>$e->getMessage()]);}
PHP;
        try{
            foreach($jobs as $i=>$job){
                $paths[$i]=storage_path('qa-financial-race-'.$tag.'-'.$i);
                $p=new Process([PHP_BINARY,'-r',$code,(string)$actor->id,json_encode($job,JSON_THROW_ON_ERROR),$paths[$i]],base_path());
                $p->setTimeout(40);$p->start();$this->workers[]=$p;
            }
            $until=microtime(true)+15;
            while(count(array_filter($paths,'is_file'))!==count($paths) && microtime(true)<$until)usleep(20000);
            foreach($paths as $path)$this->assertFileExists($path);
            DB::commit();
            foreach(array_slice($this->workers,-count($jobs)) as $p){$this->assertSame(0,$p->wait(),$p->getErrorOutput());$results[]=json_decode($p->getOutput(),true,512,JSON_THROW_ON_ERROR);}
            return $results;
        }finally{
            if(DB::transactionLevel())DB::rollBack();
            foreach($this->workers as $p)if($p->isRunning())$p->stop();
            foreach($paths as $path)if(is_file($path))unlink($path);
        }
    }

    public function test_real_parallel_receipt_posting_and_refund_workers_preserve_exactly_once_money(): void
    {
        $this->assertApprovedMysqlTestConnection();config(['financial_adjustments.enabled'=>true,'purchase_fees.enabled'=>true]);
        $tag=Str::random(12);
        $role=Role::create(['name'=>'QA TEST FIN race '.$tag,'permissions'=>['all']]);
        $actor=User::factory()->create(['role_id'=>$role->id,'status'=>'active']);Auth::login($actor);
        $reviewer=User::factory()->create(['role_id'=>$role->id,'status'=>'active']);
        $customer=Customer::create(['code'=>'QA-FIN-RACE-'.$tag,'name'=>'QA TEST concurrent financial fixture','phone'=>'0900000090','status'=>'active']);
        $order=Order::create(['order_code'=>'QA-FIN-RACE-'.$tag,'customer_id'=>$customer->id,'status'=>'pending','product_total_vnd'=>1800000,
            'product_total_cny'=>500,'exchange_rate'=>3600,'exchange_rate_locked_at'=>now()]);
        $item=$order->items()->create(['product_name'=>'QA TEST race goods','price_cny'=>500,'quantity'=>1,'subtotal_vnd'=>1800000]);
        app(PurchaseFeeService::class)->enrollPurchase($order);$fee=app(PurchaseFeeService::class)->confirm($order);
        // The real currently published QA card must match the approved example.
        $this->assertSame(54000,$fee->final_amount_vnd);
        $voucher=PaymentVoucher::create(['voucher_code'=>'QA-FIN-RACE-'.$tag,'order_id'=>$order->id,'customer_id'=>$customer->id,
            'voucher_type'=>'shipping','status'=>'waiting_payment','subtotal'=>1854000,'total_amount'=>1854000,'paid_amount'=>0]);
        $voucher->items()->create(['item_type'=>'order_amount','description'=>'QA TEST race goods','quantity'=>1,'amount'=>1800000,'unit_price'=>1800000]);
        DB::transaction(function()use($voucher,$fee){app(PurchaseFeeService::class)->bill($voucher,[$fee->toArray()]);app(PaymentAllocationService::class)->initialize($voucher);});
        $case=SupportCase::create(['code'=>'QA-FIN-RACE-'.$tag,'customer_id'=>$customer->id,'order_id'=>$order->id,'type'=>'refund','category'=>'payment',
            'title'=>'QA TEST financial race','description'=>'QA TEST ONLY, no real transaction or external claim','status'=>'verifying','idempotency_key'=>(string)Str::uuid(),'request_hash'=>str_repeat('c',64)]);
        $evidence=$case->attachments()->create(['path'=>'qa/financial-race.pdf','name'=>'QA TEST fixture.pdf','mime'=>'application/pdf','size'=>100,'internal'=>true]);
        \App\Models\CaseResolution::create(['support_case_id'=>$case->id,'plan'=>'refund','root_cause'=>'shop_shortage','responsible_party'=>'shop',
            'findings'=>'QA TEST verified fixture basis','proposed_by'=>$actor->id,'approved_by'=>$reviewer->id,'approved_at'=>now(),'version'=>2,'evidence_attachment_id'=>$evidence->id]);
        $financial=app(FinancialAdjustmentService::class);
        $approved=function()use($financial,$case,$order,$item,$evidence,$actor,$reviewer){
            $doc=$financial->propose($case,['order_id'=>$order->id,'policy_reason'=>'shop_missing','goods'=>[['order_item_id'=>$item->id,'amount_vnd'=>300000,'affected_quantity'=>0]],
                'reason'=>'QA TEST concurrent credit basis','evidence_attachment_id'=>$evidence->id,'idempotency_key'=>(string)Str::uuid()],$actor);
            foreach(['submit','approve'] as $action)$doc=$financial->act($case,$doc,['action'=>$action,'version'=>$doc->version,'note'=>'QA TEST independently approved basis','idempotency_key'=>(string)Str::uuid()],$action==='approve'?$reviewer:$actor);
            return $doc;
        };
        $doc=$approved();$input=['amount'=>200000,'payment_method'=>'cash','note'=>'QA TEST ONLY synthetic receipt, no real cash','idempotency_key'=>(string)Str::uuid()];
        $job=['type'=>'receipt','voucher'=>$voucher->id,'input'=>$input];$replay=$this->race([$job,$job],$customer,$actor);
        $this->assertTrue($replay[0]['ok']);$this->assertSame($replay[0]['id'],$replay[1]['id']);
        $this->assertSame(1,$voucher->transactions()->count());$this->assertSame(200000,(int)$voucher->transactions()->sum('amount'));
        $post=['action'=>'post','version'=>$doc->version,'note'=>'QA TEST concurrent independent posting','idempotency_key'=>(string)Str::uuid()];
        $job['input']['idempotency_key']=(string)Str::uuid();
        $mixed=$this->race([$job,['type'=>'post','case'=>$case->id,'document'=>$doc->id,'input'=>$post]],$customer,$actor);
        foreach($mixed as $result)$this->assertTrue($result['ok'],json_encode($result));
        $this->assertSame(1145000,(int)$voucher->fresh()->remaining_amount);
        $payments=app(PaymentVoucherService::class);$paid=$payments->confirmTransaction($voucher->id,array_replace($input,['amount'=>1145000,'idempotency_key'=>(string)Str::uuid()]));
        $second=$approved();$financial->act($case,$second,array_replace($post,['version'=>$second->version,'idempotency_key'=>(string)Str::uuid()]),$actor);
        $tx=$voucher->transactions()->latest('id')->firstOrFail();$refunds=app(CaseRefundService::class);
        $refund=$refunds->propose($case,['financial_adjustment_id'=>$second->id,'amount_vnd'=>309000,'reason'=>'QA TEST actual allocated surplus','payment_transaction_id'=>$tx->id,
            'settlement_method'=>'wallet','idempotency_key'=>(string)Str::uuid()],$actor);
        $base=['note'=>'QA TEST independently checked refund','basis_attachment_id'=>$evidence->id];
        $refunds->advance($case,$refund->id,$base+['action'=>'review','reviewed_eligible_vnd'=>1145000,'idempotency_key'=>(string)Str::uuid()],$actor);
        $refunds->advance($case,$refund->id,$base+['action'=>'approve','idempotency_key'=>(string)Str::uuid()],$reviewer);
        $job=['type'=>'refund','case'=>$case->id,'refund'=>$refund->id,'input'=>$base+['action'=>'execute','idempotency_key'=>(string)Str::uuid()]];
        $other=$job;$other['input']['idempotency_key']=(string)Str::uuid();$executed=$this->race([$job,$other],$customer,$actor);
        foreach($executed as $result)$this->assertTrue($result['ok'],json_encode($result));
        $this->assertSame(1,CustomerBalanceLedger::where('customer_id',$customer->id)->count());
        $this->assertSame(309000,app(\App\Services\Payments\CustomerLedgerService::class)->balance($customer->id,true));
        $this->assertSame(0,(int)$voucher->fresh()->remaining_amount);
        $this->assertSame(0,app(PaymentAllocationService::class)->position($voucher->fresh())['excess_vnd']);
        $this->assertSame(1545000,(int)$voucher->transactions()->sum('amount'));$this->assertSame(1854000,(int)$voucher->fresh()->total_amount);
        $this->assertSame(1,$voucher->invoice()->count());
        file_put_contents(base_path('../artifacts/purchase-fees-final/concurrency-'.$tag.'.json'),json_encode([
            'qa_only'=>true,'database'=>'logistics_system_test:3311','customer_id'=>$customer->id,'order_id'=>$order->id,'voucher_id'=>$voucher->id,
            'case_id'=>$case->id,'adjustment_ids'=>[$doc->id,$second->id],'refund_id'=>$refund->id,'transaction_ids'=>$voucher->transactions()->pluck('id'),
            'receipt_workers'=>$replay,'posting_receipt_workers'=>$mixed,'refund_workers'=>$executed,'position'=>$voucher->fresh()->financial_position],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    }
}
