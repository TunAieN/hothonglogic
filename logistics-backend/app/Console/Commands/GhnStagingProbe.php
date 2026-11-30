<?php

namespace App\Console\Commands;

use App\Services\Shipping\GhnClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnStagingProbe extends Command
{
    protected $signature = 'ghn:staging-probe
        {--shop= : Mã Shop Staging}
        {--district= : Mã quận huyện lấy hàng}
        {--ward= : Mã phường xã lấy hàng}
        {--order= : Mã vận đơn Staging để tra cứu}
        {--fee : Tra phí của vận đơn đã tra cứu}
        {--quote= : Đường dẫn JSON dữ liệu báo giá thử}
        {--create= : Đường dẫn JSON dữ liệu tạo vận đơn thử}
        {--confirm-test-data : Xác nhận dữ liệu thử không thuộc đơn thật}';

    protected $description = 'GHN STAGING — KHÔNG PHẢI ĐƠN GIAO THỰC TẾ';

    public function handle(GhnClient $client): int
    {
        $this->line($this->description);
        $config = config('services.ghn');
        $token = trim((string) $config['staging_probe_token']);
        $shop = filter_var($this->option('shop'), FILTER_VALIDATE_INT);
        $district = filter_var($this->option('district'), FILTER_VALIDATE_INT);
        $ward = (string) $this->option('ward');
        if ($token === '' || $shop < 1 || $district < 1 || ! preg_match('/^[A-Za-z0-9-]{1,24}$/D', $ward)) {
            $this->error('Cần GHN_STAGING_TOKEN mới và tham số --shop, --district, --ward hợp lệ.');

            return self::FAILURE;
        }
        if (($this->option('create') && ($this->option('order') || $this->option('quote')))
            || ($this->option('fee') && ! $this->option('order'))) {
            $this->error('Dùng --fee cùng --order. Tách yêu cầu tạo đơn khỏi tra cứu hoặc báo giá.');

            return self::FAILURE;
        }
        config(['services.ghn' => array_replace($config, [
            'mode' => 'test', 'test_base_url' => GhnClient::STAGING_URL,
            'token' => $token, 'shop_id' => $shop, 'from_district_id' => $district, 'from_ward_code' => $ward,
            'staging_credentials_confirmed' => true,
        ])]);
        try {
            $client->verifyStagingShop();
            $this->info("shop/all: Shop {$shop} hoạt động, khớp mã địa chỉ lấy hàng.");
            if ($order = $this->option('order')) {
                if (! preg_match('/^[A-Za-z0-9-]{1,50}$/D', $order)) {
                    throw new HttpException(422, 'Mã vận đơn Staging không hợp lệ.');
                }
                $detail = $client->stagingOrder($order);
                $this->assertOrder($detail, $shop, $order);
                $this->printDetail($detail);
                if ($this->option('fee')) {
                    $this->line('shipping-order/soc: '.number_format($client->stagingOrderFee($order), 0, ',', '.').' đ');
                }
            }
            if ($path = $this->option('quote')) {
                $input = $this->readFixture($path, $this->routeRules());
                $quote = $client->calculateFee($input + ['from_district_id' => $district, 'from_ward_code' => $ward]);
                $total = filter_var($quote['total'] ?? null, FILTER_VALIDATE_INT);
                if ($total === false || $total < 0) {
                    throw new HttpException(502, 'GHN Staging không trả về cước hợp lệ.');
                }
                $this->line('shipping-order/fee: '.number_format($total, 0, ',', '.').' đ');
            }
            if ($path = $this->option('create')) {
                $this->create($client, $path, $shop);
            }

            return self::SUCCESS;
        } catch (HttpException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } finally {
            config(['services.ghn' => $config]);
        }
    }

    private function create(GhnClient $client, string $path, int $shop): void
    {
        if (! $this->option('confirm-test-data') || config('services.ghn.staging_probe_create_enabled') !== true) {
            throw new HttpException(403, 'Cần bật GHN_STAGING_SANDBOX_CREATE_ENABLED và xác nhận --confirm-test-data.');
        }
        $data = $this->readFixture($path, $this->routeRules() + [
            'client_order_code' => ['required', 'regex:/^VT-STG-PROBE-[A-Z0-9-]{8,30}$/D'],
            'to_name' => 'required|string|max:100', 'to_phone' => ['required', 'regex:/^[0-9]{9,12}$/D'],
            'to_address' => 'required|string|max:250',
            'to_ward_name' => 'required|string|max:100', 'to_district_name' => 'required|string|max:100',
            'to_province_name' => 'required|string|max:100',
        ]);
        // Only the fixture reference is kept locally. No address, token, payment, order or shipment is recorded.
        $reference = $data['client_order_code'];
        $dir = storage_path('app/ghn-staging-probe');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new HttpException(503, 'Không tạo được thư mục kiểm soát yêu cầu thử.');
        }
        $marker = @fopen($dir.DIRECTORY_SEPARATOR.hash('sha256', $shop.'|'.$reference).'.attempt', 'x');
        if ($marker !== false) {
            fclose($marker);
        }
        try {
            $detail = $client->stagingOrder($reference, byClientCode: true);
        } catch (HttpException $failure) {
            if ($failure->getStatusCode() !== 404 || $marker === false) {
                throw $marker === false
                    ? new HttpException(409, 'Mã thử đã có lần gửi hoặc không khóa được. Chỉ tra cứu, không gửi lại lệnh tạo.')
                    : $failure;
            }
            $created = $client->createStandaloneStagingOrder($data + [
                'cod_amount' => 0, 'payment_type_id' => 1, 'insurance_value' => 0,
                'content' => 'GHN STAGING TEST', 'required_note' => 'KHONGCHOXEMHANG',
            ]);
            $code = (string) ($created['order_code'] ?? '');
            if (! preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code)) {
                throw new HttpException(502, 'GHN chưa trả mã hợp lệ. Tra cứu theo mã yêu cầu thử trước khi xử lý.');
            }
            $detail = $client->stagingOrder($code);
            $this->assertOrder($detail, $shop, $code);
        }
        $this->assertOrder($detail, $shop, reference: $reference);
        if (filter_var($detail['cod_amount'] ?? null, FILTER_VALIDATE_INT) !== 0
            || filter_var($detail['payment_type_id'] ?? null, FILTER_VALIDATE_INT) !== 1) {
            throw new HttpException(409, 'Vận đơn thử không khớp điều kiện không COD và Shop chịu phí.');
        }
        $this->printDetail($detail);
    }

    private function assertOrder(array $detail, int $shop, ?string $order = null, ?string $reference = null): void
    {
        if ((int) ($detail['shop_id'] ?? 0) !== $shop
            || ! preg_match('/^[A-Za-z0-9-]{1,50}$/D', (string) ($detail['order_code'] ?? ''))
            || ($order !== null && ($detail['order_code'] ?? null) !== $order)
            || ($reference !== null && ($detail['client_order_code'] ?? null) !== $reference)) {
            throw new HttpException(409, 'Vận đơn GHN Staging không khớp Shop hoặc mã yêu cầu.');
        }
    }

    private function printDetail(array $detail): void
    {
        $fields = ['shop_id', 'order_code', 'client_order_code', 'status', 'cod_amount', 'payment_type_id',
            'is_cod_collected', 'is_cod_transferred', 'weight', 'calculate_weight'];
        $this->line(json_encode(array_intersect_key($detail, array_flip($fields)), JSON_THROW_ON_ERROR));
    }

    private function routeRules(): array
    {
        return [
            'to_district_id' => 'required|integer|min:1', 'to_ward_code' => 'required|string|max:24',
            'weight' => 'required|integer|min:1|max:19999',
            'length' => 'required|integer|min:1|max:100', 'width' => 'required|integer|min:1|max:100',
            'height' => 'required|integer|min:1|max:100', 'service_type_id' => 'required|integer|in:2',
        ];
    }

    private function readFixture(string $path, array $rules): array
    {
        $raw = is_file($path) ? @file_get_contents($path, length: 16384) : false;
        $input = $raw === false ? null : json_decode($raw, true);
        $validator = Validator::make(is_array($input) ? $input : [], $rules);
        if ($validator->fails()) {
            throw new HttpException(422, 'Dữ liệu thử thiếu hoặc không hợp lệ: '.implode(', ', array_keys($validator->failed())));
        }

        $data = $validator->validated();
        foreach (['to_district_id', 'weight', 'length', 'width', 'height', 'service_type_id'] as $field) {
            $data[$field] = (int) $data[$field];
        }

        return $data;
    }
}
