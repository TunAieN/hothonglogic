<?php

namespace App\Http\Middleware;

use App\Services\Support\SupportQaContext;
use Closure;
use Illuminate\Http\Request;

class ValidateSupportQaContext
{
    public function handle(Request $request, Closure $next)
    {
        // A header is only a requested context, never an authorization grant or an actor identity.
        $context = $request->header('X-Support-QA-Context');
        if ($context !== null && $context !== '') {
            abort_unless($request->user() && app(SupportQaContext::class)->available($request->user()), 403, 'Ngữ cảnh QA chỉ dùng cho Super Admin trên MySQL kiểm thử đã xác minh.');
            abort_unless(array_key_exists($context, SupportQaContext::CONTEXTS), 422, 'Ngữ cảnh QA không hợp lệ.');
            $request->attributes->set('support_qa_context', $context);
        }
        return $next($request);
    }
}
