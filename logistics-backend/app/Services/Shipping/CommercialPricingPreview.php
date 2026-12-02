<?php

namespace App\Services\Shipping;

use App\Models\CrossBorderRoute;
use App\Models\CrossBorderService;
use App\Models\ShippingRate;
use App\Models\VnWarehouse;
use App\Services\Orders\CrossBorderShipping;
use App\Services\Orders\OrderPricingService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Drafts live in the request only. No new price store or production mutations. */
final class CommercialPricingPreview
{
    public function readiness(): array
    {
        $options = app(CustomerPricingQuote::class)->options(null);
        $warehouses = VnWarehouse::where('status', 'active')->get(['id', 'name', 'address']);
        return [
            'public_options' => array_values(array_filter($options,fn($o)=>$o['rate']!==null)),
            'unpriced_options' => array_values(array_filter($options,fn($o)=>$o['rate']===null)),
            'domestic' => app(DomesticDeliveryQuote::class)->availability(),
            'warehouses' => $warehouses->map(fn ($w) => $w->only(['id','name','address']) + [
                'pickup_mapping_configured' => isset(config('pricing_quote.warehouse_pickups', [])[$w->id]),
            ]),
            'cn_warehouses'=>DB::table('cn_warehouses')->where('status','active')->get(['id','name']),
            'partners'=>DB::table('logistics_partners')->where('status','active')->where('is_demo',false)->get(['id','name','code']),
            'catalogues' => [
                'services' => CrossBorderService::where('is_active', true)->get(['id','name','code','is_demo']),
                'routes' => CrossBorderRoute::where('status', 'active')->get(['id','name','code','is_demo','cn_warehouse_id','vn_warehouse_id']),
                'offerings' => app(CrossBorderShipping::class)->offerings()->with(['service','route','partner'])->get()
                    ->map(fn ($o) => ['id'=>$o->id,'service_id'=>$o->service_id,'route_id'=>$o->route_id,
                        'commercial'=>!$o->service->is_demo && !$o->route->is_demo && !$o->partner->is_demo]),
            ],
            'purchase_fee' => ['status'=>'manual_confirmation','automatic_rule_supported'=>false,
                'notice'=>'Chưa có engine thu phí mua hộ tự động. Phiếu hiện tại không tự thu % hay phí cố định.'],
            'accounting' => 'Phiếu thu: tiền hàng + cước theo cân + ship Trung Quốc đã xác nhận + delivery_fee + phụ phí thực tế, sau đó trừ cọc và số dư. Không tự suy phí mua hộ từ trường hiển thị 0.',
            'write_performed' => false,
        ];
    }

    public function catalogueDraft(array $input): array
    {
        $data=Validator::make($input,[
            'existing_service_id'=>'nullable|integer|exists:cross_border_services,id',
            'existing_route_id'=>'nullable|integer|exists:cross_border_routes,id',
            'service_code'=>['exclude_with:existing_service_id','required','string','max:40','regex:/^[a-zA-Z0-9_-]+$/','unique:cross_border_services,code'],
            'service_name'=>'exclude_with:existing_service_id|required|string|max:150',
            'route_code'=>['exclude_with:existing_route_id','required','string','max:40','regex:/^[a-zA-Z0-9_-]+$/','unique:cross_border_routes,code'],
            'route_name'=>'exclude_with:existing_route_id|required|string|max:150',
            'cn_warehouse_id'=>'exclude_with:existing_route_id|required|integer|exists:cn_warehouses,id',
            'vn_warehouse_id'=>'exclude_with:existing_route_id|required|integer|exists:vn_warehouses,id',
            'partner_id'=>'nullable|integer|exists:logistics_partners,id',
            'partner_code'=>['exclude_with:partner_id','required','string','max:40','regex:/^[a-zA-Z0-9_-]+$/','unique:logistics_partners,code'],
            'partner_name'=>'exclude_with:partner_id|required|string|max:150',
            'eta_min_days'=>'exclude_with:existing_service_id|required|integer|min:1|max:365',
            'eta_max_days'=>'exclude_with:existing_service_id|required|integer|gte:eta_min_days|max:365',
        ])->validate();
        if(!empty($data['existing_service_id'])) {
            $s=CrossBorderService::where('is_active',true)->where('is_demo',false)->find($data['existing_service_id']);
            abort_unless($s,422,'Dịch vụ chọn lại phải là thương mại đang hoạt động.');
        }
        if(!empty($data['existing_route_id'])) {
            $r=CrossBorderRoute::where('status','active')->where('is_demo',false)->find($data['existing_route_id']);
            abort_unless($r,422,'Tuyến chọn lại phải là thương mại đang hoạt động.');
            $data['cn_warehouse_id']=$r->cn_warehouse_id;$data['vn_warehouse_id']=$r->vn_warehouse_id;
        }
        foreach(['service_name','route_name','partner_name'] as $field)abort_if(str_contains(strtoupper($data[$field]??''),'[DEMO]'),422,'Danh mục thương mại mới không dùng tên DEMO.');
        abort_unless(DB::table('cn_warehouses')->where('id',$data['cn_warehouse_id'])->where('status','active')->exists()
            && VnWarehouse::whereKey($data['vn_warehouse_id'])->where('status','active')->exists(),422,'Cần hai kho thực tế đang hoạt động.');
        if(!empty($data['partner_id']))abort_unless(DB::table('logistics_partners')->where('id',$data['partner_id'])->where('status','active')->where('is_demo',false)->exists(),422,'Cần đối tác thương mại thật đang hoạt động. Không dùng đối tác DEMO.');
        return ['configuration'=>$data,'write_performed'=>false,'notice'=>'Tạo service, tuyến và offering mới trên danh mục hiện có; không sửa DEMO, kho, đối tác hoặc biểu phí cũ. Chưa tạo giá bán.'];
    }

    public function preview(array $input): array
    {
        $data = Validator::make($input, [
            'name'=>'required|string|max:150', 'service_id'=>'required|integer|exists:cross_border_services,id',
            'route_id'=>'required|integer|exists:cross_border_routes,id', 'warehouse_id'=>'nullable|integer|exists:vn_warehouses,id',
            'customer_type'=>['nullable',Rule::in(DB::table('customers')->whereNotNull('vip_group')->distinct()->pluck('vip_group')->all())],
            'calculation_method'=>['required',Rule::in(['progressive','whole_weight'])],
            'effective_from'=>'required|date_format:Y-m-d', 'effective_to'=>'nullable|date_format:Y-m-d|after_or_equal:effective_from',
            'details'=>'required|array|min:1|max:100', 'details.*.min_weight'=>'required|numeric|min:0|max:9999999.999|decimal:0,3',
            'details.*.max_weight'=>'nullable|numeric|max:9999999.999|decimal:0,3',
            'details.*.price'=>'required|numeric|gt:0|max:99999999999|decimal:0,2',
            'details.*.price_type'=>['required',Rule::in(['per_kg','fixed'])],
            'weight'=>'required|numeric|gt:0|max:100000',
            'service_type'=>['required',Rule::in(['purchase','consignment'])],
            'product_price_cny'=>'required_if:service_type,purchase|nullable|numeric|min:0.01|max:9999999.99|decimal:0,2',
            'quantity'=>'required_if:service_type,purchase|nullable|integer|min:1|max:1000',
            'delivery_method'=>['required',Rule::in(['pickup','delivery'])], 'domestic'=>'nullable|array',
        ])->validate();
        $route = CrossBorderRoute::findOrFail($data['route_id']);
        $service = CrossBorderService::findOrFail($data['service_id']);
        abort_unless($route->status==='active' && $service->is_active,422,'Tuyến và dịch vụ phải đang hoạt động.');
        $warehouse = $data['warehouse_id'] ?? $route->vn_warehouse_id;
        abort_unless((int)$warehouse===(int)$route->vn_warehouse_id,422,'Kho nhận phải khớp tuyến.');
        // Same consecutive 0.001 kg boundaries accepted by the existing editor/save endpoint.
        $previous = BigDecimal::zero();
        $bands = collect($data['details'])->sortBy('min_weight')->values();
        foreach ($bands as $i=>$band) {
            $min=BigDecimal::of($band['min_weight']);
            $max=isset($band['max_weight']) ? BigDecimal::of($band['max_weight']) : null;
            $expected=($i>0 || $min->isPositive()) ? $previous?->plus('0.001') : $previous;
            abort_unless($expected && $min->isEqualTo($expected) && (!$max || $max->isGreaterThan($min)),422,'Khung cân phải nối tiếp, bậc sau bằng cận trên + 0,001 kg.');
            $previous=$max;
        }
        $data['details']=$bands->all();
        $result=app(ShippingRateService::class)->previewCrossBorderRate($data,CrossBorderWeight::kg($data['weight']),$data['effective_from']);
        $warnings=[];
        $eligible=!str_contains(strtoupper($data['name']),'[DEMO]') && app(CrossBorderShipping::class)->offerings()->where('service_id',$service->id)->where('route_id',$route->id)
            ->whereHas('partner',fn($q)=>$q->where('is_demo',false))->exists();
        if ($service->is_demo || $route->is_demo || !$eligible) $warnings[]='Chưa có service/tuyến/offering thương mại không DEMO. Bản này chỉ để xem thử, chưa được công khai.';
        if (!config('cross_border.enabled') || !config('cross_border.customer_billing_enabled')) $warnings[]='Chức năng tính cước thương mại chưa bật trong cấu hình hiện tại.';
        $overlap=ShippingRate::where('cross_border_service_id',$service->id)->where('cross_border_route_id',$route->id)
            ->where('warehouse_id',$data['warehouse_id']??null)->where('customer_type',$data['customer_type']??null)->where('status','active')
            ->whereDate('effective_from','<=',$data['effective_to']??'9999-12-31')
            ->where(fn($q)=>$q->whereNull('effective_to')->orWhereDate('effective_to','>=',$data['effective_from']))->exists();
        if($overlap)$warnings[]='Có bảng giá active trùng phạm vi/thời gian. Cần xử lý phiên bản trước khi kích hoạt.';
        $lines=[['code'=>'freight','label'=>'Cước Trung Quốc – Việt Nam','amount_vnd'=>$result['shipping_fee']]];
        $missing=[];
        $exchange=app(CustomerPricingQuote::class)->exchange();
        if($data['service_type']==='purchase') {
            if($exchange) {
                $orders=app(OrderPricingService::class);
                $cny=$orders->multiplyCnyByQuantity((string)$data['product_price_cny'],(int)$data['quantity']);
                abort_if(BigDecimal::of($cny)->multipliedBy($exchange['rate'])->isGreaterThan('9000000000000'),422,'Giá trị tiền hàng vượt giới hạn.');
                array_unshift($lines,['code'=>'goods','label'=>'Tiền hàng','amount_vnd'=>$orders->convertCnyToVnd($cny,$exchange['rate'])]);
            } else $missing[]='Chưa có tỷ giá hiệu lực.';
            $missing[]='Phí mua hộ: xác nhận theo đơn, chưa có quy tắc thu tự động.';
            $missing[]='Ship nội địa Trung Quốc: xác nhận theo shop.';
        }
        $domestic=['status'=>'pickup','customer_fee_vnd'=>0];
        if($data['delivery_method']==='delivery' && empty($data['domestic'])) {
            $domestic=['status'=>'manual_confirmation','customer_fee_vnd'=>null,
                'notice'=>'Phí giao nội địa chờ xác nhận trên phiếu giao; không tự thu giá GHN.'];
            $missing[]=$domestic['notice'];
        } elseif($data['delivery_method']==='delivery') {
            abort_unless((int)($data['domestic']['warehouse_id']??0)===(int)$warehouse,422,'Kho gửi GHN phải khớp kho nhận của tuyến.');
            try {
                $domestic=app(DomesticDeliveryQuote::class)->quote($data['domestic']??[],null);
                if($domestic['customer_fee_vnd']!==null)$lines[]=['code'=>'domestic','label'=>'Giao nội địa Việt Nam','amount_vnd'=>$domestic['customer_fee_vnd']];
                else $missing[]='Giá hãng GHN chỉ để tham khảo; khoản thu khách chưa được duyệt.';
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $domestic=['status'=>'unavailable','customer_fee_vnd'=>null,'notice'=>$e->getMessage()];
                $missing[]=$e->getMessage();
            }
        }
        $missing[]='Phí nhận kho, dịch vụ gia tăng và phụ phí thực tế: xác nhận nếu phát sinh.';
        return ['draft'=>true,'write_performed'=>false,'eligible_catalogue'=>!$service->is_demo && !$route->is_demo && $eligible,
            'activation_warnings'=>$warnings,'rate_name'=>$data['name'],'total'=>$result['shipping_fee'],'snapshot'=>$result['rate_snapshot'],
            'lines'=>$lines,'known_total_vnd'=>array_sum(array_column($lines,'amount_vnd')),'total_vnd'=>null,
            'missing_charges'=>$missing,'exchange_rate'=>$exchange,'domestic'=>$domestic,
            'configuration'=>$data,'notice'=>'Xem trước bản chưa lưu bằng engine hiện tại. Chưa kích hoạt và chưa phải tổng chi phí hoàn chỉnh.'];
    }
}
