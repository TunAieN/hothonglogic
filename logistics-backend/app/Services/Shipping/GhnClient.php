<?php

namespace App\Services\Shipping;

use App\Services\Auth\PermissionService;
use App\Services\Payments\VipCodPolicy;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GhnClient
{
    private ?array $quoteOrigin = null;

    public function forQuoteOrigin(array $origin): self
    {
        $copy=clone $this;
        $copy->quoteOrigin=$origin;
        return $copy;
    }

    public function newProvinces(): array
    {
        return $this->newMasterData('/v3/master-data/province/all');
    }

    public function newWards(int $provinceId): array
    {
        return $this->newMasterData('/v3/master-data/ward/all-by-province-id', ['province_id'=>$provinceId]);
    }

    private function newMasterData(string $path, array $query=[]): array
    {
        $rows=[];
        for($offset=0;$offset<2000;$offset+=200) {
            $page=$this->request('get',$path,$query+['offset'=>$offset,'limit'=>200]);
            abort_unless(array_is_list($page),502,'GHN trả danh mục địa chỉ mới không hợp lệ.');
            foreach($page as $row) {
                abort_unless(is_array($row) && is_numeric($row['_id']??null) && is_string($row['name']??null),502,'GHN trả danh mục địa chỉ mới không hợp lệ.');
                if((int)($row['status']??0)===1)$rows[]=['id'=>(int)$row['_id'],'name'=>$row['name'],'parent_id'=>(int)($row['parent_id']??0)];
            }
            if(count($page)<200)return $rows;
        }
        throw new HttpException(502,'Danh mục GHN vượt giới hạn phân trang.');
    }
    public const STAGING_URL = 'https://dev-online-gateway.ghn.vn/shiip/public-api';

    public const MAX_COD_VND = 50_000_000;

    public function provinces(): array
    {
        return $this->masterData('province', [], ['ProvinceID', 'ProvinceName']);
    }

    public function districts(int $provinceId): array
    {
        return $this->masterData('district', ['province_id' => $provinceId], ['DistrictID', 'ProvinceID', 'DistrictName']);
    }

    public function wards(int $districtId): array
    {
        return $this->masterData('ward', ['district_id' => $districtId], ['WardCode', 'DistrictID', 'WardName']);
    }

    private function masterData(string $endpoint, array $query, array $fields): array
    {
        $rows = $this->request('get', '/master-data/'.$endpoint, $query);
        if (! array_is_list($rows) || ($endpoint === 'province' && $rows === [])) {
            throw new HttpException(502, 'GHN trả danh mục địa chỉ không hợp lệ.');
        }
        foreach ($rows as $row) {
            foreach ($fields as $field) {
                if (! is_array($row) || (! is_string($row[$field] ?? null) && ! is_int($row[$field] ?? null))) {
                    throw new HttpException(502, 'GHN trả danh mục địa chỉ không hợp lệ.');
                }
            }
        }

        return $rows;
    }

    public function availableServices(int $toDistrictId, ?int $fromDistrictId = null): array
    {
        return $this->request('post', '/v2/shipping-order/available-services', [
            'shop_id' => $this->integerConfig('shop_id'),
            'from_district' => $fromDistrictId ?: $this->integerConfig('from_district_id'),
            'to_district' => $toDistrictId,
        ]);
    }

    public function calculateFee(array $payload): array
    {
        $fee=$this->request('post', '/v2/shipping-order/fee', $payload);
        abort_unless(isset($fee['total']) && is_numeric($fee['total']) && is_finite((float)$fee['total']) && (float)$fee['total']>=0,502,'GHN chưa trả tổng phí hợp lệ.');
        return $fee;
    }

    public function quoteShops(): array
    {
        return $this->request('get', '/v2/shop/all', includeShop: false)['shops'] ?? [];
    }

    public function calculateLeadtime(array $payload): array
    {
        return $this->request('post', '/v2/shipping-order/leadtime', $payload);
    }

    public function createOrder(array $payload): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        $mode = strtolower(trim((string) config('services.ghn.mode', 'preview')));
        if ($mode === 'preview') {
            throw new HttpException(403, 'GHN production order creation is disabled in '.$mode.' mode.');
        }
        GhnStagingEnvironment::authorize();

        return $this->request('post', '/v2/shipping-order/create', $payload);
    }

    public function verifyStagingShop(): array
    {
        GhnStagingEnvironment::authorize(requireCreate: false);
        $shopId = $this->integerConfig('shop_id');
        $shops = $this->request('get', '/v2/shop/all', includeShop: false)['shops'] ?? null;
        if (! is_array($shops)) {
            throw new HttpException(502, 'GHN Staging không trả về danh sách cửa hàng hợp lệ.');
        }
        $shop = collect($shops)->first(fn ($row) => is_array($row) && (int) ($row['_id'] ?? 0) === $shopId);
        if (! $shop || (int) ($shop['status'] ?? 0) !== 1) {
            throw new HttpException(422, 'Shop cấu hình không hoạt động hoặc không thuộc Token GHN Staging.');
        }
        if ((int) ($shop['district_id'] ?? 0) !== $this->integerConfig('from_district_id')
            || (string) ($shop['ward_code'] ?? '') !== trim((string) config('services.ghn.from_ward_code'))
            || trim((string) ($shop['ward_code'] ?? '')) === ''
            || trim((string) ($shop['address'] ?? '')) === '' || trim((string) ($shop['phone'] ?? '')) === '') {
            throw new HttpException(422, 'Địa chỉ lấy hàng của Shop GHN Staging thiếu dữ liệu hoặc không khớp cấu hình.');
        }

        return $shop;
    }

    public function createStandaloneStagingOrder(array $payload, bool $allowTestCod = false, bool $pilot = false, bool $taskLabel = false): array
    {
        GhnStagingEnvironment::authorize(requireCreate: false);
        if (! app()->runningInConsole()) {
            app(PermissionService::class)->authorize(Auth::guard('api')->user(), 'ghn_staging.simulate');
        }
        $cod = $payload['cod_amount'] ?? null;
        $limitKey = $pilot ? 'services.ghn.pilot_cod_limit_vnd' : 'services.ghn.staging_probe_cod_limit';
        $limit = $allowTestCod ? max(0, min(self::MAX_COD_VND, (int) config($taskLabel
            ? 'payment_collection.vip_cod_staging_limit_vnd' : $limitKey))) : 0;
        if (config('services.ghn.staging_probe_create_enabled') !== true
            || ($taskLabel && config('services.ghn.staging_task_label_enabled') !== true)
            || ! preg_match('/^VT-STG-PROBE-[A-Z0-9-]{8,30}$/D', (string) ($payload['client_order_code'] ?? ''))
            || ! is_int($cod) || $cod < 0 || $cod > $limit
            || ! in_array($payload['payment_type_id'] ?? null, [1, 2], true)) {
            throw new HttpException(403, 'Số COD hoặc bên chịu cước không phù hợp cấu hình Staging.');
        }

        return $this->request('post', '/v2/shipping-order/create', $payload);
    }

    public function stagingOrder(string $code, bool $byClientCode = false): array
    {
        GhnStagingEnvironment::authorize(requireCreate: false);

        return $byClientCode
            ? $this->request('get', '/v2/shipping-order/detail-by-client-code', ['client_order_code' => $code])
            : $this->request('get', '/v2/shipping-order/detail', ['order_code' => $code]);
    }

    public static function indicatesPartialReturn(array $data): bool
    {
        return filter_var($data['IsPartialReturn'] ?? $data['is_partial_return'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || trim((string) ($data['PartialReturnCode'] ?? $data['partial_return_code'] ?? '')) !== ''
            || in_array($data['Status'] ?? $data['status'] ?? null, ['delivery_part', 'delivery_partial', 'partial_return', 'partially_delivered'], true);
    }

    public static function matchesStoredClientReference(array $detail, string $expected): bool
    {
        $reference = $detail['client_order_code'] ?? '';

        return $expected !== '' && ($reference === $expected || (($detail['status'] ?? null) === 'cancel' && $reference === ''));
    }

    public function createTaskStagingOrder(array $payload): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        GhnStagingEnvironment::authorize(requireCreate: false);
        abort_unless(config('services.ghn.staging_task_label_enabled') === true
            && preg_match('/^VT-STG-TASK-[A-F0-9]{24}$/D', (string) ($payload['client_order_code'] ?? '')),
            403, 'Cổng tạo vận đơn GHN Staging của nhiệm vụ chưa được phép.');
        $cod = $payload['cod_amount'] ?? null;
        abort_unless(is_int($cod) && $cod >= 0 && $cod <= app(VipCodPolicy::class)->carrierLimit(),
            422, 'COD vượt trần cấu hình của GHN Staging hoặc không hợp lệ.');

        return $this->request('post', '/v2/shipping-order/create', $payload);
    }

    public function cancelTaskStagingOrder(string $code): void
    {
        GhnStagingEnvironment::authorize(requireCreate: false);
        abort_unless(preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code), 422, 'Mã GHN không hợp lệ.');
        $result = $this->request('post', '/v2/switch-status/cancel', ['order_codes' => [$code]]);
        abort_unless(($result[0]['order_code'] ?? null) === $code && ($result[0]['result'] ?? false) === true,
            409, 'GHN chưa xác nhận hủy vận đơn.');
    }

    public function confirmTaskStagingCancellation(string $code, callable $lookup, ?callable $beforeCancel = null): array
    {
        $detail = $lookup();
        abort_if(self::indicatesPartialReturn($detail), 409, 'GHN báo hoàn một phần. Cần đối soát từng kiện.');
        if (($detail['status'] ?? null) === 'cancel') {
            return $detail;
        }
        abort_unless(in_array($detail['status'] ?? null, ['ready_to_pick', 'picking'], true), 409,
            'GHN không còn ở trạng thái hủy trước bàn giao. Kiểm tra luồng giao hoặc hoàn hàng.');
        $failure = null;
        if ($beforeCancel !== null) {
            $beforeCancel();
        }
        try {
            $this->cancelTaskStagingOrder($code);
        } catch (HttpException $error) {
            $failure = $error;
        }
        // GHN may have executed the cancellation before the response was lost.
        $detail = $lookup();
        if (($detail['status'] ?? null) !== 'cancel' || self::indicatesPartialReturn($detail)) {
            throw new HttpException($failure?->getStatusCode() ?? 409,
                'GHN chưa xác nhận đã hủy. Kiểm tra lại vận đơn và thử lại thao tác hủy.', $failure);
        }

        return $detail;
    }

    public function stagingOrderFee(string $code): int
    {
        return $this->stagingOrderFeeDetails($code)['total'];
    }

    public function stagingPrintUrl(string $code): string
    {
        GhnStagingEnvironment::authorize(requireCreate: false);
        abort_unless(preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code), 422, 'Mã GHN không hợp lệ.');
        $token = (string) ($this->request('post', '/v2/a5/gen-token', ['order_codes' => [$code]])['token'] ?? '');
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $token), 502, 'GHN chưa cấp mã in vận đơn.');

        return 'https://dev-online-gateway.ghn.vn/a5/public-api/printA5?token='.rawurlencode($token);
    }

    public function stagingOrderFeeDetails(string $code): array
    {
        GhnStagingEnvironment::authorize(requireCreate: false);
        $data = $this->request('get', '/v2/shipping-order/soc', ['order_code' => $code]);
        if (($data['order_code'] ?? '') !== $code || ! is_array($data['detail'] ?? null)) {
            throw new HttpException(502, 'Cước tra cứu không khớp vận đơn GHN Staging.');
        }
        $detail = $data['detail'];
        if (! array_key_exists('total', $detail)) {
            $components = ['main_service', 'insurance', 'cod_fee', 'station_do', 'station_pu', 'return', 'r2s',
                'return_again', 'coupon', 'document_return', 'double_check', 'double_check_deliver',
                'pick_remote_areas_fee', 'deliver_remote_areas_fee', 'pick_remote_areas_fee_return',
                'deliver_remote_areas_fee_return', 'cod_failed_fee', 'change_to_address_fee', 'change_return_address_fee'];
            $total = 0;
            if (! array_key_exists('main_service', $detail)) {
                throw new HttpException(502, 'GHN Staging chưa trả thành phần cước SOC hợp lệ.');
            }
            foreach ($detail as $name => $value) {
                $amount = filter_var($value, FILTER_VALIDATE_INT);
                if (! in_array($name, $components, true) || $amount === false || ($amount < 0 && $name !== 'coupon')) {
                    throw new HttpException(502, 'GHN Staging trả thành phần cước SOC chưa được hỗ trợ.');
                }
                $total += $amount;
            }
            if ($total < 0) {
                throw new HttpException(502, 'Tổng các thành phần cước SOC không hợp lệ.');
            }

            return ['total' => $total, 'basis' => 'components'];
        }
        $total = filter_var($detail['total'], FILTER_VALIDATE_INT);
        if ($total === false || $total < 0) {
            throw new HttpException(502, 'GHN Staging chưa trả tổng cước SOC hợp lệ.');
        }

        return ['total' => $total, 'basis' => 'reported_total'];
    }

    private function request(string $method, string $path, array $payload = [], bool $includeShop = true): array
    {
        if($this->quoteOrigin!==null)abort_unless(in_array($path,['/v3/master-data/province/all','/v3/master-data/ward/all-by-province-id','/master-data/province','/master-data/district','/master-data/ward','/v2/shop/all','/v2/shipping-order/available-services','/v2/shipping-order/fee'],true),403,'Client báo giá chỉ cho phép danh mục và tính phí.');
        $test = config('services.ghn.mode') === 'test';
        try {
            $response = $this->http($includeShop)->{$method}($path, $payload);
        } catch (ConnectionException $exception) {
            if ($test) {
                throw new HttpException(504, 'Không thể kết nối GHN Staging.');
            }
            throw new HttpException(504, 'Không thể kết nối GHN. Vui lòng thử lại.', $exception);
        }

        if ($test && ($response->failed() || (int) $response->json('code') !== 200)) {
            $status = $response->status();
            $carrierCode = $response->json('code_message');
            if ($path === '/v2/shipping-order/create' && $carrierCode === 'SERVER_ERR_COMMON'
                && str_starts_with((string) ($payload['client_order_code'] ?? ''), 'VT-STG-TASK-')) {
                Log::warning('GHN Staging create result unconfirmed', ['endpoint' => $path, 'http_status' => $status, 'carrier_code' => $carrierCode]);
                throw new HttpException(502, 'GHN Staging chưa xác nhận kết quả tạo vận đơn (SERVER_ERR_COMMON).');
            }
            if ($path === '/v2/shipping-order/create' && $carrierCode === 'COD_IS_OVER_LIMIT') {
                throw new HttpException(422, 'GHN Staging từ chối khoản thu hộ vì vượt hạn mức của hãng (COD_IS_OVER_LIMIT).');
            }
            $message = $response->json('message');
            if (str_contains($path, '/detail') && in_array($status, [400, 404], true)
                && ($response->json('code_message') === 'ORDER_NOT_FOUND'
                    || in_array($message, ['Đơn hàng không tồn tại', 'Order not found'], true)
                    || ($path === '/v2/shipping-order/detail-by-client-code' && (int) $response->json('code') === 400
                        && is_string($message)
                        && preg_match('/\ALỗi gọi API: [^\r\n]{1,80} - Đơn hàng không tồn tại\z/u', $message)))) {
                throw new HttpException(404, 'GHN Staging chưa tìm thấy vận đơn.');
            }
            if (in_array($status, [401, 403], true)) {
                throw new HttpException(403, 'GHN Staging từ chối Token hoặc quyền của cửa hàng.');
            }
            if (in_array($status, [400, 422], true) || ($response->successful() && (int) $response->json('code') === 400)) {
                $suffix = $path === '/v2/shipping-order/create' && is_string($carrierCode) && preg_match('/^[A-Z][A-Z_]{2,63}$/D', $carrierCode)
                    ? ' ('.$carrierCode.')' : '';
                throw new HttpException(422, 'GHN Staging từ chối dữ liệu hoặc không tìm thấy vận đơn'.$suffix.'.');
            }
            throw new HttpException(502, 'GHN Staging trả phản hồi không hợp lệ hoặc tạm thời không khả dụng.');
        }

        if (! $response->successful()) {
            $message = $response->json('message') ?: $response->json('code_message_value') ?: 'GHN đang tạm thời không phản hồi.';
            throw new HttpException(502, 'GHN: '.$message);
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new HttpException(502, 'GHN trả về dữ liệu không hợp lệ.');
        }

        if ((int) ($body['code'] ?? 0) !== 200) {
            $message = $body['message'] ?? $body['code_message_value'] ?? 'Yêu cầu GHN không thành công.';
            throw new HttpException(422, 'GHN: '.$message);
        }

        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    private function http(bool $includeShop): PendingRequest
    {
        $mode = strtolower(trim((string) config('services.ghn.mode', 'preview')));
        if (! in_array($mode, ['preview', 'test', 'production'], true)) {
            throw new HttpException(503, 'GHN_MODE không hợp lệ. Chỉ hỗ trợ preview, test hoặc production.');
        }
        $baseUrl = rtrim((string) config($mode === 'test' ? 'services.ghn.test_base_url' : 'services.ghn.base_url'), '/');
        $token = trim((string) config('services.ghn.token'));
        $shopId = trim((string) ($this->quoteOrigin['shop_id']??config('services.ghn.shop_id')));

        if ($mode === 'test' && $baseUrl !== self::STAGING_URL) {
            throw new HttpException(503, 'GHN_MODE=test chỉ cho phép địa chỉ GHN Staging chính thức.');
        }
        if ($mode === 'test') {
            GhnStagingEnvironment::authorize(requireCreate: false);
        }
        if ($baseUrl === '' || $token === '' || ($includeShop && $shopId === '')) {
            throw new HttpException(503, 'GHN chưa được cấu hình đầy đủ trên máy chủ.');
        }

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->withHeaders(['Token' => $token] + ($includeShop ? ['ShopId' => $shopId] : []))
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(15);
    }

    private function integerConfig(string $key): int
    {
        $value = filter_var($this->quoteOrigin[$key]??config('services.ghn.'.$key), FILTER_VALIDATE_INT);
        if ($value === false || $value <= 0) {
            throw new HttpException(503, 'GHN chưa được cấu hình đầy đủ trên máy chủ.');
        }

        return $value;
    }
}
