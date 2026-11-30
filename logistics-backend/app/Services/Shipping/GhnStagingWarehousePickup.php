<?php

namespace App\Services\Shipping;

use App\Models\VnWarehouse;

final class GhnStagingWarehousePickup
{
    public function verify(VnWarehouse $warehouse, array $shop): array
    {
        $shopId = (int) config('services.ghn.shop_id');
        $pickup = config('services.ghn.staging_warehouse_pickups', [])[$warehouse->id] ?? null;
        abort_unless(is_array($pickup) && (int) ($pickup['shop_id'] ?? 0) === $shopId
            && (int) ($pickup['province_id'] ?? 0) > 0 && (int) ($pickup['district_id'] ?? 0) > 0
            && trim((string) ($pickup['ward_code'] ?? '')) !== '' && trim((string) ($pickup['phone'] ?? '')) !== '',
            422, "Kho {$warehouse->name} (#{$warehouse->id}) chưa có cấu hình lấy hàng cho Shop GHN {$shopId}. Cần xác minh mã tỉnh, quận, phường và số liên hệ lấy hàng.");
        abort_unless((int) ($shop['_id'] ?? 0) === $shopId && (int) $shop['district_id'] === (int) $pickup['district_id']
            && (string) $shop['ward_code'] === (string) $pickup['ward_code'],
            422, "Mã quận/phường lấy hàng của Shop GHN {$shopId} không khớp cấu hình kho #{$warehouse->id}.");
        $warehouseAddress = self::normalize($warehouse->address);
        abort_unless($warehouseAddress !== '' && $warehouseAddress === self::normalize($shop['address'] ?? null),
            422, "Địa chỉ chi tiết của kho {$warehouse->name} (#{$warehouse->id}) không khớp điểm lấy hàng Shop GHN {$shopId}. Hãy đối chiếu địa chỉ kho hoặc chọn Shop đã đăng ký đúng điểm lấy hàng.");
        $phone = self::phone($pickup['phone']);
        abort_unless(preg_match('/^0[0-9]{9,10}$/D', $phone) && $phone === self::phone($shop['phone'] ?? ''),
            422, "Số liên hệ lấy hàng của Shop GHN {$shopId} không khớp cấu hình kho #{$warehouse->id}.");

        return $pickup;
    }

    private static function normalize(?string $address): string
    {
        $address = mb_strtolower($address ?? '', 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $address = \Normalizer::normalize($address, \Normalizer::FORM_C) ?: $address;
        }
        $address = preg_replace('/\btp\.?\s+(?=\p{L})/u', 'thành phố ', $address);
        $address = preg_replace('/\bp\.\s+(?=\p{L}|\d)/u', 'phường ', $address);
        $address = preg_replace('/\bq\.\s+(?=\p{L}|\d)/u', 'quận ', $address);
        $address = preg_replace('/(?<!\p{L})đ\.\s+(?=\p{L})/u', 'đường ', $address);
        $address = preg_replace('/([,;]\s*)(?:phường|quận)\s+/u', '$1', $address);
        $address = preg_replace('/(?<=\d)\s*([\/-])\s*(?=\d)/', '$1', $address);
        $address = preg_replace('/(?:^|[,;]\s*)tỉnh\s+/u', ', ', $address);
        $address = preg_replace('/[,;]\s*(?:việt nam|vietnam)\s*$/u', '', $address);

        return trim(preg_replace('/[\s,.;]+/u', ' ', $address));
    }

    private static function phone(string $phone): string
    {
        return preg_replace('/^(?:\+?84)(?=\d{9}$)/', '0', preg_replace('/[\s.-]/', '', $phone));
    }
}
