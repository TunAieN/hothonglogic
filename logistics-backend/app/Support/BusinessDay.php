<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

final class BusinessDay
{
    public static function constrain(Builder $query, string $column, DateTimeInterface|string|null $from, DateTimeInterface|string|null $to): Builder
    {
        if ($from !== null && $from !== '') {
            $query->where($column, '>=', self::start($from)->utc());
        }
        if ($to !== null && $to !== '') {
            $query->where($column, '<', self::start($to)->addDay()->utc());
        }

        return $query;
    }

    private static function start(DateTimeInterface|string $value): CarbonImmutable
    {
        $day = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr($value, 0, 10);

        return CarbonImmutable::createFromFormat('!Y-m-d', $day, config('app.business_timezone', 'Asia/Ho_Chi_Minh'));
    }
}
