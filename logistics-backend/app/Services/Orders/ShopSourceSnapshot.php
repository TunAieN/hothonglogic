<?php

namespace App\Services\Orders;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ShopSourceSnapshot
{
    private const PATTERN = '/(?:^|\n)\[VT-SHOP-SOURCE:v1:([A-Za-z0-9+\/=]+):([a-f0-9]{64})\]$/D';

    public static function productId(?string $url): ?string
    {
        if (!PurchaseShopIdentity::platform($url)) return null;
        parse_str((string)parse_url((string)$url, PHP_URL_QUERY), $query);
        if (isset($query['id']) && is_string($query['id']) && preg_match('/^\d+$/D', $query['id'])) return $query['id'];
        return preg_match('~^/offer/(\d+)\.html$~D', (string)parse_url((string)$url, PHP_URL_PATH), $match) ? $match[1] : null;
    }

    public static function sameProduct(?string $first, ?string $second): bool
    {
        return self::productId($first) !== null && self::productId($first) === self::productId($second)
            && PurchaseShopIdentity::platform($first) === PurchaseShopIdentity::platform($second);
    }

    public static function fromInput(array $item): array
    {
        $raw = $item['shop_source'] ?? [];
        $productUrl = $item['product_url'];
        $productId = self::productId($productUrl);
        if ($raw && (!self::sameProduct($raw['product_url'] ?? null, $productUrl)
            || (isset($raw['product_id']) && $raw['product_id'] !== $productId)
            || (isset($raw['platform']) && (strtolower($raw['platform']) === 'tmall' ? 'taobao' : strtolower($raw['platform'])) !== strtolower(PurchaseShopIdentity::platform($productUrl) ?? '')))) {
            throw new HttpException(422, 'Thông tin shop không gắn với đúng sản phẩm nguồn. Hãy lấy lại sản phẩm bằng Extension.');
        }
        $url = PurchaseShopIdentity::sourceUrl($raw['shop_url'] ?? $item['seller_url'] ?? null, $productUrl);
        $id = $url ? PurchaseShopIdentity::shop((object)['shop_id'=>null,'seller'=>$url,'shop_name'=>null]) : null;
        if ($id && !empty($item['seller_url'])) {
            $other=PurchaseShopIdentity::sourceUrl($item['seller_url'],$productUrl);
            if (!$other || PurchaseShopIdentity::shop((object)['shop_id'=>null,'seller'=>$other,'shop_name'=>null]) !== $id) throw new HttpException(422, 'URL shop gửi kèm không khớp snapshot nguồn.');
        }
        if ($id && PurchaseShopIdentity::platform($productUrl) === 'taobao' && !empty($raw['shop_id_observed']) && $raw['shop_id_observed'] !== $id) throw new HttpException(422, 'Shop ID trong khối shop không khớp URL nguồn.');
        if ($id && !empty($raw['shop_id']) && $raw['shop_id'] !== $id) throw new HttpException(422, 'Shop ID không khớp URL shop nguồn.');
        return ['version'=>1, 'platform'=>PurchaseShopIdentity::platform($productUrl), 'product_id'=>$productId,
            'product_url'=>$productUrl, 'source_url'=>$productUrl, 'shop_id'=>$id, 'shop_url'=>$url,
            'shop_name'=>PurchaseShopIdentity::cleanName($raw['shop_name'] ?? $item['shop_name'] ?? $item['seller'] ?? null),
            'shop_id_observed'=>$raw['shop_id_observed'] ?? null, 'seller_id'=>$raw['seller_id'] ?? null, 'shop_url_original'=>$raw['shop_url_original'] ?? $item['seller_url'] ?? $raw['shop_url'] ?? null,
            'collected_at'=>isset($raw['collected_at']) ? Carbon::parse($raw['collected_at'])->toISOString() : now()->toISOString(),
            'collection_source'=>in_array($raw['collection_source'] ?? null, ['customer_extension','backend_public_page'], true) ? $raw['collection_source'] : 'legacy_client_snapshot',
            'verification_status'=>$id && $productId ? 'identified' : 'unavailable'];
    }

    public static function append(?string $note, array $profile): string
    {
        $encoded = base64_encode(json_encode($profile, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $encoded, (string)config('app.key'));
        return trim((string)$note)."\n[VT-SHOP-SOURCE:v1:".$encoded.':'.$signature.']';
    }

    public static function authenticated(?string $note): ?array
    {
        if (!preg_match(self::PATTERN, (string)$note, $match)
            || !hash_equals(hash_hmac('sha256', $match[1], (string)config('app.key')), $match[2])) return null;
        $value=json_decode(base64_decode($match[1],true) ?: '',true);
        return is_array($value) ? $value : null;
    }

    public static function read(?string $note, ?string $productUrl): ?array
    {
        $value=self::authenticated($note);
        return $value && self::sameProduct($value['product_url'] ?? null,$productUrl) ? $value : null;
    }

    public static function humanNote(?string $note, ?string $productUrl): ?string
    {
        return self::authenticated($note) ? (trim(preg_replace(self::PATTERN, '', $note)) ?: null) : $note;
    }
}
