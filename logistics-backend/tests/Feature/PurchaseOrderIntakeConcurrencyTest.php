<?php

namespace Tests\Feature;

use App\Models\{AuditLog, Customer, CustomerAccount, Order, OrderItem, OrderPurchaseAssignment, Role, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PurchaseOrderIntakeConcurrencyTest extends TestCase
{
    public static function races(): array { return [['confirm'], ['cancel'], ['assign']]; }

    #[DataProvider('races')]
    public function test_confirmation_serializes_with_other_confirmation_cancellation_or_assignment(string $mode): void
    {
        $this->assertApprovedMysqlTestConnection();
        $tag=Str::random(12);$workers=[];$signals=[];$order=$customer=$account=$role=null;$users=collect();
        try {
            $role=Role::create(['key'=>'qa_intake_race_'.$tag,'name'=>'QA intake race '.$tag,'permissions'=>['all']]);
            $users=collect(range(1,3))->map(fn()=>User::factory()->create(['role_id'=>$role->id,'department'=>'operations','status'=>'active']));
            $customer=Customer::create(['code'=>'QI-R-'.$tag,'name'=>'QA intake race','phone'=>'0900000000','status'=>'active']);
            $account=CustomerAccount::create(['customer_id'=>$customer->id,'email'=>$tag.'@example.test','phone_e164'=>'+849'.random_int(10000000,99999999),'password'=>'QA-only','status'=>'active','email_verified_at'=>now()]);
            $order=Order::create(['customer_id'=>$customer->id,'order_code'=>'QA-INTAKE-RACE-'.$tag,'status'=>'pending','creation_source'=>'customer_portal','submitted_at'=>now(),'submitted_by_customer_account_id'=>$account->id,'total_amount'=>0,'exchange_rate'=>3600,'product_total_cny'=>100,'product_total_vnd'=>360000,'currency'=>'VND']);
            OrderItem::create(['order_id'=>$order->id,'product_name'=>'QA SKU','quantity'=>1,'price_cny'=>100,'price_vnd'=>360000,'subtotal_cny'=>100,'subtotal_vnd'=>360000]);
            $state=['mode'=>$mode,'order'=>$order->id,'account'=>$account->id,'actors'=>$users->pluck('id')->all(),'keys'=>[(string)Str::uuid(),(string)Str::uuid()]];
            DB::beginTransaction();Customer::lockForUpdate()->findOrFail($customer->id);Order::lockForUpdate()->findOrFail($order->id);
            $code= <<<'PHP'
require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->loadEnvironmentFrom('.env.testing');$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql',config('database.connections.mysql.database'),config('database.test_database_name'),config('database.connections.mysql.host'),config('database.connections.mysql.port'),config('database.test_database_host'),config('database.test_database_port'),config('database.connections.mysql.username'),config('database.test_database_username'));
config(['business.writes_enabled'=>true,'business.financial_writes_enabled'=>true]);$s=json_decode($argv[1],true);$i=(int)$argv[2];file_put_contents($argv[3],'ready');
try{$o=App\Models\Order::findOrFail($s['order']);$actor=App\Models\User::findOrFail($s['actors'][$i]);Illuminate\Support\Facades\Auth::login($actor);
if($i===1&&$s['mode']==='cancel')app(App\Services\Orders\CustomerOrderCancellation::class)->cancel($o,App\Models\CustomerAccount::findOrFail($s['account']),['reason'=>'QA concurrent self cancellation','idempotency_key'=>$s['keys'][$i]]);
elseif($i===1&&$s['mode']==='assign')app(App\Services\Orders\PurchaseOwnershipService::class)->change($o,['action'=>'assign','owner_id'=>$s['actors'][2],'version'=>0,'reason'=>'QA coordinator concurrently assigns buyer','idempotency_key'=>$s['keys'][$i]],$actor);
else app(App\Services\Orders\PurchaseOwnershipService::class)->confirmReceipt($o,$actor,$s['keys'][$i]);
echo 'ok';}catch(Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){echo 'http:'.$e->getStatusCode();}catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage());exit(2);}
PHP;
            for($i=0;$i<2;$i++){$signals[$i]=storage_path('qa-intake-race-'.$tag.'-'.$i);$workers[$i]=new Process([PHP_BINARY,'-r',$code,json_encode($state),(string)$i,$signals[$i]],base_path());$workers[$i]->setTimeout(40);$workers[$i]->start();}
            $until=microtime(true)+15;while((!is_file($signals[0])||!is_file($signals[1]))&&microtime(true)<$until)usleep(20000);
            $this->assertFileExists($signals[0]);$this->assertFileExists($signals[1]);DB::commit();$out=[];
            foreach($workers as $worker){$this->assertSame(0,$worker->wait(),$worker->getErrorOutput());$out[]=trim($worker->getOutput());}
            $this->assertSame(1,count(array_filter($out,fn($v)=>$v==='ok')),json_encode($out));$this->assertSame(1,count(array_filter($out,fn($v)=>in_array($v,['http:409','http:422'],true))),json_encode($out));
            $order->refresh();$a=OrderPurchaseAssignment::find($order->id);$count=AuditLog::where('entity_type','Order')->where('entity_id',$order->id)->where('action','order_confirmed')->count();
            if($a?->accepted_at){$this->assertSame('pending',$order->status);$this->assertNull($order->exchange_rate_locked_at);$this->assertNotNull($a?->accepted_at);$this->assertSame($a->owner_id,$order->approved_by);$this->assertSame(1,$count);}
            else{$this->assertSame(0,$count);$this->assertNull($order->approved_by);if($mode==='cancel'){$this->assertSame('cancelled',$order->status);$this->assertNull($a);}else{$this->assertSame('pending',$order->status);$this->assertSame($users[2]->id,$a->owner_id);$this->assertNull($a->accepted_at);}}
        } finally {
            while(DB::transactionLevel())DB::rollBack();foreach($workers as $w)$w->stop();foreach($signals as $f)if(is_file($f))unlink($f);
            if($customer)DB::table('customer_notifications')->where('customer_id',$customer->id)->delete();
            if($order){DB::table('order_deposit_policy_snapshots')->where('order_id',$order->id)->delete();DB::table('order_purchase_assignments')->where('order_id',$order->id)->delete();DB::table('order_items')->where('order_id',$order->id)->delete();$order->delete();}
            DB::table('case_staff_notifications')->whereIn('user_id',$users->pluck('id'))->delete();AuditLog::whereIn('user_id',$users->pluck('id'))->delete();$account?->delete();foreach($users as $u)$u->delete();$role?->delete();$customer?->delete();
        }
    }
}
