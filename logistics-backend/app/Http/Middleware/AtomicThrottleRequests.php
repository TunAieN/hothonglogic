<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\RateLimiting\Admission;
use App\Services\RateLimiting\LimiterUnavailable;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Arr;
use Illuminate\Cache\RateLimiting\Unlimited;

/** Disabled by default. Inherits Laravel's signature, callback and middleware-priority behavior. */
class AtomicThrottleRequests extends ThrottleRequests
{
    protected function handleRequest($request, Closure $next, array $limits)
    {
        if (! config('rate_limiting.enabled')) return parent::handleRequest($request, $next, $limits);
        $quotas = array_map(fn ($limit) => ['key' => 'legacy:'.($limit->scope ?? 'numeric').':guard:'.Auth::getDefaultDriver().':'.$limit->key, 'limit' => (int) $limit->maxAttempts, 'seconds' => (int) $limit->decaySeconds], $limits);
        $decision = app(Admission::class)->admit($quotas);
        if (! $decision['allowed']) {
            $headers = $this->headers($decision);
            foreach ($limits as $limit) if (is_callable($limit->responseCallback)) throw new HttpResponseException(($limit->responseCallback)($request, $headers));
            throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
        }
        $response = $next($request);
        return $this->addHeaders($response, $decision['limit'], $decision['remaining']);
    }

    protected function handleRequestUsingNamedLimiter($request, Closure $next, $limiterName, Closure $limiter)
    {
        if (! config('rate_limiting.enabled')) {
            return parent::handleRequestUsingNamedLimiter($request, $next, $limiterName, $limiter);
        }
        if (! config('rate_limiting.graphql_actor_policy') || $limiterName !== 'api' || $request->route()?->getName() !== config('lighthouse.route.name', 'graphql')) {
            $resolved = $limiter($request);
            if ($resolved instanceof \Symfony\Component\HttpFoundation\Response) return $resolved;
            if ($resolved instanceof Unlimited) return $next($request);
            return $this->handleRequest($request, $next, array_map(fn ($limit) => (object) [
                'key' => self::$shouldHashKeys ? md5($limiterName.$limit->key) : $limiterName.':'.$limit->key,
                'scope' => $limiterName, 'maxAttempts' => $limit->maxAttempts, 'decaySeconds' => $limit->decaySeconds, 'responseCallback' => $limit->responseCallback,
            ], Arr::wrap($resolved)));
        }
        $aggregate = filter_var(config('rate_limiting.graphql_aggregate_ip_limit'), FILTER_VALIDATE_INT);
        $preauth = filter_var(config('rate_limiting.graphql_preauth_ip_limit'), FILTER_VALIDATE_INT);
        if (! $aggregate || $aggregate <= 60 || ! $preauth || $preauth < $aggregate) throw new LimiterUnavailable('graphql_policy_not_configured');
        // Charge every HTTP envelope before token resolution, including rejected/garbage credentials.
        $decision = app(Admission::class)->admit([['key' => 'graphql:preauth:ip:'.$request->ip(), 'limit' => $preauth, 'seconds' => 60]]);
        if (! $decision['allowed']) throw new ThrottleRequestsException('Too Many Attempts.', null, $this->headers($decision));
        $actor = Auth::guard('api')->user();
        // Sanctum's verified provider is users. Never use Customer cookie, body actor ID or QA context.
        $identity = $actor instanceof User ? 'actor:api:'.$actor->getAuthIdentifier() : 'anonymous:ip:'.$request->ip();
        $quotas = [
            ['key' => 'graphql:'.$identity, 'limit' => 60, 'seconds' => 60],
            ['key' => 'graphql:aggregate:ip:'.$request->ip(), 'limit' => $aggregate, 'seconds' => 60],
        ];
        if ($actor instanceof User && $this->mayLogin($request)) $quotas[] = ['key' => 'graphql:anonymous:ip:'.$request->ip(), 'limit' => 60, 'seconds' => 60];
        $decision = app(Admission::class)->admit($quotas);
        if (! $decision['allowed']) throw new ThrottleRequestsException('Too Many Attempts.', null, $this->headers($decision));
        return $this->addHeaders($next($request), $decision['limit'], $decision['remaining']);
    }

    private function headers(array $decision): array
    {
        return ['X-RateLimit-Limit' => $decision['limit'], 'X-RateLimit-Remaining' => $decision['remaining'], 'Retry-After' => $decision['retry_after'], 'X-RateLimit-Reset' => $decision['reset']];
    }

    /** Retain the login IP budget even if a login envelope supplies a valid employee token. */
    private function mayLogin($request): bool
    {
        $input = $request->all();
        if (array_is_list($input)) {
            foreach ($input as $operation) if (! is_array($operation) || $this->operationMayLogin($operation)) return true;
            return false;
        }
        return $this->operationMayLogin($input);
    }

    private function operationMayLogin(array $input): bool
    {
        if (! is_string($input['query'] ?? null)) return true;
        try {
            $document = \GraphQL\Language\Parser::parse((string) ($input['query'] ?? ''));
            $operations = [];$fragments = [];
            foreach ($document->definitions as $definition) {
                if ($definition->kind === 'OperationDefinition') $operations[] = $definition;
                elseif ($definition->kind === 'FragmentDefinition') $fragments[$definition->name->value] = $definition;
            }
            $name = $input['operationName'] ?? null;
            $selected = array_values(array_filter($operations, fn ($operation) => $name === null || $operation->name?->value === $name));
            if (count($selected) !== 1) return true;
            $seen = [];
            $visit = function ($set) use (&$visit, &$seen, $fragments): bool {
                foreach ($set->selections as $node) {
                    if ($node->kind === 'Field' && $node->name->value === 'login') return true;
                    if ($node->kind === 'InlineFragment' && $visit($node->selectionSet)) return true;
                    if ($node->kind === 'FragmentSpread' && ! isset($seen[$node->name->value])) {
                        $seen[$node->name->value] = true;
                        if (isset($fragments[$node->name->value]) && $visit($fragments[$node->name->value]->selectionSet)) return true;
                    }
                }
                return false;
            };
            return $visit($selected[0]->selectionSet);
        } catch (\GraphQL\Error\SyntaxError) { return true; }
    }
}
