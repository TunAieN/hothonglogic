<?php

// Dedicated browser acceptance fixture. Never loads the operational environment.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Support\DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => false]);
$directory = dirname(__DIR__, 2).'/.codex-artifacts/order-cancellation-v2';
if (! is_dir($directory)) mkdir($directory, 0777, true);
$file = $directory.'/fixture.json';
$mode = $argv[1] ?? 'create';
if ($mode === 'create') {
    if (file_exists($file)) { echo "Existing QA fixture preserved.\n"; exit; }
    $fixture = Illuminate\Support\Facades\DB::transaction(function () {
        $suffix = strtolower(Illuminate\Support\Str::random(10));
        $password = 'QA-Cancel-'.Illuminate\Support\Str::random(20).'7';
        $customer = App\Models\Customer::create(['code' => 'QA-CANCEL-'.$suffix, 'name' => 'QA · Nghiệm thu tự hủy đơn', 'phone' => '0900000000', 'email' => 'cancel-'.$suffix.'@example.test', 'status' => 'active']);
        $account = App\Models\CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => '+849'.random_int(10000000, 99999999), 'password' => $password, 'status' => 'active', 'email_verified_at' => now()]);
        $orders = [];
        foreach (['new', 'support', 'success'] as $kind) {
            $order = App\Models\Order::create(['customer_id' => $customer->id, 'order_code' => 'REQ-QA-'.strtoupper($suffix).'-'.strtoupper($kind), 'status' => 'pending', 'creation_source' => 'customer_portal', 'submitted_at' => now(), 'submitted_by_customer_account_id' => $account->id, 'total_amount' => 96, 'product_total_cny' => 96]);
            App\Models\OrderItem::create(['order_id' => $order->id, 'product_name' => 'QA · Giày thể thao xám', 'product_link' => 'https://item.taobao.com/item.htm?id=123', 'quantity' => 2, 'price_cny' => 48, 'subtotal_cny' => 96]);
            if ($kind === 'support') {
                App\Models\PaymentVoucher::create(['voucher_code' => 'QA-CANCEL-'.$suffix, 'order_id' => $order->id, 'customer_id' => $customer->id, 'voucher_type' => 'deposit', 'status' => 'waiting_payment', 'total_amount' => 10000, 'paid_amount' => 0]);
                $order->orderTrackings()->create(['tracking_number' => 'QA-CANCEL-'.$suffix, 'status' => 'pending']);
            }
            $orders[$kind] = $order->id;
        }
        return ['customer_id' => $customer->id, 'account_id' => $account->id, 'email' => $account->email, 'password' => $password, 'orders' => $orders];
    });
    file_put_contents($file, json_encode($fixture, JSON_PRETTY_PRINT));
    echo "Isolated browser QA fixture created; credentials stored in ignored local artifacts.\n";
} elseif (in_array($mode, ['prepare', 'block', 'race'], true)) {
    $fixture = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    if ($mode === 'race') {
        if (! isset($fixture['orders']['race'])) {
            $order = App\Models\Order::create(['customer_id' => $fixture['customer_id'], 'order_code' => 'REQ-QA-RACE-'.strtoupper(Illuminate\Support\Str::random(10)), 'status' => 'pending', 'creation_source' => 'customer_portal', 'submitted_at' => now(), 'submitted_by_customer_account_id' => $fixture['account_id'], 'total_amount' => 96, 'product_total_cny' => 96]);
            App\Models\OrderItem::create(['order_id' => $order->id, 'product_name' => 'QA · Kiểm tra dữ liệu thay đổi', 'product_link' => 'https://item.taobao.com/item.htm?id=123', 'quantity' => 2, 'price_cny' => 48, 'subtotal_cny' => 96]);
            $fixture['orders']['race'] = $order->id;
            file_put_contents($file, json_encode($fixture, JSON_PRETTY_PRINT));
        }
    } elseif ($mode === 'prepare') {
        App\Models\Order::where('customer_id', $fixture['customer_id'])->whereIn('id', $fixture['orders'])->where('status', 'pending')->get()->each(fn ($order) => $order->update(['product_total_cny' => 96, 'total_amount' => 96]));
    } else {
        $order = App\Models\Order::where('customer_id', $fixture['customer_id'])->findOrFail($fixture['orders']['race'] ?? $fixture['orders']['new']);
        $order->orderTrackings()->firstOrCreate(['tracking_number' => 'QA-RACE-'.$order->id], ['status' => 'pending']);
    }
    echo "Only the dedicated QA fixture was updated.\n";
} elseif ($mode === 'evidence') {
    $fixture = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $orders = App\Models\Order::where('customer_id', $fixture['customer_id'])->whereIn('id', $fixture['orders'])->get();
    $report = ['database' => config('database.connections.mysql.database'), 'port' => config('database.connections.mysql.port'), 'customer_id' => $fixture['customer_id'], 'orders' => $orders->map(fn ($o) => $o->only(['id', 'order_code', 'status'])),
        'cancellations' => App\Models\AuditLog::where('entity_type', 'Order')->whereIn('entity_id', $fixture['orders'])->where('action', 'customer_self_cancel')->get(['id', 'action', 'entity_id', 'after_data', 'created_at']),
        'wallet_entries' => App\Models\CustomerBalanceLedger::where('customer_id', $fixture['customer_id'])->count(),
        'self_cancelled_order_support_cases' => App\Models\SupportCase::where('order_id', $fixture['orders']['success'])->count(),
        'support_cases' => App\Models\SupportCase::where('customer_id', $fixture['customer_id'])->get(['id', 'code', 'order_id', 'status']),
        'eligibility' => collect(app(App\Services\Orders\CustomerOrderCancellation::class)->inspectMany($orders))->map(fn ($result) => Illuminate\Support\Arr::except($result, ['checks'])),
        'checked_at' => now()->toISOString()];
    file_put_contents(dirname(__DIR__, 2).'/docs/order-cancellation-v2/qa-result.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "QA evidence exported without credentials.\n";
} else { throw new InvalidArgumentException('Expected create, prepare, race, block or evidence.'); }
