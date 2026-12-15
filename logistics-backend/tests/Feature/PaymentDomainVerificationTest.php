<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PaymentVoucher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentDomainVerificationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_non_delivery_obligations_do_not_require_fake_delivery_requests(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $count = function (): int {
            Artisan::call('payment-domains:verify');
            $this->assertSame(1, preg_match('/Phiếu vận chuyển thiếu delivery request\s*\|\s*(\d+)/u', Artisan::output(), $matches));
            return (int) $matches[1];
        };
        $baseline = $count();
        $customer = Customer::create(['code' => 'VERIFY-'.Str::random(12), 'name' => 'QA verification only', 'phone' => '0900000000', 'status' => 'active']);
        $create = fn ($type) => PaymentVoucher::create(['voucher_code' => 'QA-VERIFY-'.Str::ulid(), 'voucher_type' => $type,
            'customer_id' => $customer->id, 'status' => 'waiting_payment', 'subtotal' => 0, 'total_amount' => 0, 'paid_amount' => 0, 'remaining_amount' => 0]);
        foreach (['deposit', 'shipping_deposit', 'financial_settlement'] as $type) $create($type);
        $this->assertSame($baseline, $count());
        $shipping = $create('shipping');
        $this->assertSame($baseline + 1, $count());
        $this->assertSame(0, $shipping->deliveryRequest()->count());
    }
}
