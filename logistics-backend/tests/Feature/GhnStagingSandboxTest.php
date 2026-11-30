<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Shipping\GhnClient;
use App\Services\Shipping\GhnStagingSandbox;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class GhnStagingSandboxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ghn.staging_probe_token' => 'sandbox-only-test-token', 'services.ghn.mode' => 'preview',
            'services.ghn.staging_probe_district_id' => 1617, 'services.ghn.staging_probe_ward_code' => '290101']);
        Http::preventStrayRequests();
    }

    public function test_graphql_rejects_unauthenticated_requests_and_missing_create_input(): void
    {
        Http::fake();
        $this->postJson('/graphql', ['query' => 'mutation { verifyGhnSandbox { shop_id } }'])
            ->assertJsonStructure(['errors' => [['message']]])
            ->assertJsonPath('data', null);
        $this->postJson('/graphql', ['query' => 'mutation { createGhnSandbox(confirm_test_data: true) { order_code } }'])
            ->assertJsonStructure(['errors' => [['message']]]);
        Http::assertNothingSent();
    }

    public function test_verified_lookup_and_quote_use_fixed_staging_profile_without_database_queries(): void
    {
        Event::fake([QueryExecuted::class]);
        Http::fake(fn (Request $request) => $this->respond($request, 'LYV4FV', 'EXTERNAL-EXAMPLE', 120000));
        $service = app(GhnStagingSandbox::class);
        $this->assertSame(['shop_id' => 242498, 'pickup_address' => 'Fixture'], $service->verify());
        $lookup = $service->lookup('LYV4FV');
        $this->assertSame(120000, $lookup['cod_vnd']);
        $this->assertSame('ready_to_pick', $lookup['carrier_status']);
        $this->assertNull($lookup['create_fee_vnd']);
        $this->assertSame(77000, $lookup['soc_fee_vnd']);
        $this->assertSame('components', $lookup['soc_fee_basis']);
        $this->assertSame(20900, $service->quote($this->dimensions())['quoted_fee_vnd']);
        $this->assertSame('preview', config('services.ghn.mode'));
        Event::assertNotDispatched(QueryExecuted::class);
    }

    public function test_fixture_is_required_and_create_persists_only_verified_sandbox_result(): void
    {
        Event::fake([QueryExecuted::class]);
        $service = app(GhnStagingSandbox::class);
        $fixture = tempnam(sys_get_temp_dir(), 'ghn-sandbox-');
        $ref = 'VT-STG-PROBE-ADMIN-'.strtoupper(bin2hex(random_bytes(5)));
        $file = storage_path('app/ghn-staging-probe/'.hash('sha256', '242498|'.$ref));
        $sent = 0;
        try {
            Http::fake(function (Request $request) use ($ref, &$sent) {
                $path = basename(parse_url($request->url(), PHP_URL_PATH));
                if ($path === 'create') {
                    $this->assertSame(0, $request['cod_amount']);
                    $this->assertSame(1, $request['payment_type_id']);
                    $this->assertSame($ref, $request['client_order_code']);
                    $sent++;

                    return Http::response(['code' => 200, 'data' => ['order_code' => 'STGADMIN1', 'total_fee' => 72000]]);
                }
                if ($path === 'detail-by-client-code' && $sent === 0) {
                    return Http::response(['code' => 400, 'message' => 'Đơn hàng không tồn tại'], 400);
                }

                return $this->respond($request, 'STGADMIN1', $ref, 0);
            });
            config(['services.ghn.staging_probe_create_enabled' => true, 'services.ghn.staging_probe_fixture' => $fixture]);
            $this->assertFalse($service->status()['create_available']);
            file_put_contents($fixture, json_encode($this->dimensions() + [
                'client_order_code' => $ref, 'to_name' => 'Fixture Recipient', 'to_phone' => '0900000000',
                'to_address' => 'Fixture Address', 'to_district_name' => 'Quận', 'to_ward_name' => 'Phường',
                'to_province_name' => 'Tỉnh', 'cod_amount' => 120000, 'payment_type_id' => 2,
            ], JSON_THROW_ON_ERROR));
            try {
                $service->create(false);
                $this->fail('Expected explicit confirmation');
            } catch (HttpException $failure) {
                $this->assertSame(403, $failure->getStatusCode());
            }
            $first = $service->create(true);
            $second = $service->create(true);
            $this->assertSame(1, $sent);
            $this->assertSame($first, $second);
            $this->assertSame(72000, $first['create_fee_vnd']);
            $this->assertSame(77000, $first['soc_fee_vnd']);
            $this->assertSame('STGADMIN1', $service->status()['recorded_order_code']);
            $this->assertSame(72000, $service->lookup('STGADMIN1')['create_fee_vnd']);
            $this->assertStringNotContainsString('Fixture Address', file_get_contents($file));
            Event::assertNotDispatched(QueryExecuted::class);
        } finally {
            foreach ([$file, $file.'.attempt', $fixture] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    private function dimensions(): array
    {
        return ['to_district_id' => 1617, 'to_ward_code' => '290101', 'weight' => 800,
            'length' => 20, 'width' => 15, 'height' => 10, 'service_type_id' => 2];
    }

    public function test_form_limits_cod_and_replays_only_the_same_approved_request(): void
    {
        $service = app(GhnStagingSandbox::class);
        $fixture = tempnam(sys_get_temp_dir(), 'ghn-sandbox-');
        $ref = 'VT-STG-PROBE-ADMIN-'.strtoupper(bin2hex(random_bytes(5)));
        $key = (string) Str::uuid();
        $generated = 'VT-STG-PROBE-'.strtoupper(substr(hash('sha256', $ref.'|'.$key), 0, 24));
        $file = storage_path('app/ghn-staging-probe/'.hash('sha256', '242498|'.$generated));
        $latest = storage_path('app/ghn-staging-probe/'.hash('sha256', '242498|'.$ref).'.latest');
        $sent = 0;
        $recipient = ['to_name' => 'Fixture Recipient', 'to_phone' => '0900000000', 'to_address' => 'Fixture Address',
            'to_district_name' => 'Quận', 'to_ward_name' => 'Phường', 'to_province_name' => 'Tỉnh'];
        $base = $this->dimensions() + $recipient;
        try {
            file_put_contents($fixture, json_encode($base + ['client_order_code' => $ref], JSON_THROW_ON_ERROR));
            config(['services.ghn.staging_probe_create_enabled' => true, 'services.ghn.staging_probe_fixture' => $fixture,
                'services.ghn.staging_probe_cod_limit' => 120000]);
            Http::fake(function (Request $request) use ($generated, &$sent) {
                $path = basename(parse_url($request->url(), PHP_URL_PATH));
                if ($path === 'create') {
                    $this->assertStringStartsWith(GhnClient::STAGING_URL.'/', $request->url());
                    $this->assertSame(120000, $request['cod_amount']);
                    $this->assertSame($generated, $request['client_order_code']);
                    $sent++;

                    return Http::response(['code' => 200, 'data' => ['order_code' => 'SANDBOXCOD', 'total_fee' => 77000]]);
                }
                if ($path === 'detail-by-client-code' && $sent === 0) {
                    return Http::response(['code' => 400, 'message' => 'Đơn hàng không tồn tại'], 400);
                }

                return $this->respond($request, 'SANDBOXCOD', $generated, 120000);
            });
            $input = $base + ['request_key' => $key, 'content' => 'Fixture package', 'insurance_value' => 0, 'cod_amount' => 120000, 'payment_type_id' => 1];
            try {
                $service->validateCreate(array_replace($input, ['cod_amount' => 120001]));
                $this->fail('Expected COD validation.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('cod_amount', $error->errors());
            }
            try {
                $service->validateCreate(array_replace($input, ['to_address' => 'Unapproved address']));
                $this->fail('Expected recipient validation.');
            } catch (HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
            }
            $this->assertSame('SANDBOXCOD', $service->create(true, $input)['order_code']);
            $this->assertSame('SANDBOXCOD', $service->create(true, $input)['order_code']);
            $this->assertSame('SANDBOXCOD', $service->status()['recorded_order_code']);
            $this->assertSame(1, $sent);
            try {
                $service->create(true, array_replace($input, ['cod_amount' => 119999]));
                $this->fail('Expected idempotency conflict.');
            } catch (HttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        } finally {
            foreach ([$file, $file.'.attempt', $latest, $fixture] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public static function createOutcomes(): array
    {
        return [
            'success' => ['success', null],
            'timeout' => ['timeout', 'Không thể kết nối GHN Staging.'],
            'carrier rejection' => ['rejected', 'GHN Staging từ chối dữ liệu hoặc không tìm thấy vận đơn.'],
            'missing carrier code' => ['missing_code', 'GHN chưa trả mã hợp lệ. Tra cứu lại theo mã yêu cầu thử.'],
        ];
    }

    #[DataProvider('createOutcomes')]
    public function test_graphql_create_records_only_verified_orders(string $outcome, ?string $error): void
    {
        $storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ghn-sandbox-'.Str::uuid();
        $fixture = $storage.DIRECTORY_SEPARATOR.'fixture.json';
        $originalStorage = app()->storagePath();
        mkdir($storage, 0700);
        app()->useStoragePath($storage);
        $recordDir = storage_path('app/ghn-staging-probe');
        $ref = 'VT-STG-PROBE-GRAPHQL-TEST';
        $key = (string) Str::uuid();
        $generated = 'VT-STG-PROBE-'.strtoupper(substr(hash('sha256', $ref.'|'.$key), 0, 24));
        $input = $this->dimensions() + [
            'to_name' => 'Fixture Recipient', 'to_phone' => '0900000000', 'to_address' => 'Fixture Address',
            'to_district_name' => 'Quận', 'to_ward_name' => 'Phường', 'to_province_name' => 'Tỉnh',
            'request_key' => $key, 'content' => 'Fixture package', 'insurance_value' => 0, 'cod_amount' => 0, 'payment_type_id' => 1,
        ];
        $actor = new User(['status' => 'active']);
        $actor->id = 42;
        $role = new Role(['permissions' => []]);
        $actor->setRelation('role', $role);
        Sanctum::actingAs($actor, ['*'], 'api');
        Event::fake([QueryExecuted::class]);
        $posts = 0;
        try {
            file_put_contents($fixture, json_encode($input + ['client_order_code' => $ref], JSON_THROW_ON_ERROR));
            config(['services.ghn.staging_probe_create_enabled' => true, 'services.ghn.staging_probe_fixture' => $fixture,
                'services.ghn.staging_probe_cod_limit' => 0]);
            Http::fake(function (Request $request) use ($outcome, $generated, &$posts) {
                $path = basename(parse_url($request->url(), PHP_URL_PATH));
                if ($path === 'create') {
                    $posts++;
                    $this->assertStringStartsWith(GhnClient::STAGING_URL.'/', $request->url());
                    $this->assertSame(0, $request['cod_amount']);
                    $this->assertSame($generated, $request['client_order_code']);

                    return match ($outcome) {
                        'timeout' => throw new ConnectionException('Simulated timeout'),
                        'rejected' => Http::response(['code' => 400], 400),
                        'missing_code' => Http::response(['code' => 200, 'data' => ['total_fee' => 60500]]),
                        default => Http::response(['code' => 200, 'data' => ['order_code' => 'SANDBOXZERO', 'total_fee' => 60500]]),
                    };
                }
                if ($path === 'detail-by-client-code' && ($posts === 0 || $outcome !== 'success')) {
                    return Http::response(['code' => 400, 'message' => 'Đơn hàng không tồn tại'], 400);
                }

                return $this->respond($request, 'SANDBOXZERO', $generated, 0);
            });

            $mutation = 'mutation ($input: GhnSandboxCreateInput!, $confirm: Boolean!) {
                createGhnSandbox(confirm_test_data: $confirm, input: $input) { order_code create_fee_vnd }
            }';
            $create = fn (bool $confirm) => $this->postJson('/graphql', [
                'query' => $mutation, 'variables' => ['input' => $input, 'confirm' => $confirm],
            ]);
            $create(true)->assertJsonPath('errors.0.message', 'Bạn không có quyền thực hiện thao tác này.');
            $role->permissions = ['ghn_staging.simulate'];
            $create(false)->assertJsonStructure(['errors']);
            Http::assertNothingSent();

            if ($error === null) {
                $create(true)->assertJsonPath('data.createGhnSandbox.order_code', 'SANDBOXZERO')
                    ->assertJsonPath('data.createGhnSandbox.create_fee_vnd', 60500);
                $create(true)->assertJsonPath('data.createGhnSandbox.order_code', 'SANDBOXZERO');
            } else {
                $create(true)->assertJsonPath('errors.0.message', $error)->assertJsonPath('data', null);
                $create(true)->assertJsonPath('errors.0.message', 'Mã thử đã được sử dụng. Chỉ tra cứu kết quả, không gửi lại lệnh tạo.');
            }
            $this->assertSame($error === null ? 'SANDBOXZERO' : null, app(GhnStagingSandbox::class)->status()['recorded_order_code']);
            $this->assertSame(1, $posts);
            Event::assertNotDispatched(QueryExecuted::class);
        } finally {
            app()->useStoragePath($originalStorage);
            foreach (glob($recordDir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                unlink($path);
            }
            if (is_dir($recordDir)) {
                rmdir($recordDir);
                rmdir(dirname($recordDir));
            }
            unlink($fixture);
            rmdir($storage);
        }
    }

    private function respond(Request $request, string $code, string $ref, int $cod)
    {
        $this->assertStringStartsWith(GhnClient::STAGING_URL.'/', $request->url());
        $this->assertTrue($request->hasHeader('Token', 'sandbox-only-test-token'));
        $data = match (basename(parse_url($request->url(), PHP_URL_PATH))) {
            'all' => ['shops' => [['_id' => 242498, 'status' => 1, 'district_id' => 1617, 'ward_code' => '290101', 'address' => 'Fixture', 'phone' => '0900000000']]],
            'fee' => ['total' => 20900],
            'detail', 'detail-by-client-code' => ['order_code' => $code, 'shop_id' => 242498, 'client_order_code' => $ref,
                'status' => 'ready_to_pick', 'cod_amount' => $cod, 'payment_type_id' => 1, 'weight' => 800, 'calculate_weight' => 1500],
            'soc' => ['order_code' => $code, 'detail' => ['main_service' => 78000, 'coupon' => -1000]],
            default => throw new \RuntimeException('Unexpected endpoint'),
        };

        return Http::response(['code' => 200, 'data' => $data]);
    }
}
