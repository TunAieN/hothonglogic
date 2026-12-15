<?php

namespace Tests\Unit;

use App\GraphQL\Resolvers\GhnResolver;
use App\Services\Shipping\GhnClient;
use GraphQL\Error\UserError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GhnClientTest extends TestCase
{
    public function test_carrier_authentication_failure_is_safe_and_distinct_from_configuration_failure(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['services.ghn.mode'=>'test','services.ghn.test_base_url'=>GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed'=>true]);
        Http::fake(fn()=>Http::response(['code'=>401,'message'=>'private carrier response'],401));
        try { app(GhnResolver::class)->provinces();$this->fail('Unauthorized GHN response accepted'); }
        catch(UserError $error){
            $this->assertStringContainsString('GHN từ chối xác thực',$error->getMessage());
            $this->assertStringNotContainsString('private carrier response',$error->getMessage());
        }
        config(['services.ghn.token'=>'']);
        try { app(GhnResolver::class)->provinces();$this->fail('Missing token accepted'); }
        catch(UserError $error){$this->assertStringContainsString('Cấu hình kết nối GHN',$error->getMessage());}
        Http::assertSentCount(1);
    }

    public function test_local_environment_allows_lookup_but_not_order_creation_on_main_database(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['services.ghn.mode'=>'test','services.ghn.test_base_url'=>GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed'=>true,'services.ghn.staging_create_order_enabled'=>true]);
        Http::preventStrayRequests();
        Http::fake([GhnClient::STAGING_URL.'/master-data/province*'=>Http::response(['code'=>200,'data'=>[['ProvinceID'=>201,'ProvinceName'=>'QA']]])]);
        $this->assertCount(1, app(GhnClient::class)->provinces());
        // Lazy connection configuration only: isolated() rejects before opening PDO.
        config(['database.default'=>'mysql','database.connections.mysql.host'=>'127.0.0.1',
            'database.connections.mysql.port'=>3310,'database.connections.mysql.database'=>'logistics_system']);
        \Illuminate\Support\Facades\DB::purge('mysql');
        $this->assertFalse(\App\Services\Shipping\GhnStagingEnvironment::isolated());
        try {app(GhnClient::class)->createOrder([]);$this->fail('Main database authorized carrier creation');}
        catch(HttpException $error){$this->assertSame(403,$error->getStatusCode());}
        Http::assertSentCount(1);
    }

    public function test_task_staging_cap_and_carrier_error_are_independent(): void
    {
        config([
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_task_label_enabled' => true,
            'payment_collection.vip_cod_staging_limit_vnd' => GhnClient::MAX_COD_VND,
        ]);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['code' => 400, 'code_message' => 'COD_IS_OVER_LIMIT'], 400));
        $client = app(GhnClient::class);
        $payload = ['client_order_code' => 'VT-STG-TASK-'.str_repeat('A', 24)];
        try {
            $client->createTaskStagingOrder($payload + ['cod_amount' => GhnClient::MAX_COD_VND + 1]);
            $this->fail('Expected the local carrier limit.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
            Http::assertNothingSent();
        }
        try {
            $client->createTaskStagingOrder($payload + ['cod_amount' => GhnClient::MAX_COD_VND]);
            $this->fail('Expected the carrier to reject the request.');
        } catch (HttpException $error) {
            $this->assertStringContainsString('COD_IS_OVER_LIMIT', $error->getMessage());
            Http::assertSentCount(1);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.ghn.mode' => 'preview',
            'services.ghn.base_url' => 'https://ghn.example.test/api',
            'services.ghn.token' => 'backend-secret',
            'services.ghn.shop_id' => '12345',
        ]);
    }

    public function test_master_data_request_uses_backend_credentials(): void
    {
        Http::fake([
            'ghn.example.test/*' => Http::response([
                'code' => 200,
                'data' => [['ProvinceID' => 201, 'ProvinceName' => 'Hà Nội']],
            ]),
        ]);

        $data = (new GhnClient)->provinces();

        $this->assertSame(201, $data[0]['ProvinceID']);
        Http::assertSent(fn ($request) => $request->hasHeader('Token', 'backend-secret')
            && $request->hasHeader('ShopId', '12345'));
    }

    public function test_legacy_child_locations_use_get_query_parameters_on_staging(): void
    {
        config([
            'services.ghn.mode' => 'test',
            'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true,
        ]);
        app()->detectEnvironment(fn () => 'local');
        Http::fake([
            GhnClient::STAGING_URL.'/master-data/district?*' => Http::response(['code' => 200, 'data' => [
                ['DistrictID' => 1442, 'ProvinceID' => 202, 'DistrictName' => 'Quận 1'],
            ]]),
            GhnClient::STAGING_URL.'/master-data/ward?*' => Http::response(['code' => 200, 'data' => [
                ['WardCode' => '20101', 'DistrictID' => 1442, 'WardName' => 'Phường Bến Nghé'],
            ]]),
        ]);
        $resolver = app(GhnResolver::class);
        $this->assertSame(1442, $resolver->districts(null, ['province_id' => 202])[0]['district_id']);
        $this->assertSame('20101', $resolver->wards(null, ['district_id' => 1442])[0]['ward_code']);
        Http::assertSentCount(2);
        foreach (['district?province_id=202', 'ward?district_id=1442'] as $route) {
            Http::assertSent(fn ($request) => $request->method() === 'GET'
                && $request->url() === GhnClient::STAGING_URL.'/master-data/'.$route
                && $request->hasHeader('Token', 'backend-secret') && $request->hasHeader('ShopId', '12345'));
        }
    }

    public function test_unexpected_master_data_shape_is_a_safe_graphql_error(): void
    {
        Http::fake(['ghn.example.test/*' => Http::response(['code' => 200, 'data' => [['ProvinceName' => 'Thiếu mã']]])]);

        $this->expectException(UserError::class);
        $this->expectExceptionMessage('GHN chưa trả dữ liệu hợp lệ. Vui lòng thử lại.');
        app(GhnResolver::class)->provinces();
    }

    public function test_connection_timeout_becomes_a_retryable_gateway_error(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        try {
            (new GhnClient)->provinces();
            $this->fail('Expected an HttpException.');
        } catch (HttpException $exception) {
            $this->assertSame(504, $exception->getStatusCode());
            $this->assertSame('Không thể kết nối GHN. Vui lòng thử lại.', $exception->getMessage());
        }
    }

    public function test_non_200_ghn_code_is_not_swallowed(): void
    {
        Http::fake([
            'ghn.example.test/*' => Http::response(['code' => 400, 'message' => 'Ward không hợp lệ']),
        ]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('GHN: Ward không hợp lệ');

        (new GhnClient)->provinces();
    }

    public function test_preview_mode_prohibits_order_creation_without_an_http_request(): void
    {
        config([
            'business.writes_enabled' => true,
            'services.ghn.mode' => 'preview',
        ]);
        Http::fake();

        try {
            (new GhnClient)->createOrder(['to_name' => 'Không được gửi']);
            $this->fail('Expected preview mode to prohibit GHN order creation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertSame('GHN production order creation is disabled in preview mode.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }
}
