<?php

namespace App\Services\Orders;

use Illuminate\Database\Eloquent\Builder;

/** Read-only classification by product URL host, never by the first item or title. */
final class OrderPlatformFilter
{
    public const PLATFORMS = ['1688', 'taobao', 'tmall'];

    public static function fromUrl(?string $value): ?string
    {
        $url = trim((string) $value);
        if (! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return null;
        }
        if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null || parse_url($url, PHP_URL_PORT) !== null) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach (self::PLATFORMS as $platform) {
            if ($host === $platform.'.com' || str_ends_with($host, '.'.$platform.'.com')) {
                return $platform;
            }
        }

        return null;
    }

    public static function apply(Builder $query, string $platform): Builder
    {
        if ($platform === 'mixed') {
            return $query->where(function (Builder $mixed) {
                foreach ([['1688', 'taobao'], ['1688', 'tmall'], ['taobao', 'tmall']] as [$first, $second]) {
                    $mixed->orWhere(function (Builder $pair) use ($first, $second) {
                        self::apply($pair, $first);
                        self::apply($pair, $second);
                    });
                }
            });
        }

        if (in_array($platform, self::PLATFORMS, true)) {
            // Parameter binding + an anchored authority prevent query/path spoofing.
            $domain = $platform.'[.]com';
            $pattern = '^https?://([a-z0-9_-]+[.])*'.$domain.'([/?#]|$)';
            $query->whereHas('items', fn (Builder $items) => $items->whereRaw('LOWER(TRIM(product_link)) REGEXP ?', [$pattern]));
        }

        return $query;
    }
}
