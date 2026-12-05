<?php

namespace App\Console\Commands;

use App\Services\ExchangeRates\ExchangeRateApiProvider;
use App\Services\ExchangeRates\ExchangeRateSyncService;
use App\Services\ExchangeRates\VietcombankRateProvider;
use Illuminate\Console\Command;

class SyncExchangeRates extends Command
{
    protected $signature = 'exchange-rates:sync {--probe : Read providers only; never write database}';

    protected $description = 'Đồng bộ tham chiếu CNY/VND; không áp dụng nếu chưa duyệt chính sách';

    public function handle(ExchangeRateSyncService $service): int
    {
        if ($this->option('probe')) {
            $success = false;
            foreach ([app(VietcombankRateProvider::class), app(ExchangeRateApiProvider::class)] as $provider) {
                try {
                    $this->line(json_encode($provider->fetch(), JSON_UNESCAPED_UNICODE));
                    $success = true;
                } catch (\Throwable $e) {
                    $this->warn($provider->name().': '.$e->getMessage());
                }
            }

            return $success ? self::SUCCESS : self::FAILURE;
        }
        if (! $service->ready()) {
            $this->error('Chưa triển khai migration tỷ giá.');

            return self::FAILURE;
        }
        try {
            $state = $service->sync(true);
            $run = $state['runs']->first();
            $this->line($run ? $run->provider.': '.$run->status.' '.($run->error_reason ?? '') : 'Không có lượt gọi mới (đã cache hoặc tắt đồng bộ).');

            return $run && in_array($run->status, ['failed', 'stale', 'review'], true) ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
