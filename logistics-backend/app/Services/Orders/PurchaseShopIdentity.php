<?php

namespace App\Services\Orders;

use App\Exceptions\TaobaoPurchaseValidationException;

final class PurchaseShopIdentity
{
    public static function platform(?string $url): ?string
    {
        $host = strtolower((string) parse_url($url ?? '', PHP_URL_HOST));
        foreach (['1688.com' => '1688', 'taobao.com' => 'taobao', 'tmall.com' => 'taobao'] as $domain => $platform) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) return $platform;
        }
        return null;
    }

    public static function shop($item): ?string
    {
        $id = trim((string) $item->shop_id);
        $profile = $item instanceof \App\Models\OrderItem ? $item->shop_source : null;
        if (($profile['verification_status'] ?? null) === 'conflict') return null;
        if (!empty($profile['shop_id'])) {
            if ($id !== '' && $id !== $profile['shop_id']) return null;
            $fromUrl = self::shop((object)['shop_id'=>null,'seller'=>$item->seller,'shop_name'=>null]);
            if ($fromUrl !== null && $fromUrl !== $profile['shop_id']) return null;
            return $profile['shop_id'];
        }
        if ($id !== '') return $id;
        // Names are display data. Only a recognized shop URL is a fallback identity.
        foreach ([$item->seller, $item->shop_name] as $value) {
            $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));
            if (preg_match('/^shop(\d+)\.(?:taobao\.com|world\.taobao\.com|tmall\.com)$/D', $host, $match)) return $match[1];
            if (preg_match('/^([a-z0-9-]+)\.1688\.com$/D', $host, $match) && !in_array($match[1], ['detail', 'www', 'm', 's', 'login', 'passport', 'work', 'trade', 'member', 'offer', 'open', 'buyer', 'seller'], true)) return 'url:'.$host;
        }
        return null;
    }

    public static function cleanName(?string $name): ?string
    {
        $raw = trim((string) $name);
        $clean = preg_replace('/\s*(?:\d+(?:\.\d+)?\s*(?:好评率|综合评分|评分)|好评率|平均\s*\d+\s*(?:小时|天)).*$/u', '', $raw);
        return ($clean !== '' ? $clean : $raw) ?: null;
    }

    // Only existing recognized shop URLs establish identity; an item/SKU ID never does.
    public static function sourceUrl(?string $input, ?string $productUrl): ?string
    {
        if (!trim((string) $input)) return null;
        $parts = parse_url(trim($input));
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
        $host = strtolower($parts['host'] ?? '');
        if (strlen($host) > 200 || array_filter(explode('.', $host), fn($label)=>strlen($label)>63)) return null;
        $url = strtolower($parts['scheme']).'://'.$host.'/';
        if (self::platform($url) !== self::platform($productUrl) || self::platform($url) === null) return null;
        return self::shop((object) ['shop_id'=>null, 'seller'=>$url, 'shop_name'=>null]) !== null ? $url : null;
    }

    public static function sourceAttributes(array $item): array
    {
        $profile = ShopSourceSnapshot::fromInput($item);
        return ['seller'=>$profile['shop_url'] ?? ($item['seller'] ?? null), 'shop_id'=>$profile['shop_id'], 'shop_name'=>$profile['shop_name']];
    }

    public static function validate(array $sources, ?string $platform, ?string $shopId, ?string $exceptionReason = null): void
    {
        if (!in_array($platform, ['taobao', '1688'], true)) {
            throw new TaobaoPurchaseValidationException('Cần xác minh nền tảng Taobao hoặc 1688 trước khi lưu đơn mua.', 'PURCHASE_PLATFORM_REQUIRED');
        }
        $chosen = trim((string) $shopId);
        $sourceShops = [];
        foreach ($sources as $source) {
            $shop = self::shop($source);
            $sourcePlatform = self::platform($source->product_link);
            if ($shop === null || $sourcePlatform === null || $chosen === '') {
                throw new TaobaoPurchaseValidationException('Chưa xác minh được định danh shop hoặc nền tảng của sản phẩm. Vui lòng kiểm tra thông tin shop trước khi lưu/xác nhận.', 'SHOP_IDENTITY_REQUIRED');
            }
            if ($sourcePlatform !== $platform) {
                throw new TaobaoPurchaseValidationException('Sản phẩm khác nền tảng. Vui lòng tạo đơn mua riêng cho nền tảng này.', 'PURCHASE_PLATFORM_MISMATCH');
            }
            $sourceShops[$shop] = true;
            if (count($sourceShops) > 1) {
                throw new TaobaoPurchaseValidationException('Sản phẩm thuộc shop khác. Vui lòng tạo đơn mua riêng cho shop này.', 'SHOP_MISMATCH');
            }
        }
        // Preserve the existing audited alternative-seller workflow only for one
        // verified source group. An exception never permits merging source shops.
        if (count($sourceShops) === 1 && !isset($sourceShops[$chosen]) && trim((string)$exceptionReason) === '') {
            throw new TaobaoPurchaseValidationException('Sản phẩm thuộc shop khác. Vui lòng tạo đơn mua riêng cho shop này.', 'SHOP_MISMATCH');
        }
    }
}
