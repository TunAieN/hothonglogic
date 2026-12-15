<?php

namespace App\GraphQL\Resolvers;

use App\Services\Notifications\CustomerMessaging;
use Illuminate\Support\Facades\Auth;

final class CustomerMessagingResolver
{
    public function catalog($_, array $args): array
    {
        return app(CustomerMessaging::class)->catalog(Auth::user());
    }

    public function customers($_, array $args): array
    {
        return app(CustomerMessaging::class)->search(Auth::user(), $args['term']);
    }

    public function context($_, array $args): array
    {
        return app(CustomerMessaging::class)->context(Auth::user(), $args['kind'], (int) $args['id']);
    }

    public function history($_, array $args): array
    {
        return app(CustomerMessaging::class)->history(Auth::user(), $args['filters'] ?? []);
    }

    public function preview($_, array $args): array
    {
        return app(CustomerMessaging::class)->preview(Auth::user(), $args['input']);
    }

    public function send($_, array $args): array
    {
        return app(CustomerMessaging::class)->send(Auth::user(), $args['token'], $args['key'], $args['offset'] ?? 0);
    }

    public function audience($_, array $args): array
    {
        return app(CustomerMessaging::class)->audience(Auth::user(), $args['filters']);
    }

    public function saveTemplate($_, array $args): array
    {
        return app(CustomerMessaging::class)->saveTemplate(Auth::user(), $args['input']);
    }
}
