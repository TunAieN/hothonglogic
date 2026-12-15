<?php

use App\Services\Shipping\GhnClient;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('consignment:storage-reminders', function () {
    if (config('consignment.enabled') !== true || ! config('consignment.storage_reminder_actor_id')) {
        $this->warn('Chưa bật ký gửi hoặc chưa cấu hình nhân sự có quyền nhắc lưu kho.');
        return 1;
    }
    $actor = \App\Models\User::where('status', 'active')->findOrFail(config('consignment.storage_reminder_actor_id'));
    $count = 0;
    \App\Models\Order::where('service_order_kind', 'consignment')->whereNotIn('status', ['completed', 'cancelled'])
        ->chunkById(50, function ($orders) use ($actor, &$count) {
            foreach ($orders as $order) {
                app(\App\Services\Orders\ConsignmentStorage::class)->remind($order, $actor);
                $count++;
            }
        });
    $this->info('Đã kiểm tra '.$count.' đơn; nhắc in-app và chuyển CSKH có khóa chống trùng.');
    return 0;
})->purpose('Check consignment storage policies and create idempotent in-app reminders');

if (config('consignment.enabled') === true && config('consignment.storage_reminder_actor_id')) {
    \Illuminate\Support\Facades\Schedule::command('consignment:storage-reminders')->dailyAt('09:00')->timezone('Asia/Bangkok')->withoutOverlapping();
}

Artisan::command('ghn:verify-staging-shop', function () {
    try {
        $shop = app(GhnClient::class)->verifyStagingShop();
        $this->info('GHN Staging: Token được chấp nhận. Shop '.(int) $shop['_id'].' đang hoạt động, địa chỉ lấy hàng khớp cấu hình.');

        return 0;
    } catch (HttpException $failure) {
        $this->error($failure->getMessage());

        return 1;
    }
})->purpose('Verify the configured GHN Staging credentials and pickup shop');
