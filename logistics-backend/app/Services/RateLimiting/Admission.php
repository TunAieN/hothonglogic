<?php

namespace App\Services\RateLimiting;

interface Admission
{
    public function admit(array $limits, bool $refundable = false): array;
    public function finish(array $limits, string $ticket, bool $refund = false): void;
    public function clear(array $limits): void;
}
