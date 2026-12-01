<?php

namespace App\Services\Orders;

use App\Services\Products\ProductMetadataService;
use Illuminate\Support\Facades\Cache;

final class AutomaticShopSource
{
    public function __construct(private readonly ProductMetadataService $metadata) {}

    public function resolve(array $items, bool $refresh = false, array $extensionProfiles = []): array
    {
        $result=[]; $remainingFetches=2;
        foreach ($items as $item) {
            $profile=$item->shop_source;
            $id=PurchaseShopIdentity::shop($item);
            $platform=PurchaseShopIdentity::platform($item->product_link);
            if ($id && $platform) {
                $result[]=['id'=>(string)$item->id,'shop_id'=>$id,'shop_name'=>PurchaseShopIdentity::cleanName($item->shop_name) ?? PurchaseShopIdentity::cleanName($item->seller),
                    'seller'=>$item->seller,'product_link'=>$item->product_link,'shop_source'=>$profile,'shop_sync_status'=>'identified'];
                continue;
            }
            $proposal=null;
            if (isset($extensionProfiles[(string)$item->id])) {
                $candidate=ShopSourceSnapshot::fromInput(['product_url'=>$item->product_link,'shop_source'=>$extensionProfiles[(string)$item->id]]);
                if ($candidate['shop_id']) $proposal=$candidate;
            }
            if (!$proposal && ShopSourceSnapshot::productId($item->product_link) && $remainingFetches-- > 0) {
                $key='shop-source-public:v1:'.hash('sha256', (string)$item->product_link);
                if ($refresh) Cache::store('file')->forget($key);
                $proposal=Cache::store('file')->remember($key, 120, function() use ($item) {
                    try {
                        $read=$this->metadata->fetch($item->product_link, 3);
                        $candidate=$read['shop_source'] ?? null;
                        return is_array($candidate) && !empty($candidate['shop_id']) && ShopSourceSnapshot::sameProduct($candidate['product_url'] ?? null, $item->product_link) ? $candidate : [];
                    } catch (\Throwable) { return []; } // No login/CAPTCHA bypass and no manufactured identity.
                });
            }
            $result[]=['id'=>(string)$item->id,'shop_id'=>null,'shop_name'=>PurchaseShopIdentity::cleanName($item->shop_name) ?? PurchaseShopIdentity::cleanName($item->seller),
                'shop_source'=>$profile,'shop_sync_status'=>$proposal ? 'approval_required' : 'unavailable', 'proposed_shop_source'=>$proposal ?: null,
                'shop_sync_message'=>$proposal ? 'Đã tìm được nguồn shop; bổ sung cho đơn cũ cần phê duyệt.' : 'Chưa lấy được thông tin shop từ nguồn sản phẩm.'];
        }
        return ['items'=>$result];
    }
}
