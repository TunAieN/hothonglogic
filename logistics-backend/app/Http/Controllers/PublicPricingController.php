<?php

namespace App\Http\Controllers;

use App\Services\Shipping\CustomerPricingQuote;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PublicPricingController extends Controller
{
    public function __construct(private CustomerPricingQuote $pricing, private \App\Services\Shipping\DomesticDeliveryQuote $domestic) {}

    private function group(Request $request): ?string
    {
        $account = $request->user('customer');
        if (! $account) {
            return null;
        }
        $fingerprint = $request->session()->get('customer_password_fingerprint');
        abort_unless($account->status === 'active' && $account->customer?->status === 'active'
            && is_string($fingerprint) && hash_equals($fingerprint, hash('sha256', $account->password)), 401, 'Phiên khách hàng đã hết hiệu lực. Vui lòng đăng nhập lại.');
        return filled($account->customer->vip_group) ? (string) $account->customer->vip_group : null;
    }

    public function index(Request $request)
    {
        $catalogue = $this->pricing->catalogue($this->group($request));
        $catalogue['domestic'] = $this->domestic->options($request->user('customer')?->customer_id);
        return response()->json($catalogue)->header('Cache-Control', 'no-store, private');
    }

    public function domesticLocations(Request $request, string $kind)
    {
        $this->group($request);
        abort_unless(in_array($kind, ['provinces','districts','wards','provinces-v2','wards-v2'], true), 404);
        $data=$request->validate(['parent_id'=>[in_array($kind,['provinces','provinces-v2'],true)?'nullable':'required','integer','min:1']]);
        $rows=str_ends_with($kind,'-v2') ? $this->domestic->newLocations(str_replace('-v2','',$kind),(int)($data['parent_id']??0)) : $this->domestic->locations($kind,(int)($data['parent_id']??0));
        return response()->json(['rows'=>$rows,'source'=>$this->domestic->availability()['source']])->header('Cache-Control','no-store, private');
    }

    public function domesticServices(Request $request)
    {
        $this->group($request);
        $data=$request->validate(['warehouse_id'=>['required','integer','min:1'],'district_id'=>['required','integer','min:1']]);
        return response()->json(['rows'=>$this->domestic->services($data['warehouse_id'],$data['district_id'])])->header('Cache-Control','no-store, private');
    }

    public function domesticQuote(Request $request)
    {
        $this->group($request);
        return response()->json($this->domestic->quote($request->all(),$request->user('customer')?->customer_id))->header('Cache-Control','no-store, private');
    }

    public function estimate(Request $request)
    {
        $data = $request->validate([
            'service_type' => ['required', Rule::in(['purchase', 'consignment'])],
            'product_price_cny' => ['exclude_unless:service_type,purchase', 'required', 'numeric', 'min:0.01', 'max:9999999.99', 'decimal:0,2'],
            'quantity' => ['exclude_unless:service_type,purchase', 'required', 'integer', 'min:1', 'max:1000'],
            'weight_kg' => ['required', 'numeric', 'min:0.001', 'max:100000'],
            'measurement_mode' => ['sometimes', Rule::in(['weight', 'dimensions'])],
            'service_id' => ['nullable', 'required_with:route_id,warehouse_id', 'integer', 'min:1'],
            'route_id' => ['nullable', 'required_with:service_id,warehouse_id', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'required_with:service_id,route_id', 'integer', 'min:1'],
            'actual_length' => ['nullable', 'required_if:measurement_mode,dimensions', 'required_with:actual_width,actual_height', 'numeric', 'gt:0', 'max:10000'],
            'actual_width' => ['nullable', 'required_if:measurement_mode,dimensions', 'required_with:actual_length,actual_height', 'numeric', 'gt:0', 'max:10000'],
            'actual_height' => ['nullable', 'required_if:measurement_mode,dimensions', 'required_with:actual_length,actual_width', 'numeric', 'gt:0', 'max:10000'],
            'delivery_method' => ['required', Rule::in(['pickup', 'delivery'])],
            'domestic' => ['sometimes', 'array'],
            'additional_services' => ['sometimes', 'array', 'max:2'],
            'additional_services.*' => ['required', 'distinct', Rule::in(['inspection', 'wooden'])],
        ], [
            'required' => 'Vui lòng nhập :attribute.', 'numeric' => ':attribute phải là số.',
            'min' => ':attribute phải từ :min trở lên.', 'required_with' => 'Vui lòng nhập :attribute.',
            'required_if' => 'Vui lòng nhập :attribute khi chọn hàng cồng kềnh.',
        ], ['weight_kg' => 'trọng lượng (kg)', 'product_price_cny' => 'giá sản phẩm (CNY)', 'quantity' => 'số lượng',
            'service_id' => 'phương thức vận chuyển', 'route_id' => 'tuyến', 'warehouse_id' => 'kho nhận',
            'actual_length' => 'chiều dài (cm)', 'actual_width' => 'chiều rộng (cm)', 'actual_height' => 'chiều cao (cm)']);
        $group=$this->group($request);
        return response()->json($this->pricing->estimate($data, $group, $request->user('customer')?->customer_id))->header('Cache-Control', 'no-store, private');
    }
}
