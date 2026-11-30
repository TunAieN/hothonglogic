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
