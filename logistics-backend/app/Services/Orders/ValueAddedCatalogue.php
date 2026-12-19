<?php

namespace App\Services\Orders;

use App\Services\Fees\ValueAddedService;
use App\Services\Finance\FinancialCommandService;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

final class ValueAddedCatalogue
{
    public const OFFERED = ['WOOD_PACKING', 'SHOCK_PROTECTION'];

    public const ENROLLMENT_TERMS = 'consignment-v2';

    public static function enrollmentOffers(array $services): array
    {
        $eligible = array_filter(self::offered($services), static fn ($service) =>
            ($service['rules']['measurement_basis'] ?? null) === 'initial'
            && ($service['code'] !== 'WOOD_PACKING' || (($service['rules']['combination'] ?? null) === 'max'
                && ! array_diff(['actual_kg', 'm3'], array_column($service['rules']['components'] ?? [], 'basis_unit')))));

        return array_values(array_map(static fn ($service) =>
            $service + ['offer_fingerprint' => FinancialCommandService::hash($service)], $eligible));
    }

    public static function offered(array $services): array
    {
        return array_values(array_filter($services, fn ($service) => in_array($service['code'] ?? null, self::OFFERED, true)));
    }

    public static function published(bool $approvedOnly = false): array
    {
        return self::offered(app(ValueAddedService::class)->catalogue(approvedOnly: $approvedOnly));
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
