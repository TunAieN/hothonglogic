<?php

namespace Database\Seeders;

use App\Models\FeeRateCard;
use App\Services\Fees\QuantityFeeCalculator;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in QA fixture: creates drafts only, never enables a service or modifies PURCHASE. */
class ConsignmentVasQaSeeder extends Seeder
{
    public function run(): void
    {
        $db = config('database.connections.mysql');
        if (! app()->environment('testing') || config('database.default') !== 'mysql' || ! empty($db['url']) || ! empty($db['unix_socket'])) {
            throw new \LogicException('ConsignmentVasQaSeeder requires the isolated QA MySQL connection.');
        }
        DatabaseSafetyGuard::assertSafeTestDatabase('mysql', $db['database'], 'logistics_system_test', $db['host'], $db['port'], '127.0.0.1', 3311, $db['username'], 'viettrung_qa_runner');
        DB::transaction(function () {
            foreach (self::rules() as $code => $rules) {
                app(QuantityFeeCalculator::class)->validate($rules);
                $service = DB::table('fee_services')->where('code', $code)->lockForUpdate()->first();
                if (! $service) {
                    throw new \RuntimeException('Thiếu migration092.');
                }
                $name = '[QA] '.$service->name.' — cấu hình mẫu';
                if (FeeRateCard::where('service_id', $service->id)->where('name', $name)->exists()) {
                    continue;
                }
                FeeRateCard::create(['service_id' => $service->id, 'name' => $name,
                    'version' => ((int) FeeRateCard::where('service_id', $service->id)->max('version')) + 1,
                    'status' => 'draft', 'calculation_method' => 'quantity_rules', 'effective_from' => now(),
                    'quantity_rules' => json_encode($rules, JSON_THROW_ON_ERROR)]);
            }
        }, 3);
    }

    public static function rules(): array
    {
        $base = ['combination' => 'max', 'rounding_method' => 'HALF_UP', 'rounding_step' => '1', 'measurement_basis' => 'initial',
            'volumetric_divisor' => '6000', 'minimum_fee_vnd' => '0', 'fixed_fee_vnd' => '0'];
        $component = function (string $basis, string $method, array $bounds, array $prices): array {
            $bands = [];
            foreach ($prices as $i => $price) {
                $bands[] = ['from' => (string) $bounds[$i], 'to' => isset($bounds[$i + 1]) ? (string) $bounds[$i + 1] : null, 'unit_price_vnd' => (string) $price];
            }

            return ['basis_unit' => $basis, 'method' => $method, 'bands' => $bands];
        };

        return [
            'INSPECTION' => array_replace($base, ['combination' => 'sum', 'components' => [$component('item', 'progressive', [0, 10, 50, 100], [3000, 2000, 1500, 1000])]]),
            'WOOD_PACKING' => array_replace($base, ['minimum_fee_vnd' => '30000', 'components' => [
                $component('actual_kg', 'flat_tier', [0, 10, 30, 50], [10000, 9000, 8000, 7000]),
                $component('m3', 'flat_tier', [0, '0.1', '0.5', 1], [1500000, 1300000, 1100000, 1000000]),
            ]]),
            'SHOCK_PROTECTION' => array_replace($base, ['minimum_fee_vnd' => '10000', 'components' => [
                $component('actual_kg', 'flat_tier', [0, 10, 30, 50], [5000, 4500, 4000, 3500]),
                $component('m3', 'flat_tier', [0, '0.1', '0.5', 1], [600000, 550000, 500000, 450000]),
            ]]),
        ];
    }
}
