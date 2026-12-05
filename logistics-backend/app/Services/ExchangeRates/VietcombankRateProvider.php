<?php

namespace App\Services\ExchangeRates;

use Illuminate\Support\Carbon;
use RuntimeException;

final class VietcombankRateProvider implements ExchangeRateProviderInterface
{
    // Linked by the official VCB exchange-rate page for XML consumption.
    public const URL = 'https://portal.vietcombank.com.vn/Usercontrols/TVPortal.TyGia/pXML.aspx';

    public function name(): string
    {
        return 'vietcombank';
    }

    public function fetch(): array
    {
        $body = ProviderHttp::get(self::URL);
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $body)) {
            throw new RuntimeException('XML tỷ giá chứa khai báo không được phép.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $xml || $xml->getName() !== 'ExrateList') {
            throw new RuntimeException('Vietcombank không trả XML ExrateList hợp lệ.');
        }
        $row = null;
        foreach ($xml->Exrate as $candidate) {
            if ((string) $candidate['CurrencyCode'] === 'CNY') {
                $row = $candidate;
                break;
            }
        }
        if (! $row) {
            throw new RuntimeException('Vietcombank thiếu CNY; không dùng USD thay thế.');
        }
        $rawDate = trim((string) $xml->DateTime);
        try {
            $date = Carbon::createFromFormat('m/d/Y h:i:s A', $rawDate, 'Asia/Ho_Chi_Minh');
        } catch (\Throwable $e) {
            throw new RuntimeException('Thời gian XML Vietcombank không hợp lệ.');
        }
        $dateErrors = Carbon::getLastErrors();
        if (! $date || ! preg_match('/^\d{1,2}\/\d{1,2}\/\d{4} \d{1,2}:\d{2}:\d{2} [AP]M$/', $rawDate)
            || ($dateErrors && ($dateErrors['warning_count'] || $dateErrors['error_count']))) {
            throw new RuntimeException('Thời gian XML Vietcombank không hợp lệ.');
        }
        $sell = $this->number((string) $row['Sell']);
        if (! $sell) {
            throw new RuntimeException('Vietcombank thiếu giá BÁN CNY hợp lệ.');
        }

        return ['provider' => $this->name(), 'from_currency' => 'CNY', 'to_currency' => 'VND',
            'rate_type' => 'bank_sell', 'reference_rate' => $sell,
            'buy_cash' => $this->number((string) $row['Buy']), 'buy_transfer' => $this->number((string) $row['Transfer']),
            'sell' => $sell, 'provider_updated_at' => $date->utc()->toDateTimeString(),
            'next_update_at' => null, 'eol_at' => null];
    }

    private function number(string $value): ?string
    {
        $value = str_replace(',', '', trim($value));

        return is_numeric($value) && is_finite((float) $value) && (float) $value > 0 ? $value : null;
    }
}
