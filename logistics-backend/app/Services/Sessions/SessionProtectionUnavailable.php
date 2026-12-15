<?php

namespace App\Services\Sessions;

final class SessionProtectionUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Session verification unavailable.');
    }

    public function render($request)
    {
        $correlation = (string) \Illuminate\Support\Str::uuid();
        logger()->error('Session revocation verification unavailable', ['correlation_id' => $correlation, 'reason' => $this->reason]);

        return response()->json(['code' => 'SESSION_VERIFICATION_UNAVAILABLE', 'message' => 'Tạm thời không thể xác minh phiên đăng nhập.', 'correlation_id' => $correlation], 503,
            ['Retry-After' => '1', 'Cache-Control' => 'no-store, private']);
    }
}
