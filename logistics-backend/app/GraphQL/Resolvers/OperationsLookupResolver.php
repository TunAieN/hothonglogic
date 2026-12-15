<?php

namespace App\GraphQL\Resolvers;

use App\Services\Lookups\OperationsLookup;
use Illuminate\Support\Facades\Auth;

final class OperationsLookupResolver
{
    public function search($_, array $args): array
    {
        return app(OperationsLookup::class)->search(Auth::user(), $args);
    }
}
