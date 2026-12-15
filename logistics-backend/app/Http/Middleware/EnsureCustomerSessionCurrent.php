<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerSessionCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user('customer');
        $fingerprint = $request->session()->get('customer_password_fingerprint');
        $revoked = ! $account || ! is_string($fingerprint) || ! hash_equals($fingerprint, hash('sha256', $account->password));
        if (! $revoked && config('security_redis.session_protection', false)) {
            $handler = $request->session()->getHandler();
            if (! $handler instanceof \App\Services\Sessions\RevocationFileHandler) {
                throw new \App\Services\Sessions\SessionProtectionUnavailable('session_handler_not_protected');
            }
            $revoked = ! $handler->isCurrent($request->session()->getId());
            // Match the existing login eligibility policy, including its unverified-pending exception.
            // This additional revocation check is opt-in with the new session candidate only.
            $verificationRequired = (bool) config('customer_auth.email_verification_required', true);
            $pendingForVerification = ! $verificationRequired && $account->status === 'pending' && ! $account->email_verified_at;
            $revoked = $revoked || ($verificationRequired && ! $account->email_verified_at)
                || ($account->status !== 'active' && ! $pendingForVerification)
                || $account->customer?->status !== 'active';
        }
        if ($revoked) {
            Auth::guard('customer')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $handler = $request->session()->getHandler();
            if ($handler instanceof \App\Services\Sessions\RevocationFileHandler) $handler->afterAnonymousReset($request->session()->getId(), $request->session()->all());

            return response()->json(['code' => 'SESSION_REVOKED', 'message' => 'Phiên đăng nhập đã hết hiệu lực.'], 401)
                ->header('Cache-Control', 'no-store, private');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
