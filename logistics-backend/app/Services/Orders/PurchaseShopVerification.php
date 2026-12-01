<?php

namespace App\Services\Orders;

final class PurchaseShopVerification
{
    /** Checks saved source evidence only. Never writes source items or accepts a claimed ID as proof. */
    public function check(array $sources, ?string $candidateUrl = null): array
    {
        $items = []; $missing = []; $groups = [];
        foreach ($sources as $source) {
            $platform = PurchaseShopIdentity::platform($source->product_link);
            $id = PurchaseShopIdentity::shop($source);
            $sourceUrl = PurchaseShopIdentity::sourceUrl($source->seller, $source->product_link)
                ?? PurchaseShopIdentity::sourceUrl($source->shop_name, $source->product_link);
            $items[] = ['id'=>(string)$source->id, 'platform'=>$platform, 'shop_id'=>$id,
                'shop_name'=>PurchaseShopIdentity::cleanName($source->shop_name) ?? PurchaseShopIdentity::cleanName($source->seller),
                'seller'=>$source->seller, 'product_link'=>$source->product_link, 'shop_url'=>$sourceUrl];
            if (!$platform || !$id) $missing[] = (string)$source->id;
            else $groups[$platform.':'.$id] = true;
        }
        if (count($groups)>1) return ['verified'=>false, 'status'=>'shop_mismatch', 'message'=>'Sản phẩm thuộc shop khác. Vui lòng tạo đơn mua riêng.', 'items'=>$items];
        if ($missing) return ['verified'=>false, 'status'=>'missing_source_identity', 'message'=>'Thiếu shop ID/URL trong nguồn đã lưu. Lấy lại dữ liệu bằng Extension; bổ sung nguồn cho đơn cũ cần được phê duyệt. URL nhập riêng lẻ chưa đủ căn cứ.', 'missing_item_ids'=>$missing, 'items'=>$items];
        $first = $items[0];
        if ($candidateUrl) {
            $url = PurchaseShopIdentity::sourceUrl($candidateUrl, $sources[0]->product_link);
            $candidateId = $url ? PurchaseShopIdentity::shop((object)['shop_id'=>null,'seller'=>$url,'shop_name'=>null]) : null;
            if (!$candidateId || $candidateId !== $first['shop_id']) return ['verified'=>false, 'status'=>'candidate_mismatch', 'message'=>'URL shop không khớp định danh đã lưu của sản phẩm nguồn.', 'items'=>$items];
        }
        PurchaseShopIdentity::validate($sources, $first['platform'], $first['shop_id']);
        return ['verified'=>true, 'status'=>'verified', 'platform'=>$first['platform'], 'shop_id'=>$first['shop_id'], 'shop_name'=>$first['shop_name'], 'shop_url'=>$first['shop_url'], 'items'=>$items];
    }
}
