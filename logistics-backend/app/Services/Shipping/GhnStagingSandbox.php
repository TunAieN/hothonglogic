<?php

namespace App\Services\Shipping;

use App\Services\Payments\VipCodPolicy;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnStagingSandbox
{
    public function __construct(private readonly GhnClient $client) {}

    public function status(): array
    {
        $config = config('services.ghn');
        $configured = trim((string) $config['staging_probe_token']) !== '';
        $fixture = $configured && $config['staging_probe_create_enabled'] === true ? $this->fixture() : null;

        return [
            'configured' => $configured, 'shop_id' => $config['staging_probe_shop_id'],
            'create_available' => $fixture !== null, 'fixture_reference' => $fixture['client_order_code'] ?? null,
            'cod_limit_vnd' => $this->codLimit(),
            'recorded_order_code' => $fixture ? $this->recordedOrder($fixture, $config['staging_probe_shop_id']) : null,
            'business_dispatch_allowed' => GhnStagingEnvironment::enabled(),
        ];
    }

    public function verify(): array
    {
        return $this->staging(function () {
            $shop = $this->client->verifyStagingShop();

            return ['shop_id' => (int) $shop['_id'], 'pickup_address' => (string) $shop['address']];
        });
    }

    public function pilotFixture(): ?array
    {
        if (config('services.ghn.mode') !== 'test'
            || config('services.ghn.staging_probe_create_enabled') !== true
            || trim((string) config('services.ghn.staging_probe_token')) === '') {
            return null;
        }

        return $this->fixture();
    }

    public function lookup(string $code): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code), 422, 'Mã vận đơn Staging không hợp lệ.');

        return $this->staging(function () use ($code) {
            $remote = $this->client->stagingOrder($code);
            $reference = $remote['client_order_code'] ?? null;
            $saved = [];
            if (is_string($reference) && preg_match('/^VT-STG-PROBE-[A-Z0-9-]{8,30}$/D', $reference)) {
                $file = $this->recordPath(['client_order_code' => $reference], (int) config('services.ghn.shop_id'));
                $record = $this->readRecord($file);
                $saved = ($record['order_code'] ?? null) === $code ? $record : [];
            }
            // Lookup may display an existing external test, but only create() establishes a local record.
            $result = $this->detail($remote, code: $code, saved: $saved);
            if ($saved !== []) {
                $this->saveRecord($file, $result);
            }

            return $result;
        });
    }

    public function quote(array $input): array
    {
        $data = Validator::make($input, $this->dimensions())->validate();

        return $this->staging(function () use ($data) {
            $this->client->verifyStagingShop();
            $quote = $this->client->calculateFee($data + [
                'from_district_id' => config('services.ghn.from_district_id'),
                'from_ward_code' => config('services.ghn.from_ward_code'),
            ]);
            $fee = filter_var($quote['total'] ?? null, FILTER_VALIDATE_INT);
            abort_if($fee === false || $fee < 0, 502, 'GHN Staging chưa trả cước hợp lệ.');

            return ['quoted_fee_vnd' => $fee];
        });
    }

    public function validateCreate(array $input, bool $pilot = false, bool $taskLabel = false): array
    {
        abort_unless(config('services.ghn.staging_probe_create_enabled') === true && ($fixture = $this->fixture()),
            403, 'Chưa bật tạo thử hoặc chưa cấu hình người nhận thử.');
        $rules = $this->dimensions() + $this->recipientRules() + [
            'request_key' => 'required|uuid', 'content' => 'required|string|max:150',
            'insurance_value' => 'required|integer|min:0|max:5000000', 'cod_amount' => 'required|integer|min:0|max:'.$this->codLimit($pilot, $taskLabel),
            'payment_type_id' => 'required|integer|in:1,2',
        ];
        $data = Validator::make($input, $rules)->validate();
        foreach (array_keys($this->recipientRules()) as $key) {
            abort_if(trim((string) $data[$key]) !== trim((string) $fixture[$key]), 422, 'Thông tin người nhận không khớp bộ dữ liệu thử đã được phê duyệt.');
        }
        foreach (['to_district_id', 'to_ward_code'] as $key) {
            abort_if((string) $data[$key] !== (string) $fixture[$key], 422, 'Mã địa bàn không khớp người nhận thử đã được phê duyệt.');
        }

        return $data;
    }

    public function create(bool $confirmed, ?array $input = null, bool $pilot = false, bool $taskLabel = false): array
    {
        abort_unless($confirmed && config('services.ghn.staging_probe_create_enabled') === true, 403, 'Cần bật tạo thử và xác nhận dữ liệu thử.');
        $fixture = $this->fixture();
        abort_unless($fixture, 422, 'Chưa cấu hình bộ dữ liệu thử riêng trên máy chủ.');
        $payload = $fixture + ['cod_amount' => 0, 'payment_type_id' => 1, 'insurance_value' => 0, 'content' => 'GHN STAGING TEST'];
        if ($input !== null) {
            $validated = $this->validateCreate($input, $pilot, $taskLabel);
            $requestKey = $validated['request_key'];
            unset($validated['request_key']);
            $payload = $validated + [
                'client_order_code' => 'VT-STG-PROBE-'.strtoupper(substr(hash('sha256',
                    ($taskLabel ? 'TASK-LABEL|' : ($pilot ? 'COD-PILOT|' : '')).$fixture['client_order_code'].'|'.$requestKey), 0, 24)),
            ];
            foreach (['to_district_id', 'weight', 'length', 'width', 'height', 'service_type_id', 'cod_amount', 'payment_type_id', 'insurance_value'] as $key) {
                $payload[$key] = (int) $payload[$key];
            }
            $payload['content'] = '[STAGING] '.$payload['content'];
        }
        $payload['required_note'] = 'KHONGCHOXEMHANG';
        $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->staging(function () use ($payload, $fingerprint, $input, $fixture, $pilot, $taskLabel) {
            $shopId = (int) $this->client->verifyStagingShop()['_id'];
            $ref = $payload['client_order_code'];
            $file = $this->recordPath($payload, $shopId);
            $dir = dirname($file);
            abort_if(! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir), 503, 'Không mở được vùng lưu thử nghiệm.');
            $marker = @fopen($file.'.attempt', 'x');
            if ($marker !== false) {
                $written = fwrite($marker, $fingerprint);
                fclose($marker);
                abort_unless($written === strlen($fingerprint), 503, 'Không ghi được dấu yêu cầu thử.');
            } elseif ($input !== null) {
                abort_unless(@file_get_contents($file.'.attempt') === $fingerprint, 409, 'Yêu cầu thử đã được dùng với dữ liệu khác.');
            }
            $createFee = null;
            try {
                $remote = $this->client->stagingOrder($ref, byClientCode: true);
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 404 || $marker === false) {
                    throw $e->getStatusCode() === 404
                        ? new HttpException(409, 'Mã thử đã được sử dụng. Chỉ tra cứu kết quả, không gửi lại lệnh tạo.') : $e;
                }
                $created = $this->client->createStandaloneStagingOrder($payload, allowTestCod: $input !== null, pilot: $pilot, taskLabel: $taskLabel);
                $createFee = $created['total_fee'] ?? null;
                $code = (string) ($created['order_code'] ?? '');
                abort_unless(preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code), 502, 'GHN chưa trả mã hợp lệ. Tra cứu lại theo mã yêu cầu thử.');
                $this->saveRecord($file, ['created_order_code' => $code, 'create_fee_vnd' => $createFee, 'created_at' => now()->toISOString()]);
                $remote = $this->client->stagingOrder($code);
                abort_unless(($remote['order_code'] ?? null) === $code, 502, 'Mã tra cứu không khớp phản hồi tạo.');
            }
            abort_unless(($remote['client_order_code'] ?? null) === $ref
                && filter_var($remote['cod_amount'] ?? null, FILTER_VALIDATE_INT) === $payload['cod_amount']
                && filter_var($remote['payment_type_id'] ?? null, FILTER_VALIDATE_INT) === $payload['payment_type_id'], 409, 'GHN trả dữ liệu không khớp vận đơn thử.');
            $saved = $this->readRecord($file);
            $expectedCode = $saved['order_code'] ?? $saved['created_order_code'] ?? null;
            $result = $this->detail($remote, code: $expectedCode, createFee: $createFee, saved: $saved);
            // Keep only verified carrier fields. Tracking lookup never imports a Shipment.
            $this->saveRecord($file, $result);
            if ($input !== null && ! $pilot && ! $taskLabel) {
                $this->saveRecord($this->recordPath($fixture, $shopId).'.latest', ['order_code' => $result['order_code']]);
            }

            return $result;
        });
    }

    private function detail(array $data, ?string $code = null, mixed $createFee = null, array $saved = []): array
    {
        $orderCode = (string) ($data['order_code'] ?? '');
        abort_unless((int) ($data['shop_id'] ?? 0) === (int) config('services.ghn.shop_id')
            && preg_match('/^[A-Za-z0-9-]{1,50}$/D', $orderCode)
            && ($code === null || $orderCode === $code), 409, 'Dữ liệu tra cứu không khớp Shop hoặc mã vận đơn.');
        $created = filter_var($createFee ?? $saved['create_fee_vnd'] ?? null, FILTER_VALIDATE_INT);
        $event = ['status' => (string) ($data['status'] ?? ''), 'time' => $data['updated_date'] ?? null];
        $timeline = $saved['timeline'] ?? [];
        if ($event['status'] !== '' && ! in_array($event, $timeline, true)) {
            $timeline[] = $event;
        }
        usort($timeline, fn ($left, $right) => strcmp((string) $right['time'], (string) $left['time']));
        $soc = null;
        try {
            $soc = $this->client->stagingOrderFeeDetails($orderCode);
        } catch (HttpException) {
            // Keep the two fee sources separate if GHN has not exposed SOC yet.
        }

        return [
            'shop_id' => (int) $data['shop_id'], 'order_code' => $orderCode,
            'client_order_code' => $data['client_order_code'] ?? null,
            'carrier_status' => $data['status'] ?? null, 'carrier_updated_at' => $data['updated_date'] ?? null,
            'created_at' => $saved['created_at'] ?? ($data['created_date'] ?? null),
            'expected_delivery_at' => $data['leadtime'] ?? null,
            'timeline' => array_slice($timeline, 0, 50),
            'cod_collected' => ($data['is_cod_collected'] ?? null) === true,
            'cod_transferred' => ($data['is_cod_transferred'] ?? null) === true,
            'cod_vnd' => $data['cod_amount'] ?? null, 'payment_type_id' => $data['payment_type_id'] ?? null,
            'actual_weight_g' => $data['weight'] ?? null, 'chargeable_weight_g' => $data['calculate_weight'] ?? null,
            'create_fee_vnd' => $created !== false && $created >= 0 ? $created : null,
            'soc_fee_vnd' => $soc['total'] ?? null,
            'soc_fee_basis' => $soc['basis'] ?? null,
        ];
    }

    private function staging(callable $operation): array
    {
        $config = config('services.ghn');
        abort_if(trim((string) $config['staging_probe_token']) === '', 503, 'Chưa nạp GHN_STAGING_TOKEN.');
        config(['services.ghn' => array_replace($config, [
            'mode' => 'test', 'test_base_url' => GhnClient::STAGING_URL,
            'token' => $config['staging_probe_token'], 'shop_id' => $config['staging_probe_shop_id'],
            'from_district_id' => $config['staging_probe_district_id'], 'from_ward_code' => $config['staging_probe_ward_code'],
            'staging_credentials_confirmed' => true,
        ])]);
        try {
            return $operation();
        } finally {
            config(['services.ghn' => $config]);
        }
    }

    private function dimensions(): array
    {
        return ['to_district_id' => 'required|integer|min:1', 'to_ward_code' => 'required|regex:/^[A-Za-z0-9-]{1,24}$/D',
            'weight' => 'required|integer|min:1|max:19999', 'length' => 'required|integer|min:1|max:100',
            'width' => 'required|integer|min:1|max:100', 'height' => 'required|integer|min:1|max:100', 'service_type_id' => 'required|integer|in:2'];
    }

    private function fixture(): ?array
    {
        $path = config('services.ghn.staging_probe_fixture');
        $raw = is_string($path) && is_file($path) ? @file_get_contents($path, length: 16384) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        if (! is_array($data)) {
            return null;
        }
        $validator = Validator::make($data, $this->dimensions() + $this->recipientRules() + [
            'client_order_code' => 'required|regex:/^VT-STG-PROBE-[A-Z0-9-]{8,30}$/D',
        ]);

        return $validator->fails() ? null : $validator->validated();
    }

    private function recipientRules(): array
    {
        return [
            'to_name' => 'required|string|max:100', 'to_phone' => 'required|regex:/^[0-9]{9,12}$/D',
            'to_address' => 'required|string|max:250', 'to_ward_name' => 'required|string|max:100',
            'to_district_name' => 'required|string|max:100', 'to_province_name' => 'required|string|max:100',
        ];
    }

    public function codLimit(bool $pilot = false, bool $taskLabel = false): int
    {
        if ($taskLabel) {
            return app(VipCodPolicy::class)->carrierLimit();
        }

        return max(0, min(GhnClient::MAX_COD_VND, (int) config($pilot ? 'services.ghn.pilot_cod_limit_vnd' : 'services.ghn.staging_probe_cod_limit')));
    }

    private function recordPath(array $fixture, int $shopId): string
    {
        return storage_path('app/ghn-staging-probe/'.hash('sha256', $shopId.'|'.$fixture['client_order_code']));
    }

    private function recordedOrder(array $fixture, int $shopId): ?string
    {
        $file = $this->recordPath($fixture, $shopId);

        return $this->readRecord($file.'.latest')['order_code'] ?? $this->readRecord($file)['order_code'] ?? null;
    }

    private function readRecord(string $file): array
    {
        $raw = is_file($file) ? @file_get_contents($file) : false;
        $decoded = $raw === false ? null : json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function saveRecord(string $file, array $record): void
    {
        abort_if(@file_put_contents($file, json_encode($record, JSON_THROW_ON_ERROR), LOCK_EX) === false,
            503, 'Chưa lưu được hồ sơ thử. Dùng lại đúng mã thử để tra cứu kết quả từ hãng.');
    }

    public function audit(string $action, string $outcome, ?int $actor, ?string $order = null): void
    {
        $dir = storage_path('app/ghn-staging-probe');
        abort_if(! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir), 503, 'Không mở được nhật ký Sandbox.');
        $entry = ['time' => now()->toISOString(), 'actor_id' => $actor, 'action' => $action, 'outcome' => $outcome, 'order_code' => $order];
        abort_if(@file_put_contents($dir.DIRECTORY_SEPARATOR.'audit.jsonl', json_encode($entry, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX) === false,
            503, 'Không ghi được nhật ký Sandbox.');
    }
}
