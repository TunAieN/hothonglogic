<?php

namespace Database\Seeders;

use App\Models\ShippingRate;
use App\Services\Shipping\CrossBorderTierPricing;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class CrossBorderFoundationSeeder extends Seeder
{
    private const EFFECTIVE_FROM = '2026-12-01';

    public function run(): void
    {
        DB::transaction(function () {
            // Lock the verified warehouse rows first so concurrent runs use the same seed keys.
            $china = $this->warehouse('cn_warehouses', 'QC', '/Guangzhou|Quang Chau|Quảng Châu/iu');
            $vietnam = $this->warehouse('vn_warehouses', 'VN', '/Hà Nội|Ha Noi|Hanoi/iu');

            $route = $this->ensure('cross_border_routes', ['code' => 'QC-HN-01'], [
                'name' => 'Quảng Châu → Hà Nội',
                'cn_warehouse_id' => $china,
                'vn_warehouse_id' => $vietnam,
                'description' => 'Tuyến vận chuyển quốc tế thử nghiệm.',
                'status' => 'active',
                'is_demo' => 1,
            ]);
            $partner = $this->ensure('logistics_partners', ['code' => 'VT-LOGISTICS-DEMO'], [
                'name' => 'VT Logistics Demo',
                'status' => 'active',
                'is_demo' => 1,
                'note' => 'Đối tác giả lập, không đại diện hợp đồng thực tế.',
            ]);

            $this->seedService($route, $partner, 'normal', 'Tiêu chuẩn', 5, 8, 1, [22000, 20000, 18000], [35000, 32000, 29000]);
            $this->seedService($route, $partner, 'fast', 'Nhanh', 2, 4, 2, [36000, 33000, 30000], [55000, 50000, 46000]);
        }, 3);
    }

    private function warehouse(string $table, string $code, string $location): int
    {
        $matches = DB::table($table)->where('code', $code)->where('status', 'active')->lockForUpdate()->get();
        if ($matches->count() !== 1 || ! preg_match($location, $matches[0]->name.' '.$matches[0]->address)) {
            throw new RuntimeException("A unique active warehouse with the expected location is required for {$table}: {$code}.");
        }

        return $matches[0]->id;
    }

    private function seedService(int $route, int $partner, string $code, string $name, int $etaMin, int $etaMax, int $sort, array $cost, array $retail): void
    {
        $service = $this->ensure('cross_border_services', ['code' => $code], [
            'name' => "Vận chuyển {$name}",
            'description' => 'ETA dự kiến từ lúc xuất lô Trung Quốc đến kho Việt Nam.',
            'eta_min_days' => $etaMin,
            'eta_max_days' => $etaMax,
            'sort_order' => $sort,
            'is_active' => 1,
            'is_demo' => 1,
        ]);
        $offering = $this->ensure('partner_service_offerings', [
            'partner_id' => $partner, 'route_id' => $route, 'service_id' => $service,
        ], ['is_active' => 1]);

        $card = $this->ensure('partner_rate_cards', ['code' => 'VT-DEMO-QC-HN-'.strtoupper($code)], [
            'partner_id' => $partner,
            'partner_service_offering_id' => $offering,
            'name' => "[DEMO] VT Logistics — {$name} — Quảng Châu/Hà Nội",
            'currency' => 'VND',
            'pricing_basis' => 'batch_chargeable_weight',
            'effective_from' => self::EFFECTIVE_FROM,
            'status' => 'draft',
            'is_demo' => 1,
        ] + $this->progressiveMethod('partner_rate_cards'));

        $rate = $this->ensure('shipping_rates', [
            'name' => "[DEMO] VietTrung — {$name} — Quảng Châu/Hà Nội",
            'cross_border_service_id' => $service,
            'cross_border_route_id' => $route,
        ], [
            'status' => ShippingRate::STATUS_INACTIVE,
            'route_type' => $code,
            'effective_from' => self::EFFECTIVE_FROM,
            'valid_from' => self::EFFECTIVE_FROM,
            'valid_to' => '2099-12-31',
        ] + $this->progressiveMethod('shipping_rates'));

        $bounds = [
            ['0.000', '5.000', '0.001', '0.01', '5.00', 'Trên 0 đến 5 kg'],
            ['5.000', '20.000', '5.001', '5.01', '20.00', 'Trên 5 đến 20 kg'],
            ['20.000', null, '20.001', '20.01', null, 'Trên 20 kg'],
        ];

        foreach ($bounds as $i => [$minimum, $maximum, $retailMinimum, $legacyMinimum, $legacyMaximum, $label]) {
            $this->ensure('partner_rate_tiers', ['rate_card_id' => $card, 'sort_order' => $i + 1], [
                'min_weight' => $minimum,
                'max_weight' => $maximum,
                'unit_price' => $cost[$i].'.00',
            ]);
            // Existing retail matching includes both endpoints at the column's precision.
            $this->ensure('shipping_rate_details', ['rate_id' => $rate, 'sort_order' => $i + 1], [
                'shipping_rate_id' => $rate,
                'min_weight' => $retailMinimum,
                'max_weight' => $maximum,
                'weight_from' => $legacyMinimum,
                'weight_to' => $legacyMaximum,
                'price_per_kg' => $retail[$i].'.00',
                'price' => $retail[$i].'.00',
                'price_type' => 'per_kg',
                'description' => $label,
            ]);
        }

        if (DB::table('partner_rate_tiers')->where('rate_card_id', $card)->count() !== count($bounds)
            || DB::table('shipping_rate_details')->where('rate_id', $rate)->count() !== count($bounds)) {
            throw new RuntimeException('An existing demo rate contains unexpected tiers.');
        }
    }

    private function progressiveMethod(string $table): array
    {
        return Schema::hasColumn($table, 'calculation_method')
            ? ['calculation_method' => CrossBorderTierPricing::PROGRESSIVE]
            : [];
    }

    private function ensure(string $table, array $key, array $attributes): int
    {
        $query = DB::table($table)->where($key);
        $matches = $query->lockForUpdate()->limit(2)->get();

        if ($matches->isEmpty()) {
            return DB::table($table)->insertGetId($key + $attributes + [
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($matches->count() !== 1) {
            throw new RuntimeException("Ambiguous demo seed key in {$table}.");
        }

        $existing = $matches->first();
        foreach ($key + $attributes as $column => $value) {
            if ($existing->{$column} !== $value) {
                throw new RuntimeException("Existing record differs from the demo seed in {$table}.{$column}.");
            }
        }

        return $existing->id;
    }
}
