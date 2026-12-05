<?php

namespace App\Services\ExchangeRates;

use Illuminate\Support\Carbon;
use RuntimeException;

final class ExchangeRateApiProvider implements ExchangeRateProviderInterface
{
    public const URL = 'https://open.er-api.com/v6/latest/CNY';

    public function name(): string
    {
        return 'exchange_rate_api';
    }

    public function fetch(): array
    {
        try {
            $data = json_decode(ProviderHttp::get(self::URL), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('ExchangeRate-API trả JSON không hợp lệ.');
        }
        $rate = $data['rates']['VND'] ?? null;
        $last = $data['time_last_update_unix'] ?? null;
        $next = $data['time_next_update_unix'] ?? null;
        $eol = $data['time_eol_unix'] ?? 0;
        if (($data['result'] ?? null) !== 'success' || ($data['base_code'] ?? null) !== 'CNY'
            || ! is_numeric($rate) || ! is_finite((float) $rate) || $rate <= 0
            || ! is_int($last) || $last <= 0 || ! is_int($next) || $next <= $last
            || ! is_int($eol) || $eol < 0 || ($eol > 0 && $eol <= now()->timestamp)) {
            throw new RuntimeException('ExchangeRate-API sai cặp tiền, giá trị, timestamp hoặc đã hết hạn endpoint.');
        }

        return ['provider' => $this->name(), 'from_currency' => 'CNY', 'to_currency' => 'VND',
            'rate_type' => 'market_reference', 'reference_rate' => (string) $rate,
            'buy_cash' => null, 'buy_transfer' => null, 'sell' => null,
            'provider_updated_at' => Carbon::createFromTimestampUTC($last)->toDateTimeString(),
            'next_update_at' => Carbon::createFromTimestampUTC($next)->toDateTimeString(),
            'eol_at' => $eol ? Carbon::createFromTimestampUTC($eol)->toDateTimeString() : null];
    }
}
