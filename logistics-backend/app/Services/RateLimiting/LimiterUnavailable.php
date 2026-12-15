<?php

namespace App\Services\RateLimiting;

use RuntimeException;

final class LimiterUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Rate limiter unavailable.');
    }

    public function render($request)
    {
        $correlation = (string) \Illuminate\Support\Str::uuid();
        logger()->error('Atomic rate limiter unavailable', ['correlation_id' => $correlation, 'reason' => $this->reason]);

        return response()->json(['code' => 'RATE_LIMITER_UNAVAILABLE', 'message' => 'Tạm thời không thể kiểm tra giới hạn truy cập.', 'correlation_id' => $correlation], 503, ['Retry-After' => '1']);
    }
}
