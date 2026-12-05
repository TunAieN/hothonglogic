<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\User;
use App\Services\Payments\CustomerLedgerService;
use App\Services\Support\CaseRefundService;
use App\Services\Support\SupportCaseService;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class SupportWalletFixture
{
    public static function create(string $stage = 'approved'): array
    {
        DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
        config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true]);

        return DB::transaction(function () use ($stage) {
            $suffix = Str::lower(Str::random(10));
            $password = 'QA-only-'.Str::random(20);
            $role = Role::create(['key' => 'qa_wallet_'.$suffix, 'name' => 'QA support wallet '.$suffix, 'permissions' => ['all']]);
            $actors = [];
            foreach (['CSKH', 'Kiểm tra', 'Phê duyệt', 'Thực hiện'] as $i => $name) {
                $actors[] = User::create(['name' => 'QA · '.$name, 'email' => 'wallet-'.$i.'-'.$suffix.'@example.test', 'password' => $password, 'role_id' => $role->id, 'status' => 'active']);
            }
            $customer = Customer::create(['code' => 'QA-RF-'.$suffix, 'name' => 'QA · Khách hoàn số dư', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => 'wallet-customer-'.$suffix.'@example.test', 'status' => 'active']);
            $account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => $password, 'status' => 'active', 'email_verified_at' => now()]);
            $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-RF-'.$suffix, 'status' => 'awaiting_deposit', 'total_amount' => 0]);
            $voucher = PaymentVoucher::create(['voucher_code' => 'QA-RF-'.$suffix, 'customer_id' => $customer->id, 'order_id' => $order->id, 'voucher_type' => 'deposit', 'status' => 'partial_paid', 'total_amount' => 600000, 'paid_amount' => 500000]);
            $transaction = PaymentTransaction::create(['transaction_code' => 'QA-RF-'.$suffix, 'payment_voucher_id' => $voucher->id, 'amount' => 500000, 'payment_method' => 'bank_transfer', 'received_at' => now(), 'status' => 'confirmed']);
            $case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'order', 'title' => 'QA · Hoàn cọc vào số dư khách hàng', 'description' => 'Kiểm thử cô lập: cọc 500.000đ, phí giữ lại 100.000đ, hoàn 400.000đ vào số dư ban đầu 50.000đ.', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], null, $customer->id, $account->id);
            $path = 'support-cases/'.$case->id.'/qa-evidence.png';
            Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP+0AAAAASUVORK5CYII='));
            $evidence = $case->attachments()->create(['path' => $path, 'name' => 'qa-evidence.png', 'mime' => 'image/png', 'size' => Storage::disk('local')->size($path), 'internal' => true, 'user_id' => $actors[0]->id]);
            app(SupportCaseService::class)->update($case, ['version' => $case->version, 'status' => 'verifying', 'assigned_to' => $actors[0]->id], $actors[0]);
            app(CustomerLedgerService::class)->credit($customer->id, 50000, 'deposit', 'Số dư khởi tạo chỉ dùng QA');
            $service = app(CaseRefundService::class);
            $refund = $service->propose($case, ['settlement_method' => 'wallet', 'source_type' => 'receipt', 'payment_transaction_id' => $transaction->id, 'amount_vnd' => 400000, 'deduction_vnd' => 100000, 'reason' => 'QA: xác minh cọc chưa sử dụng, phí thực tế được giữ lại.', 'idempotency_key' => (string) Str::uuid()], $actors[0]);
            $refund = $service->advance($case, $refund->id, ['action' => 'review', 'note' => 'QA: kiểm tra căn cứ và phí không hoàn.', 'reviewed_eligible_vnd' => 400000, 'basis_attachment_id' => $evidence->id], $actors[1]);
            if ($stage === 'approved') {
                $refund = $service->advance($case, $refund->id, ['action' => 'approve', 'note' => 'QA: phê duyệt hoàn vào số dư tài khoản.'], $actors[2]);
            }
            $next = PaymentVoucher::create(['voucher_code' => 'QA-NEXT-'.$suffix, 'customer_id' => $customer->id, 'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'total_amount' => 200000, 'paid_amount' => 0]);

            return ['case_id' => $case->id, 'refund_id' => $refund->id, 'customer_id' => $customer->id, 'customer_account_id' => $account->id, 'customer_email' => $account->email, 'actors' => array_map(fn ($u) => ['id' => $u->id, 'email' => $u->email], $actors), 'password' => $password, 'order_id' => $order->id, 'voucher_id' => $voucher->id, 'next_voucher_id' => $next->id, 'transaction_id' => $transaction->id, 'role_id' => $role->id];
        });
    }

    public static function cleanup(array $s): void
    {
        $case = $s['case_id'];
        $vouchers = [$s['voucher_id'], $s['next_voucher_id']];
        $intentIds = DB::table('customer_payment_intents')->where('customer_id', $s['customer_id'])->pluck('id');
        DB::table('sepay_webhook_events')->whereIn('payment_intent_id', $intentIds)->delete();
        DB::table('customer_payment_intents')->whereIn('id', $intentIds)->delete();
        DB::table('customer_notifications')->where('customer_id', $s['customer_id'])->delete();
        DB::table('refund_requests')->where('support_case_id', $case)->delete();
        DB::table('customer_balance_ledgers')->where('customer_id', $s['customer_id'])->delete();
        DB::table('case_staff_notifications')->where('support_case_id', $case)->delete();
        foreach (['case_work_items', 'case_resolutions', 'case_actions', 'case_messages', 'case_attachments'] as $table) {
            DB::table($table)->where('support_case_id', $case)->delete();
        }
        DB::table('support_cases')->where('id', $case)->delete();
        DB::table('audit_logs')->where('entity_type', 'SupportCase')->where('entity_id', $case)->delete();
        $invoices = DB::table('invoices')->whereIn('payment_voucher_id', $vouchers)->pluck('id');
        DB::table('invoice_items')->whereIn('invoice_id', $invoices)->delete();
        DB::table('invoices')->whereIn('id', $invoices)->delete();
        DB::table('payment_transactions')->whereIn('payment_voucher_id', $vouchers)->delete();
        DB::table('payment_vouchers')->whereIn('id', $vouchers)->delete();
        DB::table('orders')->where('id', $s['order_id'])->delete();
        DB::table('customer_accounts')->where('id', $s['customer_account_id'])->delete();
        DB::table('customers')->where('id', $s['customer_id'])->delete();
        DB::table('users')->whereIn('id', array_column($s['actors'], 'id'))->delete();
        DB::table('roles')->where('id', $s['role_id'])->delete();
        Storage::disk('local')->deleteDirectory('support-cases/'.$case);
    }
}
