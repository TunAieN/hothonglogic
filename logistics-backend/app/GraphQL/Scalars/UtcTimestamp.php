<?php

namespace App\GraphQL\Scalars;

use Illuminate\Support\Carbon;
use Nuwave\Lighthouse\Schema\Types\Scalars\DateTime;

final class UtcTimestamp extends DateTime
{
    protected function format(Carbon $carbon): string
    {
        return $carbon->toISOString();
    }
}
