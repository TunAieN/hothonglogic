<?php

namespace App\Services\Shipping;

use App\Models\CustomerAccount;
use App\Services\Customers\CustomerAddressService;
use App\Services\Orders\OrderPricingService;
use App\Services\Payments\VipCodPolicy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Validator;

final class GhnCodPilot
{
    public const JOURNEY = ['received', 'purchased', 'cn_warehouse', 'in_transit_to_vn', 'vn_inspected', 'voucher_preview'];

    public const DELIVERY = ['picked', 'transporting', 'delivering', 'delivered'];

    public function __construct(
        private readonly GhnStagingSandbox $sandbox,
        private readonly VipCodPolicy $policy,
        private readonly CustomerAddressService $addresses,
        private readonly OrderPricingService $pricing,
        private readonly Filesystem $files,
    ) {}

    public function allowed(CustomerAccount $account): bool
    {
        return $account->status === 'active'
            && in_array((string) $account->getKey(), array_map('trim', config('services.ghn.pilot_account_ids')), true);
    }

    public function options(CustomerAccount $account): ?array
    {
        if (! $this->allowed($account)) {
            return null;
        }
        $policy = $this->limits($account);
        $rate = $this->pricing->getActiveExchangeRate()?->rate;

        return $policy + [
            'ready' => $policy['max_cod_vnd'] > 0 && (float) $rate > 0 && $this->sandbox->pilotFixture() !== null,
            'reference_rate' => $rate,
        ];
    }

    private function limits(CustomerAccount $account): array
    {
        $policy = $this->policy->assess((int) $account->customer_id);
        $sandboxLimit = $this->sandbox->codLimit(pilot: true);
        $remaining = max(0, $policy['tier_limit_vnd'] - $policy['exposure_vnd']);

        return [
            ...array_intersect_key($policy, array_flip(['tier', 'tier_limit_vnd', 'tier_shipment_limit_vnd', 'exposure_vnd'])),
            'available_vnd' => $remaining, 'sandbox_limit_vnd' => $sandboxLimit,
            'max_cod_vnd' => $policy['tier_active'] ? min($remaining, $policy['tier_shipment_limit_vnd'], $sandboxLimit) : 0,
        ];
    }

    public function submit(CustomerAccount $account, array $input): array
    {
        abort_unless($this->allowed($account), 403, 'Tài khoản chưa được duyệt tham gia pilot.');
        $data = Validator::make($input, [
            'idempotency_key' => 'required|uuid',
            'delivery_method' => 'required|in:delivery',
            'collection_method' => 'required|in:cod',
            'customer_address_id' => 'required|integer|min:1',
            'items' => 'required|array|min:1|max:50',
            'items.*' => 'array:title,quantity,reference_price_cny',
            'items.*.title' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
            'items.*.reference_price_cny' => 'required|numeric|min:0|max:99999999.99',
        ])->validate();
        $id = strtolower($data['idempotency_key']);

        return $this->write($id, function (?array $record) use ($account, $data, $id) {
            $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if ($record !== null) {
                abort_unless($record['account_id'] === (int) $account->id && $record['request_hash'] === $fingerprint,
                    409, 'Mã yêu cầu pilot đã được dùng. Vui lòng mở hồ sơ đã lưu.');

                return $record;
            }
            $this->fixture();
            $address = $this->addresses->findOwned((int) $account->customer_id, (int) $data['customer_address_id']);
            $rate = (float) $this->pricing->getActiveExchangeRate()?->rate;
            abort_unless($rate > 0, 422, 'Chưa có tỷ giá tham khảo để lập yêu cầu pilot.');
            $estimate = collect($data['items'])->sum(fn ($item) => $item['quantity'] * $item['reference_price_cny']) * $rate;
            abort_if($estimate < 1 || $estimate > 1_000_000_000, 422, 'Giá trị tham khảo của kiện thử phải từ 1 đến 1 tỷ đồng.');
            $due = (int) round($estimate);
            $assessment = $this->assessment($account, $due);
            abort_unless($assessment['cod_vnd'] > 0, 422, 'Hạng hoặc hạn mức Staging chưa cho phép kiểm thử COD.');

            return $this->event([
                'id' => $id, 'account_id' => (int) $account->id, 'status' => 'requested',
                'created_at' => now()->toISOString(), 'request_hash' => $fingerprint,
                'delivery_method' => 'delivery', 'collection_method' => 'cod',
                'selected_address_id' => (int) $address->id, 'items' => $data['items'], 'due_vnd' => $due,
                'assessment' => $assessment,
                'journey' => [], 'simulation' => [], 'carrier' => null,
            ], 'submitted', (int) $account->id, 'customer');
        });
    }

    private function assessment(CustomerAccount $account, int $due): array
    {
        $limits = $this->limits($account);
        $cod = min($due, $limits['max_cod_vnd']);

        return $limits + ['cod_vnd' => $cod, 'prepayment_vnd' => $due - $cod];
    }

    public function records(?CustomerAccount $account = null, ?string $id = null): array
    {
        if ($account) {
            abort_unless($this->allowed($account), 403, 'Tài khoản chưa được duyệt tham gia pilot.');
        }
        $paths = $id === null ? glob($this->directory().'/*.json') ?: [] : [$this->path($id)];
        $records = [];
        foreach ($paths as $path) {
            $record = $this->read($path);
            if ($record === null || ($account && $record['account_id'] !== (int) $account->id)) {
                continue;
            }
            unset($record['request_hash'], $record['fixture_hash']);
            if ($account) {
                unset($record['audit'], $record['account_id']);
            }
            $records[] = $record;
        }
        if ($id !== null) {
            abort_if($records === [], 404, 'Không tìm thấy hồ sơ pilot.');
        }
        usort($records, fn ($left, $right) => strcmp($right['created_at'], $left['created_at']));

        return $records;
    }

    public function manage(string $id, string $action, int $actor, bool $confirmed): array
    {
        $this->write($id, function (?array $record) use ($action, $actor, $confirmed) {
            abort_if($record === null, 404, 'Không tìm thấy hồ sơ pilot.');
            $account = CustomerAccount::query()->findOrFail($record['account_id']);
            abort_unless($this->allowed($account), 403, 'Tài khoản không còn trong danh sách pilot.');

            switch ($action) {
                case 'journey':
                    $step = self::JOURNEY[count($record['journey'])] ?? null;
                    abort_unless($record['status'] === 'requested' && $step, 409, 'Hành trình mô phỏng đã hoàn tất.');
                    $record['journey'][] = $this->step($step);
                    break;
                case 'approve':
                    abort_unless($record['status'] === 'requested' && count($record['journey']) === count(self::JOURNEY),
                        409, 'Cần hoàn tất hành trình mô phỏng trước khi duyệt.');
                    $record['assessment'] = $this->assessment($account, $record['due_vnd']);
                    abort_unless($record['assessment']['max_cod_vnd'] > 0 && $record['assessment']['cod_vnd'] > 0,
                        422, 'Hạng hoặc hạn mức Staging chưa cho phép kiểm thử COD.');
                    abort_if($record['assessment']['prepayment_vnd'] > 0 && ! $confirmed, 422, 'Cần xác nhận mô phỏng phần trả trước.');
                    $record['prepayment_simulated'] = $record['assessment']['prepayment_vnd'] > 0;
                    $record['status'] = 'approved';
                    break;
                case 'prepare':
                    abort_unless($record['status'] === 'approved', 409, 'Cần duyệt điều kiện COD pilot trước.');
                    $fixture = $this->fixture();
                    $record['fixture_hash'] = $this->fingerprint($fixture);
                    $record['parcel'] = array_intersect_key($fixture, array_flip(['weight', 'length', 'width', 'height',
                        'to_name', 'to_address', 'to_ward_name', 'to_district_name', 'to_province_name']));
                    $record['status'] = 'prepared';
                    break;
                case 'quote':
                    abort_unless($record['status'] === 'prepared', 409, 'Cần chuẩn bị nhiệm vụ pilot trước.');
                    $record['quoted_fee_vnd'] = $this->sandbox->quote($this->preparedFixture($record))['quoted_fee_vnd'];
                    break;
                case 'create':
                    abort_unless($confirmed && $record['status'] === 'prepared' && isset($record['quoted_fee_vnd']),
                        409, 'Cần báo giá và xác nhận rõ việc tạo vận đơn Staging.');
                    abort_if($record['assessment']['cod_vnd'] > $this->assessment($account, $record['due_vnd'])['cod_vnd'],
                        422, 'Hạn mức hiện tại không còn đủ để tạo vận đơn thử.');
                    $record['carrier'] = $this->carrier($this->sandbox->create(true, $this->preparedFixture($record) + [
                        'request_key' => $record['id'], 'content' => 'COD PILOT '.$record['id'],
                        'payment_type_id' => 1, 'insurance_value' => 0, 'cod_amount' => $record['assessment']['cod_vnd'],
                    ], pilot: true));
                    $record['status'] = 'carrier_created';
                    break;
                case 'sync':
                    abort_unless($record['carrier'], 409, 'Chưa có mã vận đơn Staging.');
                    $carrier = $this->sandbox->lookup($record['carrier']['order_code']);
                    abort_unless((int) $carrier['cod_vnd'] === $record['assessment']['cod_vnd']
                        && $carrier['client_order_code'] === $record['carrier']['client_order_code'], 409, 'Kết quả GHN không khớp hồ sơ pilot.');
                    $record['carrier'] = $this->carrier($carrier);
                    break;
                case 'simulate':
                    $step = self::DELIVERY[count($record['simulation'])] ?? null;
                    abort_unless($record['carrier'] && $step, 409, 'Chưa có vận đơn hoặc đã mô phỏng xong.');
                    $record['simulation'][] = $this->step($step);
                    break;
                default:
                    abort(422, 'Thao tác pilot không hợp lệ.');
            }

            return $this->event($record, $action, $actor, 'admin');
        });

        return $this->records(id: $id)[0];
    }

    private function fixture(): array
    {
        $fixture = $this->sandbox->pilotFixture();
        abort_unless($fixture, 503, 'Chưa có cấu hình Sandbox và người nhận thử đã được duyệt.');

        return $fixture;
    }

    private function fingerprint(array $fixture): string
    {
        return hash('sha256', json_encode(['fixture' => $fixture, 'shop' => config('services.ghn.staging_probe_shop_id'),
            'district' => config('services.ghn.staging_probe_district_id'), 'ward' => config('services.ghn.staging_probe_ward_code')], JSON_THROW_ON_ERROR));
    }

    private function preparedFixture(array $record): array
    {
        $fixture = $this->fixture();
        abort_unless(hash_equals($record['fixture_hash'], $this->fingerprint($fixture)), 409, 'Bộ dữ liệu thử đã thay đổi sau khi chuẩn bị.');

        return $fixture;
    }

    private function carrier(array $value): array
    {
        return array_intersect_key($value, array_flip(['order_code', 'client_order_code', 'carrier_status', 'created_at',
            'expected_delivery_at', 'create_fee_vnd', 'soc_fee_vnd', 'cod_vnd', 'timeline']));
    }

    private function event(array $record, string $action, int $actor, string $role): array
    {
        $record['audit'][] = $this->step($action) + ['actor_id' => $actor, 'role' => $role];

        return $record;
    }

    private function step(string $status): array
    {
        return ['status' => $status, 'time' => now()->toISOString()];
    }

    private function directory(): string
    {
        return storage_path('app/private/ghn-cod-pilot');
    }

    private function path(string $id): string
    {
        abort_unless(preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id), 404);

        return $this->directory().'/'.$id.'.json';
    }

    private function read(string $path): ?array
    {
        return is_file($path) ? json_decode($this->files->get($path), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    private function write(string $id, callable $operation): array
    {
        $path = $this->path($id);
        $this->files->ensureDirectoryExists($this->directory(), 0700);
        $lock = fopen($path.'.lock', 'c');
        abort_if($lock === false, 503, 'Không mở được hồ sơ pilot.');
        try {
            abort_unless(flock($lock, LOCK_EX), 503, 'Không khóa được hồ sơ pilot.');
            $record = $operation($this->read($path));
            $this->files->replace($path, json_encode($record, JSON_THROW_ON_ERROR), 0600);

            return $record;
        } finally {
            fclose($lock);
        }
    }
}
