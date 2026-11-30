<?php

namespace Tests\Feature;

use App\Services\Shipping\GhnClient;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GhnStagingProbeTest extends TestCase
{
    private const SHOP = 123456;

    private const OPTIONS = ['--shop' => self::SHOP, '--district' => 1617, '--ward' => '290101'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ghn.staging_probe_token' => 'new-test-credential', 'services.ghn.mode' => 'preview']);
        Http::preventStrayRequests();
    }

    public function test_reads_shop_and_order_from_staging_without_touching_database_or_runtime_configuration(): void
    {
        Event::fake([QueryExecuted::class]);
        Http::fake([
            GhnClient::STAGING_URL.'/v2/shop/all' => $this->shop(),
            GhnClient::STAGING_URL.'/v2/shipping-order/detail*' => $this->order(),
            GhnClient::STAGING_URL.'/v2/shipping-order/soc*' => Http::response(['code' => 200, 'data' => ['order_code' => 'STGTEST1', 'detail' => ['total' => 77000]]]),
        ]);
        $this->artisan('ghn:staging-probe', self::OPTIONS + ['--order' => 'STGTEST1', '--fee' => true])
            ->expectsOutputToContain('shop/all: Shop 123456')
            ->expectsOutputToContain('"calculate_weight":1500')->expectsOutputToContain('77.000 đ')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), '/detail?')
            && $request->hasHeader('ShopId', (string) self::SHOP) && $request->hasHeader('Token', 'new-test-credential'));
        Http::assertSentCount(3);
        Event::assertNotDispatched(QueryExecuted::class);
        $this->assertSame('preview', config('services.ghn.mode'));
    }

    public function test_missing_token_wrong_token_and_wrong_shop_are_rejected(): void
    {
        config(['services.ghn.staging_probe_token' => null]);
        Http::fake(fn (Request $request) => $request->hasHeader('Token', 'fixture-invalid-token')
            ? Http::response(['message' => 'fixture-invalid-token'], 401) : $this->shop());
        $this->artisan('ghn:staging-probe', self::OPTIONS)->assertFailed();
        Http::assertNothingSent();
        config(['services.ghn.staging_probe_token' => 'fixture-invalid-token']);
        $this->artisan('ghn:staging-probe', self::OPTIONS)->expectsOutputToContain('từ chối Token')->assertFailed();
        config(['services.ghn.staging_probe_token' => 'new-test-credential']);
        $this->artisan('ghn:staging-probe', array_replace(self::OPTIONS, ['--shop' => 555]))->expectsOutputToContain('không hoạt động hoặc không thuộc Token')->assertFailed();
    }

    public function test_standalone_create_requires_confirmation_and_never_posts_a_reference_twice(): void
    {
        Event::fake([QueryExecuted::class]);
        config(['services.ghn.staging_probe_create_enabled' => true]);
        $reference = 'VT-STG-PROBE-TEST-'.strtoupper(bin2hex(random_bytes(6)));
        $path = tempnam(sys_get_temp_dir(), 'ghn-test-');
        $marker = storage_path('app/ghn-staging-probe/'.hash('sha256', self::SHOP.'|'.$reference).'.attempt');
        $created = false;
        $posts = 0;
        try {
            file_put_contents($path, json_encode([
                'client_order_code' => $reference, 'to_name' => 'Test', 'to_phone' => '0900000000', 'to_address' => 'Fixture',
                'to_province_name' => 'Tỉnh', 'to_district_name' => 'Quận', 'to_ward_name' => 'Phường',
                'to_district_id' => 12, 'to_ward_code' => 'W12', 'service_type_id' => 2,
                'weight' => 800, 'length' => 10, 'width' => 10, 'height' => 10,
                'cod_amount' => 120000, 'payment_type_id' => 2,
            ], JSON_THROW_ON_ERROR));
            Http::fake(function (Request $request) use ($reference, &$created, &$posts) {
                $this->assertStringStartsWith(GhnClient::STAGING_URL.'/', $request->url());

                return match (basename(parse_url($request->url(), PHP_URL_PATH))) {
                    'all' => $this->shop(),
                    'fee' => Http::response(['code' => 200, 'data' => ['total' => 12345]]),
                    'detail-by-client-code' => $created ? $this->order($reference, 0) : Http::response(['code' => 400, 'message' => 'Đơn hàng không tồn tại'], 400),
                    'create' => (function () use ($request, &$created, &$posts) {
                        $this->assertSame(0, $request['cod_amount']);
                        $this->assertSame(1, $request['payment_type_id']);
                        $created = true;
                        $posts++;

                        return Http::response(['code' => 200, 'data' => ['order_code' => 'STGTEST1']]);
                    })(),
                    'detail' => $this->order($reference, 0),
                    default => throw new \RuntimeException('Unexpected Staging endpoint'),
                };
            });
            $this->artisan('ghn:staging-probe', self::OPTIONS + ['--quote' => $path])
                ->expectsOutputToContain('12.345 đ')->assertSuccessful();
            $this->artisan('ghn:staging-probe', self::OPTIONS + ['--create' => $path])->assertFailed();
            $this->assertSame(0, $posts);
            $options = self::OPTIONS + ['--create' => $path, '--confirm-test-data' => true];
            $this->artisan('ghn:staging-probe', $options)->assertSuccessful();
            $this->artisan('ghn:staging-probe', $options)->assertSuccessful();
            $this->assertSame(1, $posts);
            $this->assertFileExists($marker);
            Event::assertNotDispatched(QueryExecuted::class);
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function shop()
    {
        return Http::response(['code' => 200, 'data' => ['shops' => [[
            '_id' => self::SHOP, 'status' => 1, 'district_id' => 1617, 'ward_code' => '290101',
            'address' => 'Điểm lấy hàng thử', 'phone' => '0900000000',
        ]]]]);
    }

    private function order(string $reference = 'FIXTURE', int $cod = 120000)
    {
        return Http::response(['code' => 200, 'data' => [
            'order_code' => 'STGTEST1', 'shop_id' => self::SHOP, 'client_order_code' => $reference, 'status' => 'ready_to_pick',
            'weight' => 800, 'calculate_weight' => 1500, 'cod_amount' => $cod, 'payment_type_id' => 1,
            'is_cod_collected' => false, 'is_cod_transferred' => false,
        ]]);
    }
}
