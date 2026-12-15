<?php

namespace Tests\Feature;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Services\Shipping\ShippingRateService;
use Database\Seeders\CrossBorderFoundationSeeder;
use Database\Seeders\CrossBorderPartnerRoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CrossBorderFoundationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();

        DB::table('cn_warehouses')->updateOrInsert(['code' => 'QC'], [
            'name' => 'Quang Chau', 'address' => 'Guangzhou', 'status' => 'active',
        ]);
        DB::table('vn_warehouses')->updateOrInsert(['code' => 'VN'], [
            'name' => 'Hà Nội', 'address' => 'Hà Nội', 'status' => 'active',
        ]);
    }

    public function test_seeding_twice_creates_only_demo_foundation_and_preserves_legacy_records(): void
    {
        $customer = DB::table('customers')->insertGetId(['code' => 'CB-TEST', 'name' => 'Baseline', 'phone' => '0999000001']);
        $order = DB::table('orders')->insertGetId(['order_code' => 'CB-BASELINE', 'customer_id' => $customer]);
        $voucher = DB::table('payment_vouchers')->insertGetId([
            'voucher_code' => 'CB-PAY-BASELINE', 'customer_id' => $customer,
            'subtotal' => '12345.00', 'total_amount' => '12345.00',
        ]);
        DB::table('shipping_rates')->updateOrInsert(['id' => 1], [
            'name' => 'Baseline common rate', 'status' => 'active', 'valid_from' => '2026-01-01',
            'valid_to' => '2027-01-01', 'effective_from' => '2026-01-01',
        ]);
        DB::table('shipping_rate_details')->insert([
            'rate_id' => 1, 'weight_from' => '0.01', 'weight_to' => '5.00', 'price_per_kg' => '27000.00',
        ]);

        $baseline = $this->legacyRows($order, $voucher);
        // The guarded QA database may already contain other demo fixtures.
        // The seeder owns fast/normal and must preserve every other demo row.
        $otherDemoRows = DB::table('cross_border_services')->where('is_demo', true)->whereNotIn('code', ['fast', 'normal'])->orderBy('id')->get()->toJson();
        $this->seed(CrossBorderFoundationSeeder::class);
        $this->seed(CrossBorderFoundationSeeder::class);
        $this->assertSame($baseline, $this->legacyRows($order, $voucher));
        $this->assertFalse(DB::table('order_cross_border_services')->where('order_id', $order)->exists());
        $this->assertEquals(1, app(ShippingRateService::class)->findActiveRate(['date' => '2026-12-01'])->id);

        $this->assertSame($otherDemoRows, DB::table('cross_border_services')->where('is_demo', true)->whereNotIn('code', ['fast', 'normal'])->orderBy('id')->get()->toJson());
        $this->assertSame(['fast', 'normal'], DB::table('cross_border_services')->where('is_demo', true)->whereIn('code', ['fast', 'normal'])->orderBy('code')->pluck('code')->all());
        $this->assertEquals([2, 5], DB::table('cross_border_services')->where('is_demo', true)->whereIn('code', ['fast', 'normal'])->orderBy('code')->pluck('eta_min_days')->all());
        $this->assertEquals([4, 8], DB::table('cross_border_services')->where('is_demo', true)->whereIn('code', ['fast', 'normal'])->orderBy('code')->pluck('eta_max_days')->all());
        $route = DB::table('cross_border_routes')->where('code', 'QC-HN-01')->sole();
        $partner = DB::table('logistics_partners')->where('code', 'VT-LOGISTICS-DEMO')->sole();
        $this->assertSame('QC', DB::table('cn_warehouses')->where('id', $route->cn_warehouse_id)->value('code'));
        $this->assertSame('VN', DB::table('vn_warehouses')->where('id', $route->vn_warehouse_id)->value('code'));
        $this->assertSame(2, DB::table('partner_service_offerings')->where('partner_id', $partner->id)->where('route_id', $route->id)->count());
        $this->assertSame(2, DB::table('partner_rate_cards')->where('partner_id', $partner->id)->count());

        $expected = [
            'normal' => [['22000.00', '20000.00', '18000.00'], ['35000.00', '32000.00', '29000.00']],
            'fast' => [['36000.00', '33000.00', '30000.00'], ['55000.00', '50000.00', '46000.00']],
        ];
        foreach ($expected as $service => [$cost, $retail]) {
            $card = DB::table('partner_rate_cards')->where('code', 'VT-DEMO-QC-HN-'.strtoupper($service))->sole();
            $rate = DB::table('shipping_rates')->where('cross_border_route_id', $route->id)->where('route_type', $service)->sole();
            $costTiers = DB::table('partner_rate_tiers')->where('rate_card_id', $card->id)->orderBy('sort_order')->get();
            $retailTiers = DB::table('shipping_rate_details')->where('rate_id', $rate->id)->orderBy('sort_order')->get();
            $this->assertSame('2026-12-01', $card->effective_from);
            $this->assertSame('VND', $card->currency);
            $this->assertSame('draft', $card->status);
            $this->assertSame('inactive', $rate->status);
            $this->assertSame($cost, $costTiers->pluck('unit_price')->all());
            $this->assertSame($retail, $retailTiers->pluck('price')->all());
            $this->assertSame(['0.000', '5.000', '20.000'], $costTiers->pluck('min_weight')->all());
            $this->assertSame(['0.001', '5.001', '20.001'], $retailTiers->pluck('min_weight')->all());
            $this->assertSame(['5.000', '20.000', null], $costTiers->pluck('max_weight')->all());
            $this->assertSame(['5.000', '20.000', null], $retailTiers->pluck('max_weight')->all());
        }
    }

    public function test_database_rejects_duplicate_codes_offerings_and_invalid_foreign_keys(): void
    {
        $this->seed(CrossBorderFoundationSeeder::class);
        $keys = [
            'cross_border_services' => ['code' => 'normal'],
            'logistics_partners' => ['code' => 'VT-LOGISTICS-DEMO'],
            'cross_border_routes' => ['code' => 'QC-HN-01'],
            'partner_service_offerings' => [],
        ];
        foreach ($keys as $table => $key) {
            $row = (array) DB::table($table)->where($key)->first();
            unset($row['id']);
            $this->assertRejected(1062, fn () => DB::table($table)->insert($row));
        }

        $this->assertRejected(1452, fn () => DB::table('partner_service_offerings')->insert([
            'partner_id' => 0, 'route_id' => 0, 'service_id' => 0,
        ]));
    }

    public function test_database_rejects_negative_and_overlapping_partner_tiers_on_insert_and_update(): void
    {
        $this->seed(CrossBorderFoundationSeeder::class);
        $card = DB::table('partner_rate_cards')->where('code', 'VT-DEMO-QC-HN-NORMAL')->value('id');
        $tiers = DB::table('partner_rate_tiers')->where('rate_card_id', $card);
        $this->assertRejected(1452, fn () => DB::table('partner_rate_tiers')->insert([
            'rate_card_id' => $card, 'min_weight' => '4.000', 'max_weight' => '6.000',
            'unit_price' => '100.00', 'sort_order' => 4,
        ]));
        $this->assertRejected(1452, fn () => (clone $tiers)->where('sort_order', 2)->update(['min_weight' => '4.999']));
        $this->assertRejected(3819, fn () => (clone $tiers)->where('sort_order', 1)->update(['unit_price' => '-0.01']));
        $clone = (array) DB::table('partner_rate_cards')->where('id', $card)->sole();
        unset($clone['id']);
        $clone['code'] = 'VT-DEMO-NEGATIVE-TEST';
        $emptyCard = DB::table('partner_rate_cards')->insertGetId($clone);
        $this->assertRejected(3819, fn () => DB::table('partner_rate_tiers')->insert([
            'rate_card_id' => $emptyCard, 'min_weight' => '0.000', 'max_weight' => null,
            'unit_price' => '-0.01', 'sort_order' => 1,
        ]));
        $this->assertSame(3, $tiers->count());
    }

    public function test_partner_foundation_keeps_batch_access_disabled_even_with_an_assignment(): void
    {
        // Exercise first provisioning without overwriting an already configured QA role.
        // DatabaseTransactions restores the existing role key and all grants on teardown.
        $existing = Role::where('key', 'china_warehouse_partner')->first();
        if ($existing) $existing->update(['key' => 'qa_retained_partner_'.$existing->id]);
        $this->seed(CrossBorderFoundationSeeder::class);
        $this->seed(CrossBorderPartnerRoleSeeder::class);
        $this->seed(CrossBorderPartnerRoleSeeder::class);
        $role = Role::query()->where('key', 'china_warehouse_partner')->sole();
        $this->assertSame([], $role->permissions);
        $actor = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->actingAs($actor);

        $warehouse = DB::table('cn_warehouses')->where('code', 'QC')->value('id');
        $outside = DB::table('cn_warehouses')->insertGetId(['code' => 'CB-OTHER', 'name' => 'Other warehouse']);
        DB::table('partner_user_warehouses')->insert([
            'user_id' => $actor->id, 'cn_warehouse_id' => $warehouse,
            'partner_id' => DB::table('logistics_partners')->where('code', 'VT-LOGISTICS-DEMO')->value('id'),
        ]);
        foreach (['cn_batches.read', 'cn_batches.create', 'cn_batches.update', 'cn_batches.dispatch'] as $permission) {
            $this->assertFalse(app(PermissionService::class)->allows($actor, $permission));
        }

        $this->assertSame(0, app(CnBatchResolver::class)->list()->count());
        $this->expectException(CnPackageInputException::class);
        $this->expectExceptionMessage('Bạn không có quyền thao tác với lô của kho này.');
        app(CnBatchResolver::class)->listForPackages(null, ['warehouse_id' => $outside]);
    }

    public function test_partner_role_seeder_preserves_explicit_existing_permissions(): void
    {
        $role = Role::updateOrCreate(['key' => 'china_warehouse_partner'], ['name' => 'QA configured partner', 'permissions' => ['cn_batches.read']]);
        $this->seed(CrossBorderPartnerRoleSeeder::class);
        $this->assertSame(['cn_batches.read'], $role->fresh()->permissions);
    }

    private function legacyRows(int $order, int $voucher): array
    {
        return [
            (array) DB::table('shipping_rates')->where('id', 1)->sole(),
            DB::table('shipping_rate_details')->where('rate_id', 1)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            (array) DB::table('orders')->where('id', $order)->sole(),
            (array) DB::table('payment_vouchers')->where('id', $voucher)->sole(),
        ];
    }

    private function assertRejected(int $mysqlError, callable $write): void
    {
        try {
            $write();
            $this->fail("MySQL should have rejected the write with error {$mysqlError}.");
        } catch (QueryException $exception) {
            $this->assertSame($mysqlError, $exception->errorInfo[1]);
        }
    }
}
