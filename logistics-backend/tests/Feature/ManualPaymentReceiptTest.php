<?php

namespace Tests\Feature;

use App\Exceptions\ManualPaymentException;
use App\Models\{Customer, CustomerBalanceLedger, Invoice, Order, PaymentTransaction, PaymentVoucher, Role, User};
use App\Services\Payments\PaymentVoucherService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class ManualPaymentReceiptTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $role=Role::create(['name'=>'QA manual '.Str::uuid(), 'permissions'=>['all']]);
        $this->staff=User::create(['name'=>'QA manual receipt', 'email'=>Str::uuid().'@example.test', 'password'=>'test', 'status'=>'active', 'role_id'=>$role->id]);
        Auth::login($this->staff);
        $this->customer=Customer::create(['code'=>'MR-'.Str::random(12), 'name'=>'QA manual receipt', 'phone'=>'0900000012', 'status'=>'active']);
    }

    private function voucher(bool $fee=true): PaymentVoucher
    {
        $v=PaymentVoucher::create(['voucher_code'=>'MR-'.Str::random(12), 'voucher_type'=>'shipping', 'customer_id'=>$this->customer->id,
            'status'=>'waiting_payment', 'subtotal'=>2004000, 'discount_amount'=>1260000, 'total_amount'=>744000, 'paid_amount'=>0]);
        foreach (['order_amount'=>1800000, 'purchase_fee'=>$fee ? 54000 : 0, 'weight_fee'=>$fee ? 150000 : 204000, 'deposit_applied'=>-1260000] as $type=>$amount) {
            if ($amount) $v->items()->create(['item_type'=>$type, 'description'=>'QA '.$type, 'quantity'=>1, 'unit_price'=>$amount, 'amount'=>$amount]);
        }
        return $v;
    }

    private function input(int $amount=200000): array
    {
        return ['idempotency_key'=>(string) Str::uuid(), 'amount'=>$amount, 'payment_method'=>'cash', 'note'=>'QA TEST receipt evidence'];
    }

    public function test_same_intention_replays_partial_and_full_without_duplicate_financial_effects(): void
    {
        foreach ([true,false] as $fee) {
            $v=$this->voucher($fee); $input=$this->input(); $service=app(PaymentVoucherService::class);
            $first=$service->confirmTransaction($v->id,$input);
            $this->assertSame(544000.0,$first->remaining_amount);
            $again=$service->confirmTransaction($v->id,$input);
            $this->assertSame(200000.0,$again->paid_amount);
            $this->assertSame(1,$v->transactions()->count());
            $service->confirmTransaction($v->id,$this->input());
            $this->assertSame(400000.0,$v->fresh()->paid_amount);
            $final=$this->input(344000);
            $service->confirmTransaction($v->id,$final);
            $service->confirmTransaction($v->id,$final);
            $this->assertSame(3,$v->transactions()->count());
            $this->assertSame(1,Invoice::where('payment_voucher_id',$v->id)->count());
            $this->assertSame(0.0,$v->fresh()->remaining_amount);
            $this->assertSame(744000,(int)$v->transactions()->sum('amount'));
        }
    }

    public function test_same_key_with_different_payload_is_a_clear_conflict(): void
    {
        $v=$this->voucher();$input=$this->input();$service=app(PaymentVoucherService::class);
        $service->confirmTransaction($v->id,$input);
        foreach (['amount'=>200001,'note'=>'Different receipt evidence','payment_method'=>'bank_transfer','received_at'=>'2026-12-11 12:00:00'] as $field=>$value) {
            try { $service->confirmTransaction($v->id,array_replace($input,[$field=>$value]));$this->fail('Must conflict'); }
            catch (ManualPaymentException $e) { $this->assertSame(409,$e->getStatusCode()); }
        }
        $this->assertSame(1,$v->transactions()->count());
    }

    public function test_replay_requires_current_permission_and_original_staff_ownership(): void
    {
        $v=$this->voucher();$input=$this->input();$service=app(PaymentVoucherService::class);
        $service->confirmTransaction($v->id,$input);
        $other=$this->staff->replicate();$other->email=Str::uuid().'@example.test';$other->save();Auth::login($other);
        try { $service->confirmTransaction($v->id,$input);$this->fail('Other staff must not read receipt'); }
        catch (ManualPaymentException $e) { $this->assertSame(403,$e->getStatusCode()); }
        Auth::logout();
        try { $service->confirmTransaction($v->id,$input);$this->fail('Unauthenticated replay'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        $this->assertSame(1,$v->transactions()->count());
    }

    public function test_key_cannot_be_reused_for_another_voucher(): void
    {
        $v=$this->voucher();$other=$this->voucher();$input=$this->input();$service=app(PaymentVoucherService::class);
        $service->confirmTransaction($v->id,$input);
        try { $service->confirmTransaction($other->id,$input);$this->fail('Must conflict'); }
        catch (ManualPaymentException $e) { $this->assertSame(409,$e->getStatusCode()); }
        $this->assertSame(0,$other->transactions()->count());
    }

    public function test_invoice_failure_rolls_back_receipt_voucher_and_key_then_retry_succeeds(): void
    {
        $v=$this->voucher();$input=$this->input(744000);$fail=true;
        Invoice::creating(function () use (&$fail) { if ($fail) throw new \RuntimeException('QA invoice failure'); });
        try {
            app(PaymentVoucherService::class)->confirmTransaction($v->id,$input);$this->fail('Fault must surface');
        } catch (\RuntimeException $e) { $this->assertSame('QA invoice failure',$e->getMessage()); }
        finally { $fail=false; }
        $this->assertSame(0,$v->transactions()->count());$this->assertSame(0.0,$v->fresh()->paid_amount);
        $this->assertSame(0,Invoice::where('payment_voucher_id',$v->id)->count());
        app(PaymentVoucherService::class)->confirmTransaction($v->id,$input);
        $this->assertSame(1,$v->transactions()->count());
    }

    public function test_cash_without_durable_key_is_rejected_without_writing(): void
    {
        $v=$this->voucher();
        try { app(PaymentVoucherService::class)->confirmTransaction($v->id,['amount'=>200000,'payment_method'=>'cash']);$this->fail('Missing key'); }
        catch (ManualPaymentException $e) { $this->assertSame(422,$e->getStatusCode()); }
        $this->assertSame(0,$v->transactions()->count());
    }

    public function test_ledger_failure_rolls_back_overpayment_and_allows_same_key_retry(): void
    {
        $v=$this->voucher();$input=$this->input(750000);$fail=true;
        CustomerBalanceLedger::creating(function () use (&$fail) { if ($fail) throw new \RuntimeException('QA ledger failure'); });
        try { app(PaymentVoucherService::class)->confirmTransaction($v->id,$input);$this->fail('Expected ledger fault'); }
        catch (\RuntimeException $e) { $this->assertSame('QA ledger failure',$e->getMessage()); }
        finally { $fail=false; }
        $this->assertSame(0,$v->transactions()->count());$this->assertSame(0.0,$v->fresh()->paid_amount);
        $this->assertSame(0,CustomerBalanceLedger::where('customer_id',$this->customer->id)->count());
        app(PaymentVoucherService::class)->confirmTransaction($v->id,$input);
        app(PaymentVoucherService::class)->confirmTransaction($v->id,$input);
        $this->assertSame(1,$v->transactions()->count());
        $this->assertSame(6000,(int)CustomerBalanceLedger::where('customer_id',$this->customer->id)->sum('amount'));
        $this->assertSame(1,Invoice::where('payment_voucher_id',$v->id)->count());
    }

    public function test_cash_deposit_needs_no_fake_bank_reference_and_replays_once(): void
    {
        $order=Order::create(['order_code'=>'MR-'.Str::random(12),'customer_id'=>$this->customer->id,'status'=>'awaiting_deposit','total_amount'=>1800000]);
        $v=PaymentVoucher::create(['voucher_code'=>'MR-'.Str::random(12),'voucher_type'=>'deposit','order_id'=>$order->id,'customer_id'=>$this->customer->id,
            'status'=>'waiting_payment','total_amount'=>1260000,'paid_amount'=>0]);
        $v->items()->create(['item_type'=>'deposit','description'=>'QA TEST cash deposit','quantity'=>1,'unit_price'=>1260000,'amount'=>1260000]);
        $input=$this->input(1260000);$service=app(PaymentVoucherService::class);
        $service->confirmTransaction($v->id,$input);$service->confirmTransaction($v->id,$input);
        $tx=$v->transactions()->sole();
        $this->assertSame('cash',$tx->payment_method);$this->assertNull($tx->bank_transaction_code);$this->assertNull($tx->bank_name);
        $this->assertSame('deposited',$order->fresh()->status);
        $this->assertSame(1,Invoice::where('payment_voucher_id',$v->id)->count());
    }

    public function test_customer_breakdown_uses_all_official_lines_without_china_shipping_or_rate_lookup(): void
    {
        $v=$this->voucher();
        $v->items()->create(['item_type'=>'customer_credit','description'=>'QA credit','quantity'=>1,'unit_price'=>-12000,'amount'=>-12000]);
        $v->items()->create(['item_type'=>'other_valid_charge','description'=>'QA custom charge','quantity'=>1,'unit_price'=>12000,'amount'=>12000]);
        $controller=app(\App\Http\Controllers\CustomerFinanceController::class);
        $method=new \ReflectionMethod($controller,'shippingChargeBreakdown');
        $lines=$method->invoke($controller,$v->fresh('items'));
        $this->assertSame(744000,array_sum(array_column($lines,'amount_vnd')));
        $this->assertSame(54000,collect($lines)->firstWhere('id','purchase_fee')['amount_vnd']);
        $this->assertSame(-1260000,collect($lines)->firstWhere('id','deposit_applied')['amount_vnd']);
        $this->assertSame(-12000,collect($lines)->firstWhere('id','customer_credit')['amount_vnd']);
        $this->assertSame('QA custom charge',collect($lines)->last()['description']);
    }

    public function test_legacy_header_discount_is_displayed_without_inventing_a_purchase_fee(): void
    {
        $v=$this->voucher(false);
        $v->items()->where('item_type','deposit_applied')->delete();
        $controller=app(\App\Http\Controllers\CustomerFinanceController::class);
        $method=new \ReflectionMethod($controller,'shippingChargeBreakdown');
        $lines=$method->invoke($controller,$v->fresh('items'));
        $this->assertSame(744000,array_sum(array_column($lines,'amount_vnd')));
        $this->assertSame(-1260000,collect($lines)->firstWhere('id','legacy_discount')['amount_vnd']);
        $this->assertNull(collect($lines)->firstWhere('id','purchase_fee'));
    }
}
