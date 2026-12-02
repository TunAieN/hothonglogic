<?php

namespace App\Services\Shipping;

use App\Models\CustomerAddress;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use Illuminate\Support\Facades\Validator;

/** Carrier reference only; no order, voucher, shipment or debt writes. */
final class DomesticDeliveryQuote
{
    public function __construct(private GhnService $ghn, private GhnClient $client) {}

    private function samePickupAddress(?string $warehouse, ?string $shop): bool
    {
        if(GhnStagingEnvironment::addressesMatch($warehouse,$shop))return true;
        $normalize=static function(?string $text): string {
            $text=strtolower(\Illuminate\Support\Str::ascii($text??''));
            $text=preg_replace('/[^a-z0-9 ]/',' ',$text);
            $text=preg_replace('/\b(viet nam|vietnam|duong|phuong|quan|d)\b/',' ',$text);
            return trim(preg_replace('/\s+/',' ',$text));
        };
        return filled($warehouse) && filled($shop) && $normalize($warehouse)===$normalize($shop);
    }

    public function isStaging(): bool
    {
        return config('services.ghn.mode') === 'test';
    }

    public function availability(): array
    {
        $qa = config('pricing_quote.qa_demo') === true && app()->environment('testing') && GhnStagingEnvironment::isolated();
        $mode = config('services.ghn.mode');
        $host = rtrim((string) config($this->isStaging() ? 'services.ghn.test_base_url' : 'services.ghn.base_url'), '/');
        $reason = null;
        if ($this->isStaging() && ! $qa && !(config('pricing_quote.allow_public_staging')===true && app()->environment(['local','development','testing']) && config('services.ghn.staging_credentials_confirmed')===true)) {
            $reason = 'GHN hiện kết nối môi trường kiểm thử. Chưa có báo giá GHN production để công khai; vui lòng liên hệ xác nhận cước giao tận nơi.';
        } elseif (! in_array($mode, ['test', 'preview', 'production'], true)
            || $host !== ($this->isStaging() ? GhnClient::STAGING_URL : 'https://online-gateway.ghn.vn/shiip/public-api')) {
            $reason = 'Chưa có kết nối GHN phù hợp để báo cước giao tận nơi.';
        } elseif (! filled(config('services.ghn.token')) || ! filled(config('services.ghn.shop_id'))) {
            $reason = 'Chưa có thông tin cửa hàng GHN hợp lệ để báo cước.';
        }
        return ['ready' => $reason === null, 'reason' => $reason, 'source' => $this->isStaging() ? 'GHN Staging · kiểm thử' : 'GHN production',
            'customer_fee_policy' => config('pricing_quote.domestic_sale_policy') === 'pass_through' ? 'pass_through' : 'carrier_reference',
            'address_format' => 'v2',
            'max_insurance_value' => (int) config('services.ghn.max_insurance_value'),
            'address_notice' => 'Danh mục GHN hai cấp: tỉnh/thành và phường/xã. Địa chỉ cũ đã lưu vẫn được báo giá theo mapping cũ.'];
    }

    private function ready(): void
    {
        $status = $this->availability();
        abort_unless($status['ready'], 503, $status['reason']);
    }

    public function options(?int $customerId): array
    {
        return $this->availability() + [
            'warehouses' => VnWarehouse::where('status', 'active')->get(['id', 'name', 'address']),
            'saved_addresses' => $customerId ? CustomerAddress::where('customer_id', $customerId)->get([
                'id', 'label', 'country_code', 'province_code', 'province_name', 'district_code', 'district_name', 'ward_code', 'ward_name', 'address_line', 'full_address', 'is_default',
            ])->map(function ($address) {
                $data = $address->toArray();
                // Structural eligibility only; GHN validates the actual legacy hierarchy before quoting.
                $data['quote_compatible'] = $address->country_code === 'VN' && (int)$address->province_code > 0 && (int)$address->district_code > 0
                    && filled($address->ward_code) && mb_strlen(trim((string)$address->address_line)) >= 5;
                return $data;
            }) : [],
        ];
    }

    public function locations(string $kind, int $parent = 0): array
    {
        $this->ready();
        return match ($kind) {
            'provinces' => $this->ghn->provinces(),
            'districts' => $this->ghn->districts($parent),
            'wards' => $this->ghn->wards($parent),
        };
    }

    private function pickupMap(int $warehouseId): ?array
    {
        return config('pricing_quote.warehouse_pickups',[])[$warehouseId]
            ?? ($this->isStaging() ? config('services.ghn.staging_warehouse_pickups',[])[$warehouseId]??null : null);
    }

    private function quoteClient(?int $warehouseId=null): GhnClient
    {
        $map=$warehouseId ? $this->pickupMap($warehouseId) : (collect($this->isStaging()?config('services.ghn.staging_warehouse_pickups',[]):config('pricing_quote.warehouse_pickups',[]))->first());
        return is_array($map) ? $this->client->forQuoteOrigin($map) : $this->client;
    }

    public function newLocations(string $kind,int $province=0): array
    {
        $this->ready();
        $key='public-ghn-v3:'.hash('sha256',json_encode([config('services.ghn.mode'),config('services.ghn.token'),$kind,$province,config('services.ghn.staging_warehouse_pickups'),config('pricing_quote.warehouse_pickups')]));
        return \Illuminate\Support\Facades\Cache::store('file')->remember($key,3600,function()use($kind,$province){
            $rows=$kind==='provinces' ? $this->quoteClient()->newProvinces() : $this->quoteClient()->newWards($province);
            abort_unless(count($rows)>0,422,'GHN chưa có danh mục địa chỉ mới phù hợp. Vui lòng chọn lại tỉnh/thành.');
            return $rows;
        });
    }

    private function origin(int $warehouseId): VnWarehouse
    {
        $this->ready();
        $warehouse = VnWarehouse::where('status', 'active')->find($warehouseId);
        abort_unless($warehouse, 422, 'Kho gửi không tồn tại hoặc không còn hoạt động.');
        $map = $this->pickupMap($warehouseId);
        abort_unless(is_array($map) && (int) ($map['shop_id'] ?? 0)>0 && (int) ($map['district_id'] ?? 0)>0 && filled($map['ward_code']??null),
            422, 'Kho gửi chưa được xác nhận với điểm lấy hàng GHN. Vui lòng liên hệ báo cước.');
        $shops = $this->quoteClient($warehouseId)->quoteShops();
        $shop = collect($shops)->first(fn ($s) => (int) ($s['_id'] ?? 0) === (int) $map['shop_id']);
        abort_unless($shop && (int) ($shop['status'] ?? 0) === 1
            && (int) ($shop['district_id'] ?? 0) === (int) $map['district_id']
            && (string) ($shop['ward_code'] ?? '') === (string) $map['ward_code']
            && $this->samePickupAddress($warehouse->address, $shop['address'] ?? null),
            422, 'Điểm lấy hàng GHN chưa khớp kho gửi đã chọn. Vui lòng liên hệ xác nhận.');
        return $warehouse;
    }

    public function services(int $warehouseId, int $districtId): array
    {
        $this->origin($warehouseId);
        return collect($this->quoteClient($warehouseId)->availableServices($districtId, (int) $this->pickupMap($warehouseId)['district_id']))
            ->map(fn ($s) => ['service_id' => (int) ($s['service_id'] ?? 0), 'service_type_id' => (int) ($s['service_type_id'] ?? 0),
                'name' => (string) ($s['short_name'] ?? $s['service_name'] ?? 'GHN')])->filter(fn ($s) => $s['service_id'] > 0)->values()->all();
    }

    public function quote(array $input, ?int $customerId): array
    {
        $this->ready();
        $new=filter_var($input['is_new_to_address']??false,FILTER_VALIDATE_BOOLEAN) && empty($input['saved_address_id']);
        $data = Validator::make($input, [
            'warehouse_id' => ['required', 'integer', 'min:1'], 'saved_address_id' => ['nullable', 'integer', 'min:1'],
            'province_id' => ['required_without:saved_address_id', 'nullable', 'integer', 'min:1'],
            'district_id' => [$new?'nullable':'required_without:saved_address_id', 'nullable', 'integer', 'min:1'],
            'ward_code' => [$new?'nullable':'required_without:saved_address_id', 'nullable', 'string', 'max:30'],
            'to_ward_id_v2'=>[$new?'required':'nullable','integer','min:1'],
            'address_line' => ['required_without:saved_address_id', 'nullable', 'string', 'min:5', 'max:255'],
            'service_id' => ['nullable', 'integer', 'min:1'], 'insurance_value' => ['nullable', 'integer', 'min:0', 'max:'.(int)config('services.ghn.max_insurance_value')],
            'is_new_to_address' => ['sometimes', 'boolean'],
            'packages' => ['required', 'array', 'min:1', 'max:20'],
            'packages.*.weight_kg' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'packages.*.length' => [$new?'nullable':'required', 'numeric', 'gt:0', 'max:1000'],
            'packages.*.width' => [$new?'nullable':'required', 'numeric', 'gt:0', 'max:1000'],
            'packages.*.height' => [$new?'nullable':'required', 'numeric', 'gt:0', 'max:1000'],
        ], ['required' => 'Vui lòng nhập :attribute.', 'required_without' => 'Vui lòng nhập :attribute.',
            'declined' => 'Chưa hỗ trợ địa chỉ hai cấp mới; chọn địa chỉ trong danh mục GHN hiện tại.'],
            ['warehouse_id'=>'kho gửi','province_id'=>'tỉnh/thành','district_id'=>'quận/huyện','ward_code'=>'phường/xã',
                'address_line'=>'địa chỉ nhận','packages'=>'thông tin từng kiện'])->validate();
        if (! empty($data['saved_address_id'])) {
            abort_unless($customerId, 401, 'Vui lòng đăng nhập để chọn địa chỉ đã lưu.');
            $address = CustomerAddress::where('customer_id', $customerId)->find($data['saved_address_id']);
            abort_unless($address, 403, 'Địa chỉ không thuộc tài khoản hiện tại.');
            abort_unless($address->country_code === 'VN', 422, 'Chọn địa chỉ nhận tại Việt Nam để báo giá GHN.');
            $data['province_id'] = (int) $address->province_code;
            $data['district_id'] = (int) $address->district_code;
            $data['ward_code'] = (string) $address->ward_code;
            $data['address_line'] = $address->address_line;
        }
        if($new) {
            $province=collect($this->newLocations('provinces'))->firstWhere('id',(int)$data['province_id']);
            $ward=collect($this->newLocations('wards',(int)$data['province_id']))->firstWhere('id',(int)$data['to_ward_id_v2']);
            abort_unless($province && $ward && $ward['parent_id']===(int)$data['province_id'],422,'Phường/xã không thuộc tỉnh/thành đã chọn.');
            $toAddress=$data['address_line'].', '.$ward['name'].', '.$province['name'];
        } else $this->ghn->validateDestination($data['province_id'], $data['district_id'], $data['ward_code']);
        $warehouse = $this->origin($data['warehouse_id']);
        $quoteService=new GhnService($this->quoteClient($warehouse->id),null,null,$this->pickupMap($warehouse->id));
        $packages = collect($data['packages'])->map(fn ($p, $i) => new VnPackage([
            'actual_weight'=>$p['weight_kg'],'actual_length'=>$p['length']??null,'actual_width'=>$p['width']??null,'actual_height'=>$p['height']??null,
            'tracking_number_snapshot'=>'Kiện dự kiến '.($i+1),
        ]));
        $dimensions = $quoteService->aggregatePackages($packages,!$new || $packages->contains(fn($p)=>(float)$p->actual_length>0 || (float)$p->actual_width>0 || (float)$p->actual_height>0));
        $type = GhnService::stagingServiceType($dimensions['weight'], $packages->count());
        $services = $new ? [] : array_values(array_filter($this->services($warehouse->id, $data['district_id']), fn ($s) => $s['service_type_id'] === $type));
        $service = ! empty($data['service_id']) ? collect($services)->firstWhere('service_id', $data['service_id']) : ($services[0] ?? null);
        abort_unless($new || $service, 422, 'GHN chưa có dịch vụ phù hợp với tuyến và số kiện/trọng lượng này. Chọn lại dịch vụ hoặc liên hệ báo giá.');
        $fee = $quoteService->quote(($new ? ['is_new_to_address'=>true,'to_ward_id_v2'=>$data['to_ward_id_v2'],'to_address_v2'=>$toAddress] : ['to_district_id'=>$data['district_id'],'to_ward_code'=>$data['ward_code'],'service_id'=>$service['service_id']])
            + ['insurance_value'=>$data['insurance_value'] ?? 0,'cod_amount'=>0], $packages);
        abort_unless(is_finite($fee['total']) && $fee['total'] >= 0, 502, 'GHN chưa trả tổng phí hợp lệ.');
        $reference = config('pricing_quote.domestic_sale_policy') !== 'pass_through';
        return ['carrier'=>'GHN', 'source'=>$this->availability()['source'], 'staging'=>$this->isStaging(),
            'carrier_fee_vnd'=>(int) round($fee['total']), 'customer_fee_vnd'=>$reference ? null : (int) round($fee['total']),
            'service_name'=>$fee['service_name'],'service_id'=>$fee['service_id'],'service_type_id'=>$fee['service_type_id'],
            'warehouse_id'=>$warehouse->id,'package_count'=>$packages->count(),'dimensions'=>$dimensions,
            'warehouse_name'=>$warehouse->name,'destination_label'=>$new?$toAddress:$data['address_line'],
            'components'=>['service_fee'=>$fee['service_fee'],'insurance_fee'=>$fee['insurance_fee']],
            'calculated_at'=>now()->toIso8601String(),
            'notice'=>$reference ? 'Báo giá của GHN, chưa phải phí bán cuối cùng cho khách. Tổng GHN đã bao gồm các thành phần; không cộng lại bảo hiểm/phụ phí.'
                : 'Phí giao dự kiến theo chính sách thu đúng tổng cước GHN đã được cấu hình.'];
    }
}
