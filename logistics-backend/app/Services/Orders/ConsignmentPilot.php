<?php

namespace App\Services\Orders;

use App\Models\CustomerAccount;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Services\Fees\QuantityFeeCalculator;
use Illuminate\Support\Facades\DB;

final class ConsignmentPilot
{
    public const PREFIX = 'KG-UAT-';
    public const RATE_PREFIX = '[UAT MAIN 2026-12-14] ';
    public const MESSAGE = 'Đơn ký gửi trong phạm vi phát triển chưa được lập nghĩa vụ tài chính.';
    public const LEGACY_MESSAGE = 'Khai báo thử đã đóng theo cơ chế cũ trước khi tiếp nhận tại kho.';

    public static function customer(?CustomerAccount $account): bool
    {
        $pilot = config('consignment.pilot', []);
        if (! $account || ($pilot['enabled'] ?? false) !== true
            || (int) $account->id !== ($pilot['account_id'] ?? null)
            || (int) $account->customer_id !== ($pilot['customer_id'] ?? null)) {
            return false;
        }
        return app(self::class)->mainDevelopmentInstance();
    }

    public function mainDevelopmentInstance(): bool
    {
        if (! app()->environment('local')) return false;
        $db = DB::selectOne('SELECT DATABASE() db, @@port port, @@server_uuid uuid');

        return $db->db === 'logistics_system' && (int) $db->port === 3310
            && $db->uuid === '38314517-e061-11f1-9329-b44506abce66';
    }

    public static function order(Order $order): bool
    {
        return self::archived($order) || self::financeHeld($order);
    }

    public static function archived(Order $order): bool
    {
        return str_starts_with((string) $order->order_code, self::PREFIX);
    }

    public static function financeHeld(Order $order): bool
    {
        return $order->service_order_kind === 'consignment'
            && ($order->consignmentDetail?->warehouse_snapshot['finance_hold'] ?? false) === true;
    }

    public static function assertChoice(int $warehouse, int $route, int $service, int $destination): void
    {
        abort_unless($warehouse === config('consignment.pilot.cn_warehouse_id')
            && $route === config('consignment.pilot.route_id')
            && $destination === config('consignment.pilot.vn_warehouse_id')
            && in_array($service, config('consignment.pilot.service_ids', []), true),
            422, 'Chọn kho, tuyến và phương thức đã mở riêng cho đợt thử ký gửi.');
    }

    public static function rates(): array
    {
        $ids = config('consignment.pilot.rate_cards', []);
        $hashes = config('consignment.pilot.rate_rule_hashes', []);
        return FeeRateCard::whereIn('id', array_values($ids))->where('status', 'draft')->get()
            ->map(function (FeeRateCard $card) use ($ids, $hashes) {
                $service = DB::table('fee_services')->where('id', $card->service_id)->where('is_active', true)->first();
                $rules = $card->getRawOriginal('quantity_rules');
                if (! $service || ! in_array($service->code, ValueAddedCatalogue::OFFERED, true)
                    || (int) $card->id !== ($ids[$service->code] ?? null)
                    || ! str_starts_with($card->name, self::RATE_PREFIX) || ! is_string($rules)
                    || ! hash_equals($hashes[$card->id] ?? '', hash('sha256', $rules))) {
                    return null;
                }
                $decoded = json_decode($rules, true, flags: JSON_THROW_ON_ERROR);
                app(QuantityFeeCalculator::class)->validate($decoded);

                return ['service_id' => (int) $service->id, 'code' => $service->code,
                    'name' => $service->name, 'description' => 'Bảng giá dự toán nội bộ, chưa dùng để thu phí.',
                    'rate_card_id' => (int) $card->id, 'version' => $card->version, 'rules' => $decoded];
            })->filter()->values()->all();
    }
}
