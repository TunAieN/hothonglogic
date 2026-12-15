<?php

namespace App\Services\Orders;

use App\Services\Fees\ValueAddedService;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

final class ValueAddedCatalogue
{
    public const OFFERED = ['WOOD_PACKING', 'SHOCK_PROTECTION'];

    public static function offered(array $services): array
    {
        return array_values(array_filter($services, fn ($service) => in_array($service['code'] ?? null, self::OFFERED, true)));
    }

    public static function published(): array
    {
        return self::offered(app(ValueAddedService::class)->catalogue());
    }

    public static function assertOffered(int $serviceId): void
    {
        abort_unless(DB::table('fee_services')->where('id', $serviceId)->whereIn('code', self::OFFERED)->exists(),
            422, 'Dịch vụ này đã ngừng nhận đăng ký mới.');
    }

    public static function customerOptions(Order $order): ?array
    {
        $options = app(ValueAddedService::class)->customerOptions($order);
        $services = self::offered($options['services'] ?? []);
        return $services ? array_replace($options, ['services' => $services]) : null;
    }
}
