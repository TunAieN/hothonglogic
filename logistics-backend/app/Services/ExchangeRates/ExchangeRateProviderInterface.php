<?php

namespace App\Services\ExchangeRates;

interface ExchangeRateProviderInterface
{
    public function name(): string;

    /** Normalized CNY/VND observation, never a customer selling rate. */
    public function fetch(): array;
}
