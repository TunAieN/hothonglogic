<?php

namespace App\Services\ExchangeRates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ProviderHttp
{
    public static function get(string $url): string
    {
        if (! in_array($url, [VietcombankRateProvider::URL, ExchangeRateApiProvider::URL], true)) {
            throw new RuntimeException('Nguồn tỷ giá không được phép.');
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $response = Http::connectTimeout(5)->timeout(config('exchange_sync.timeout_seconds', 12))
                    ->withOptions(['allow_redirects' => false])->get($url);
            } catch (ConnectionException $e) {
                if ($attempt === 0) {
                    usleep(250000);

                    continue;
                }
                throw new RuntimeException('Không kết nối được nguồn tỷ giá (timeout/network).');
            }
            if ($response->status() === 429) {
                throw new RuntimeException('Nguồn tỷ giá giới hạn truy cập (HTTP 429); chờ lượt đồng bộ sau.');
            }
            if ($response->serverError() && $attempt === 0) {
                usleep(250000);

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException('Nguồn tỷ giá trả HTTP '.$response->status().'.');
            }
            if (strlen($response->body()) > 1048576) {
                throw new RuntimeException('Phản hồi tỷ giá vượt giới hạn.');
            }

            return $response->body();
        }
        throw new RuntimeException('Không nhận được dữ liệu tỷ giá.');
    }
}
