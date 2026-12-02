<?php

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Support\SupportCaseService;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Browser QA data belongs exclusively to the allowlisted test database.
require __DIR__.'/../vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => 'bootstrap/cache/config.qa.php', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3311', 'DB_DATABASE' => 'logistics_system_test', 'DB_USERNAME' => 'viettrung_qa_runner', 'TEST_DATABASE_NAME' => 'logistics_system_test', 'TEST_DATABASE_HOST' => '127.0.0.1', 'TEST_DATABASE_PORT' => '3311', 'TEST_DATABASE_USERNAME' => 'viettrung_qa_runner'] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
DatabaseSafetyGuard::assertSafeTestDatabase('mysql', config('database.connections.mysql.database'), config('database.test_database_name'), config('database.connections.mysql.host'), config('database.connections.mysql.port'), config('database.test_database_host'), config('database.test_database_port'), config('database.connections.mysql.username'), config('database.test_database_username'));
config(['business.writes_enabled' => true]);
$result = DB::transaction(function () {
    $suffix = strtolower(Str::random(8));
    $password = 'SupportQa-'.Str::random(18);
    $role = Role::create(['key' => 'qa_support_'.$suffix, 'name' => 'QA Support '.$suffix, 'permissions' => ['all']]);
    $staff = User::create(['name' => 'QA · Quản trị hỗ trợ', 'email' => 'support-admin-'.$suffix.'@example.test', 'password' => $password, 'role_id' => $role->id, 'status' => 'active']);
    $customer = Customer::create(['code' => 'QA-SC-'.$suffix, 'name' => 'QA · Khách kiểm thử hỗ trợ', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => 'support-customer-'.$suffix.'@example.test', 'status' => 'active']);
    $account = CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => $password, 'status' => 'active', 'email_verified_at' => now()]);
    $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-SUPPORT-'.$suffix, 'status' => 'pending', 'total_amount' => 0]);
    $case = app(SupportCaseService::class)->create(['type' => 'support', 'category' => 'tracking', 'title' => 'QA · Kiểm tra tiến độ đơn hàng', 'description' => 'Yêu cầu kiểm thử trên CSDL QA riêng để xác nhận giao diện kết nối API và theo dõi phản hồi thực tế.', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], null, $customer->id, $account->id);
    $case->messages()->create(['user_id' => $staff->id, 'body' => 'Đã tiếp nhận yêu cầu. Nhân viên đang xác minh thông tin đơn hàng và sẽ cập nhật kết quả tại hồ sơ này.', 'idempotency_key' => (string) Str::uuid()]);
    app(SupportCaseService::class)->update($case, ['version' => $case->version, 'status' => 'verifying', 'assigned_to' => $staff->id, 'due_at' => now()->addDay()->toDateTimeString()], $staff);

    return ['staff_email' => $staff->email, 'customer_email' => $account->email, 'password' => $password, 'case_id' => $case->id, 'order_id' => $order->id];
});
$directory = dirname(__DIR__, 2).'/.codex-artifacts/support-center';
if (! is_dir($directory)) {
    mkdir($directory, 0777, true);
}
file_put_contents($directory.'/qa-session.json', json_encode($result));
echo 'Created isolated QA fixture; credentials stored only in .codex-artifacts/support-center/qa-session.json'.PHP_EOL;
