<?php

namespace App\Services\Shipping;

use App\Models\VnPackage;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GhnService
{
    private readonly GhnFeeAudit $feeAudit;

    private readonly GhnInsuranceValueService $insuranceValueService;

    public function __construct(
        private readonly GhnClient $client,
        ?GhnFeeAudit $feeAudit = null,
        ?GhnInsuranceValueService $insuranceValueService = null,
        private readonly ?array $quoteOrigin = null,
    ) {
        $this->feeAudit = $feeAudit ?? new GhnFeeAudit;
        $this->insuranceValueService = $insuranceValueService ?? new GhnInsuranceValueService;
    }

    public function provinces(): array
    {
        return array_values(array_map(fn (array $row) => [
            'province_id' => (int) $row['ProvinceID'],
            'name' => (string) $row['ProvinceName'],
        ], $this->client->provinces()));
    }

    public function districts(int $provinceId): array
    {
        if ($provinceId <= 0) {
            throw new HttpException(422, 'Mã Tỉnh/Thành phố GHN không hợp lệ. Vui lòng chọn lại.');
        }

        return array_values(array_map(fn (array $row) => [
            'district_id' => (int) $row['DistrictID'],
            'province_id' => (int) $row['ProvinceID'],
            'name' => (string) $row['DistrictName'],
        ], $this->client->districts($provinceId)));
    }

    public function wards(int $districtId): array
    {
        if ($districtId <= 0) {
            throw new HttpException(422, 'Mã Quận/Huyện GHN không hợp lệ. Vui lòng chọn lại.');
        }

        return array_values(array_map(fn (array $row) => [
            'ward_code' => (string) $row['WardCode'],
            'district_id' => (int) $row['DistrictID'],
            'name' => (string) $row['WardName'],
        ], $this->client->wards($districtId)));
    }

    public function quote(array $input, ?Collection $packages = null): array
    {
        $newAddress=($input['is_new_to_address']??false)===true;
        $districtId = (int) ($input['to_district_id'] ?? 0);
        $wardCode = trim((string) ($input['to_ward_code'] ?? ''));
        if (!$newAddress && ($districtId <= 0 || $wardCode === '')) {
            throw new HttpException(422, 'Vui lòng chọn đầy đủ Quận/Huyện và Phường/Xã GHN.');
        }

        if(!$newAddress)$this->findWard($districtId, $wardCode);
        else abort_unless((int)($input['to_ward_id_v2']??0)>0 && mb_strlen(trim($input['to_address_v2']??''))>=5,422,'Cần phường/xã và địa chỉ nhận hệ mới.');
        $packages ??= $this->loadPackages($input['package_ids'] ?? []);
        $dimensions = $this->aggregatePackages($packages, !$newAddress || $packages->contains(fn($p)=>(float)$p->actual_length>0 || (float)$p->actual_width>0 || (float)$p->actual_height>0));
        $dimensionFields = ['length_cm' => 'length', 'width_cm' => 'width', 'height_cm' => 'height'];
        if (array_intersect(array_keys($input), array_keys($dimensionFields)) !== []) {
            foreach ($dimensionFields as $field => $axis) {
                $value = $input[$field] ?? null;
                abort_unless(is_numeric($value) && is_finite((float) $value) && $value > 0 && $value <= 2147483647,
                    422, 'Cần nhập đủ ba kích thước giao hàng GHN hợp lệ (cm).');
                $dimensions[$axis] = (int) ceil((float) $value);
            }
        }
        $service = $newAddress ? ['service_id'=>null,'service_type_id'=>self::stagingServiceType($dimensions['weight'],$packages->count()),'service_name'=>'GHN giao nội địa'] : $this->selectService($districtId, isset($input['service_id']) ? (int) $input['service_id'] : null);
        $fromWardCode = trim((string) ($this->quoteOrigin['ward_code']??config('services.ghn.from_ward_code')));
        $fromDistrictId = (int) ($this->quoteOrigin['district_id']??config('services.ghn.from_district_id'));
        if ($fromDistrictId <= 0 || $fromWardCode === '') {
            throw new HttpException(503, 'GHN chưa được cấu hình đầy đủ trên máy chủ.');
        }

        $payload = [
            ...($newAddress ? ['service_type_id'=>$service['service_type_id']] : $this->routingService($service)),
            'from_district_id' => $fromDistrictId,
            'from_ward_code' => $fromWardCode,
            'to_district_id' => $districtId,
            'to_ward_code' => $wardCode,
            ...($newAddress ? ['is_new_to_address'=>true,'to_ward_id_v2'=>(int)$input['to_ward_id_v2'],'to_address_v2'=>$input['to_address_v2']] : []),
            ...$dimensions,
            'insurance_value' => $this->insuranceValueService->clamp((float) ($input['insurance_value'] ?? 0)),
            'cod_value' => min(5_000_000, max(0, (int) round((float) ($input['cod_amount'] ?? 0)))),
            'coupon' => null,
        ];
        if($newAddress && $dimensions['length']===0 && $dimensions['width']===0 && $dimensions['height']===0)unset($payload['length'],$payload['width'],$payload['height']);
        $fee = $this->client->calculateFee($payload);
        $this->feeAudit->log('PAYMENT_VOUCHER', [
            ...$payload,
            'service_type_id' => $service['service_type_id'],
        ], $fee);
        if (!is_numeric($fee['total'] ?? null) || !is_finite((float) $fee['total']) || (float) $fee['total'] < 0) {
            throw new HttpException(502, 'GHN trả về phí vận chuyển không hợp lệ.');
        }

        $total = (float) ($fee['total'] ?? 0);
        if ($total < 0) {
            throw new HttpException(502, 'GHN trả về phí vận chuyển không hợp lệ.');
        }

        return [
            'total' => $total,
            'service_fee' => (float) ($fee['service_fee'] ?? 0),
            'insurance_fee' => (float) ($fee['insurance_fee'] ?? 0),
            'service_id' => $service['service_id'],
            'service_type_id' => $service['service_type_id'],
            'service_name' => $service['service_name'],
        ];
    }

    public function preview(array $input, Collection $packages): array
    {
        $districtId = (int) ($input['to_district_id'] ?? 0);
        $wardCode = trim((string) ($input['to_ward_code'] ?? ''));
        if ($districtId <= 0 || $wardCode === '') {
            throw new HttpException(422, 'Địa chỉ giao hàng chưa có mã GHN hợp lệ.');
        }

        $this->findWard($districtId, $wardCode);
        $dimensions = $this->aggregatePackages($packages);
        $fromDistrictId = (int) config('services.ghn.from_district_id');
        $fromWardCode = trim((string) config('services.ghn.from_ward_code'));
        if ($fromDistrictId <= 0 || $fromWardCode === '') {
            throw new HttpException(503, 'GHN chưa được cấu hình đầy đủ trên máy chủ.');
        }

        $services = $this->availableServices($fromDistrictId, $districtId);
        if (! empty($input['cod_value'])) {
            $type = self::stagingServiceType($dimensions['weight'], $packages->count());
            $services = array_values(array_filter($services, fn ($service) => $service['service_type_id'] === $type));
        }
        $service = $this->chooseService($services, isset($input['service_id']) ? (int) $input['service_id'] : null);
        $routing = [
            ...$this->routingService($service),
            'from_district_id' => $fromDistrictId,
            'from_ward_code' => $fromWardCode,
            'to_district_id' => $districtId,
            'to_ward_code' => $wardCode,
        ];
        $payload = [
            ...$routing,
            ...$dimensions,
            'insurance_value' => $this->insuranceValueService->clamp((float) ($input['insurance_value'] ?? 0)),
            'cod_value' => max(0, min(GhnClient::MAX_COD_VND, (int) ($input['cod_value'] ?? 0))),
            'coupon' => null,
        ];
        if (! empty($input['check_only'])) {
            return [
                'mode' => strtolower(trim((string) config('services.ghn.mode', 'preview'))),
                'services' => $services, 'service' => $service, 'current_fee' => 0,
                'estimated_delivery_at' => null, 'dimensions' => $dimensions,
            ];
        }
        $fee = $this->client->calculateFee($payload);
        if (config('services.ghn.mode') === 'test'
            && (! is_numeric($fee['total'] ?? null) || (float) $fee['total'] < 0)) {
            throw new HttpException(502, 'GHN Staging chưa trả tổng cước hợp lệ cho tuyến giao hàng.');
        }
        $this->feeAudit->log('SHIPPING_TASK', [
            ...$payload,
            'service_type_id' => $service['service_type_id'],
        ], $fee);
        $leadtime = $this->client->calculateLeadtime(config('services.ghn.mode') === 'test' ? $routing + $dimensions : $routing);
        $rawLeadtime = $leadtime['leadtime'] ?? null;
        $estimatedAt = in_array($rawLeadtime, [0, '0', null], true) ? null : $this->parseLeadtime($rawLeadtime);

        return [
            'mode' => strtolower(trim((string) config('services.ghn.mode', 'preview'))),
            'services' => $services,
            'service' => $service,
            'current_fee' => (float) ($fee['total'] ?? 0),
            'estimated_delivery_at' => $estimatedAt?->toIso8601String(),
            'dimensions' => $dimensions,
        ];
    }

    public function validateDestination(int $provinceId, int $districtId, string $wardCode): array
    {
        $district = collect($this->districts($provinceId))->firstWhere('district_id', $districtId);
        if (! $district) {
            throw new HttpException(422, 'Quận/Huyện không thuộc Tỉnh/Thành phố đã chọn.');
        }

        $ward = $this->findWard($districtId, $wardCode);
        $province = collect($this->provinces())->firstWhere('province_id', $provinceId);
        if (! $province) {
            throw new HttpException(422, 'Tỉnh/Thành phố GHN không hợp lệ.');
        }

        return ['province' => $province, 'district' => $district, 'ward' => $ward];
    }

    private function loadPackages(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            throw new HttpException(422, 'Vui lòng chọn ít nhất một vận đơn.');
        }
        $packages = VnPackage::query()->whereIn('id', $ids)->get();
        if ($packages->count() !== count($ids)) {
            throw new HttpException(422, 'Có vận đơn không tồn tại.');
        }

        return $packages;
    }

    public function aggregatePackages(Collection $packages, bool $requireDimensions=true): array
    {
        foreach ($packages as $package) {
            foreach ($requireDimensions ? ['actual_weight', 'actual_length', 'actual_width', 'actual_height'] : ['actual_weight'] as $field) {
                if ((float) $package->{$field} <= 0) {
                    throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' chưa có đủ cân nặng/kích thước thực tế.');
                }
            }
        }

        return [
            // VnPackage stores weight in kg and dimensions in cm. GHN expects integer grams/cm.
            'weight' => (int) ceil((float) $packages->sum('actual_weight') * 1000),
            'length' => (int) ceil((float) $packages->max('actual_length')),
            'width' => (int) ceil((float) $packages->max('actual_width')),
            'height' => (int) ceil((float) $packages->sum('actual_height')),
        ];
    }

    public static function stagingServiceType(int $grams, int $packageCount): int
    {
        return $grams >= 20000 || $packageCount > 1 ? 5 : 2;
    }

    private function routingService(array $service): array
    {
        return config('services.ghn.mode') === 'test'
            ? ['service_type_id' => $service['service_type_id']]
            : ['service_id' => $service['service_id']];
    }

    private function selectService(int $districtId, ?int $serviceId = null): array
    {
        return $this->chooseService($this->availableServices((int) ($this->quoteOrigin['district_id']??config('services.ghn.from_district_id')), $districtId), $serviceId);
    }

    private function availableServices(int $fromDistrictId, int $toDistrictId): array
    {
        return collect($this->client->availableServices($toDistrictId, $fromDistrictId))
            ->map(fn (array $row) => [
                'service_id' => (int) ($row['service_id'] ?? 0),
                'service_type_id' => (int) ($row['service_type_id'] ?? 0),
                'service_name' => (string) ($row['short_name'] ?? $row['service_name'] ?? 'Dịch vụ GHN'),
            ])
            ->filter(fn (array $row) => $row['service_id'] > 0)
            ->values()
            ->all();
    }

    private function chooseService(array $services, ?int $serviceId = null): array
    {
        $collection = collect($services);
        $selected = $serviceId
            ? $collection->firstWhere('service_id', $serviceId)
            : ($collection->firstWhere('service_type_id', 2) ?? $collection->first());
        if ($serviceId && ! $selected) {
            throw new HttpException(422, 'Dịch vụ GHN đã chọn không còn khả dụng cho tuyến giao hàng này.');
        }
        if (! $selected) {
            throw new HttpException(422, 'GHN không hỗ trợ tuyến giao hàng này.');
        }

        return $selected;
    }

    private function parseLeadtime(mixed $value): Carbon
    {
        if (is_numeric($value) && (int) $value > 0) {
            return Carbon::createFromTimestamp((int) $value, 'UTC')->setTimezone('Asia/Ho_Chi_Minh');
        }
        if (is_string($value) && trim($value) !== '') {
            return Carbon::parse($value)->setTimezone('Asia/Ho_Chi_Minh');
        }

        throw new HttpException(502, 'GHN không trả về thời gian giao dự kiến hợp lệ.');
    }

    private function findWard(int $districtId, string $wardCode): array
    {
        $ward = collect($this->wards($districtId))->firstWhere('ward_code', $wardCode);
        if (! $ward) {
            throw new HttpException(422, 'Phường/Xã GHN không hợp lệ. Vui lòng chọn lại.');
        }

        return $ward;
    }
}
