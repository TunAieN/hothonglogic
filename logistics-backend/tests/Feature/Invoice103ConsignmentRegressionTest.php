<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Payments\PaymentVoucherService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class Invoice103ConsignmentRegressionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_consignment_advance_and_final_invoice_keep_distinct_rules(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $order = Order::query()->where('service_order_kind', 'consignment')->firstOrFail();
        $staff = User::query()->firstOrFail();
        $voucher = function (string $type, string $status, int $paid) use ($order, $staff): PaymentVoucher {
            return PaymentVoucher::query()->create([
                'voucher_code' => 'INV103-'.bin2hex(random_bytes(8)),
                'voucher_type' => $type, 'status' => $status, 'order_id' => $order->id,
                'customer_id' => $order->customer_id, 'created_by' => $staff->id,
                'subtotal' => 10000, 'total_amount' => 10000, 'paid_amount' => $paid,
                'remaining_amount' => 10000 - $paid,
            ]);
        };
        $advance = $voucher('shipping_deposit', 'paid', 10000);
        $settlement = $voucher('shipping', 'partial_paid', 5000);
        $service = app(PaymentVoucherService::class);
        foreach ([$advance, $settlement] as $unbillable) {
            try {
                $service->issueInvoice($unbillable->id, enforcePermission: false);
                $this->fail('This voucher must not produce an invoice.');
            } catch (HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
            }
            $this->assertFalse($unbillable->invoice()->exists());
        }
        $settlement->update(['status' => 'paid', 'paid_amount' => 10000, 'remaining_amount' => 0]);
        $invoice = $service->issueInvoice($settlement->id, enforcePermission: false);
        $reentry = $service->issueInvoice($settlement->id, enforcePermission: false);
        $this->assertSame($invoice->id, $reentry->id);
        $this->assertSame($settlement->id, $invoice->payment_voucher_id);
        $this->assertSame($order->id, $invoice->order_id);
        $this->assertSame(1, Invoice::query()->where('payment_voucher_id', $settlement->id)->count());
        $this->assertFalse($advance->invoice()->exists());
    }
}
