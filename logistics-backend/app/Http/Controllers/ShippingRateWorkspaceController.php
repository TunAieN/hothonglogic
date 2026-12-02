<?php

namespace App\Http\Controllers;

use App\Models\CrossBorderRoute;
use App\Models\CrossBorderService;
use App\Models\PartnerRateCard;
use App\Models\PartnerRateTier;
use App\Models\PartnerServiceOffering;
use App\Models\ShippingRate;
use App\Services\Auth\PermissionService;
use App\Services\Shipping\CrossBorderTierPricing;
use App\Services\Shipping\CrossBorderWeight;
use App\Services\Shipping\RateMutationSafety;
use App\Services\Shipping\ShippingRateService;
use App\Support\BusinessWriteGuard;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ShippingRateWorkspaceController extends Controller
{
    public function __construct(private PermissionService $permissions, private ShippingRateService $rates) {}

    private function authorizeWorkspace(Request $request, bool $cost = false, bool $write = false): void
    {
        $this->permissions->authorize($request->user(), $write ? 'shipping_rates.update' : 'shipping_rates.read');
        if ($cost) {
            $this->permissions->authorize($request->user(), 'payments.read');
        }
    }

    public function index(Request $request): array
    {
        $this->authorizeWorkspace($request);
        $canCost = $this->permissions->allows($request->user(), 'payments.read');

        return [
            'retail' => ShippingRate::with(['details', 'crossBorderService', 'crossBorderRoute'])->get()->map(fn ($r) => $this->present($r)),
            'partner' => $canCost ? PartnerRateCard::with(['tiers', 'offering.service', 'offering.route', 'partner'])->get()->map(fn ($r) => $this->present($r, true)) : [],
            'can_cost' => $canCost,
            'can_write' => $this->permissions->allows($request->user(), 'shipping_rates.update'),
            'services' => CrossBorderService::where('is_active', true)->get(['id', 'name', 'code', 'is_demo']),
            'routes' => CrossBorderRoute::where('status', 'active')->get(['id', 'name', 'code', 'vn_warehouse_id', 'is_demo']),
            'offerings' => $canCost ? PartnerServiceOffering::with(['partner:id,name,code'])->where('is_active', true)->get(['id', 'partner_id', 'service_id', 'route_id']) : [],
            'customer_groups' => DB::table('customers')->whereNotNull('vip_group')->distinct()->pluck('vip_group'),
        ];
    }

    public function commercialReadiness(Request $request)
    {
        $this->authorizeWorkspace($request);
        return response()->json(app(\App\Services\Shipping\CommercialPricingPreview::class)->readiness()+[
            'can_write'=>$this->permissions->allows($request->user(),'shipping_rates.update'),
        ])->header('Cache-Control','no-store, private');
    }

    public function previewDraft(Request $request)
    {
        $this->authorizeWorkspace($request);
        return response()->json(app(\App\Services\Shipping\CommercialPricingPreview::class)->preview($request->all()))->header('Cache-Control','no-store, private');
    }

    public function previewCatalogue(Request $request)
    {
        $this->authorizeWorkspace($request);
        return response()->json(app(\App\Services\Shipping\CommercialPricingPreview::class)->catalogueDraft($request->all()))->header('Cache-Control','no-store, private');
    }

    public function saveCatalogue(Request $request): array
    {
        $this->authorizeWorkspace($request,false,true);
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless($request->boolean('approved'),422,'Cần duyệt riêng bản cấu hình trước khi tạo danh mục thương mại.');
        $data=app(\App\Services\Shipping\CommercialPricingPreview::class)->catalogueDraft($request->all())['configuration'];
        return DB::transaction(function()use($data){
            $partner=!empty($data['partner_id']) ? \App\Models\LogisticsPartner::whereKey($data['partner_id'])->lockForUpdate()->first() : new \App\Models\LogisticsPartner;
            if($partner && !$partner->exists)$partner->forceFill(['code'=>$data['partner_code'],'name'=>$data['partner_name'],'is_demo'=>false,'status'=>'active'])->save();
            $cn=DB::table('cn_warehouses')->where('id',$data['cn_warehouse_id'])->lockForUpdate()->first();
            $vn=DB::table('vn_warehouses')->where('id',$data['vn_warehouse_id'])->lockForUpdate()->first();
            abort_unless($partner && !$partner->is_demo && $partner->status==='active' && $cn?->status==='active' && $vn?->status==='active',422,'Đối tác hoặc kho không còn khả dụng.');
            $service=!empty($data['existing_service_id']) ? CrossBorderService::where('is_active',true)->where('is_demo',false)->lockForUpdate()->findOrFail($data['existing_service_id']) : new CrossBorderService;
            if(!$service->exists)$service->forceFill(['code'=>$data['service_code'],'name'=>$data['service_name'],'eta_min_days'=>$data['eta_min_days'],
                'eta_max_days'=>$data['eta_max_days'],'sort_order'=>0,'is_active'=>true,'is_demo'=>false])->save();
            $route=!empty($data['existing_route_id']) ? CrossBorderRoute::where('status','active')->where('is_demo',false)->lockForUpdate()->findOrFail($data['existing_route_id']) : new CrossBorderRoute;
            if(!$route->exists)$route->forceFill(['code'=>$data['route_code'],'name'=>$data['route_name'],'cn_warehouse_id'=>$data['cn_warehouse_id'],
                'vn_warehouse_id'=>$data['vn_warehouse_id'],'status'=>'active','is_demo'=>false])->save();
            abort_if(PartnerServiceOffering::where('service_id',$service->id)->where('route_id',$route->id)->where('partner_id',$partner->id)->exists(),422,'Offering này đã có; dùng danh mục hiện tại để tạo giá bán.');
            $offering=new PartnerServiceOffering;
            $offering->forceFill(['service_id'=>$service->id,'route_id'=>$route->id,'partner_id'=>$partner->id,'is_active'=>true])->save();
            return ['service_id'=>$service->id,'route_id'=>$route->id,'offering_id'=>$offering->id,
                'notice'=>'Đã tạo danh mục. Chưa có giá bán; tạo biểu phí mới và duyệt riêng trước khi áp dụng.'];
        });
    }

    private function present($rate, bool $cost = false): array
    {
        $legacy = ! $cost && (! $rate->cross_border_service_id || ! $rate->cross_border_route_id);
        $used = $cost ? DB::table('partner_batch_costs')->where('rate_card_id', $rate->id)->exists()
            : DB::table('payment_voucher_packages')->where('shipping_rate_id', $rate->id)->exists();
        $from = $rate->effective_from ?? $rate->valid_from;
        $to = $rate->effective_to ?? ($rate->effective_from ? null : $rate->valid_to);
        $today = now('Asia/Ho_Chi_Minh')->toDateString();
        $state = $to && $to->toDateString() < $today ? 'expired'
            : ($rate->status === 'active' && $from?->toDateString() <= $today ? 'active' : 'inactive');

        return [
            'id' => $rate->id, 'kind' => $cost ? 'partner' : ($legacy ? 'legacy' : 'retail'),
            'name' => $rate->name, 'status' => $rate->status, 'display_status' => $state,
            'is_demo' => str_contains($rate->name, '[DEMO]') || ($cost ? (bool)($rate->offering?->service?->is_demo || $rate->offering?->route?->is_demo || $rate->partner?->is_demo) : (bool)($rate->crossBorderService?->is_demo || $rate->crossBorderRoute?->is_demo)),
            'service_id' => $cost ? $rate->offering?->service_id : $rate->cross_border_service_id,
            'service_name' => $cost ? $rate->offering?->service?->name : $rate->crossBorderService?->name,
            'route_id' => $cost ? $rate->offering?->route_id : $rate->cross_border_route_id,
            'route_name' => $cost ? $rate->offering?->route?->name : ($rate->crossBorderRoute?->name ?? $rate->route_type),
            'partner_id' => $cost ? $rate->partner_id : null, 'offering_id' => $cost ? $rate->partner_service_offering_id : null,
            'partner_name' => $cost ? $rate->partner?->name : null,
            'currency' => $cost ? $rate->currency : 'VND', 'pricing_basis' => $cost ? $rate->pricing_basis : null,
            'calculation_method' => $rate->calculation_method ?? 'whole_weight',
            'customer_type' => $cost ? null : $rate->customer_type, 'warehouse_id' => $cost ? null : $rate->warehouse_id,
            'warehouse_name' => $cost ? null : $rate->warehouse?->name,
            'effective_from' => $from?->toDateString(), 'effective_to' => $to?->toDateString(),
            'note' => $cost ? null : $rate->note, 'updated_at' => $rate->updated_at?->toIso8601String(),
            'editable' => ! $legacy && ! $used && $rate->status !== 'active', 'used' => $used,
            'details' => ($cost ? $rate->tiers : $rate->details)->sortBy('sort_order')->values()->map(fn ($d) => [
                'id' => $d->id, 'min_weight' => $d->min_weight ?? $d->weight_from,
                'max_weight' => $d->max_weight ?? $d->weight_to, 'price' => $cost ? $d->unit_price : ($d->price ?? $d->price_per_kg),
                'price_type' => $cost ? 'per_kg' : $d->price_type, 'description' => $cost ? null : $d->description,
            ]),
        ];
    }

    public function save(Request $request): array
    {
        $cost = $request->input('kind') === 'partner';
        $this->authorizeWorkspace($request, $cost, true);
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['retail', 'partner'])], 'id' => 'nullable|integer|min:1',
            'source_id' => 'nullable|integer|min:1', 'name' => 'required|string|max:150',
            'service_id' => 'required|integer|exists:cross_border_services,id', 'route_id' => 'required|integer|exists:cross_border_routes,id',
            'offering_id' => 'nullable|integer|exists:partner_service_offerings,id',
            'customer_type' => ['nullable', Rule::in(DB::table('customers')->whereNotNull('vip_group')->distinct()->pluck('vip_group')->all())],
            'warehouse_id' => 'nullable|integer|exists:vn_warehouses,id',
            'currency' => ['required', Rule::in($cost ? ['VND', 'CNY'] : ['VND'])],
            'pricing_basis' => ['nullable', Rule::in(['batch_chargeable_weight', 'batch_actual_weight', 'batch_goods_weight'])],
            'calculation_method' => ['required', Rule::in(['progressive', 'whole_weight'])],
            'effective_from' => 'required|date_format:Y-m-d', 'effective_to' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from',
            'status' => ['required', Rule::in(['active', 'inactive', 'draft'])], 'note' => 'nullable|string|max:2000',
            'details' => 'required|array|min:1|max:100', 'details.*.min_weight' => 'required|numeric|min:0|max:9999999.999|decimal:0,3',
            'details.*.max_weight' => 'nullable|numeric|max:9999999.999|decimal:0,3',
            'details.*.price' => 'required|numeric|gt:0|max:99999999999|decimal:0,2',
            'details.*.price_type' => ['required', Rule::in($cost ? ['per_kg'] : ['fixed', 'per_kg'])],
            'details.*.description' => 'nullable|string|max:255',
        ]);
        abort_if(! empty($data['id']) && ! empty($data['source_id']), 422, 'Không vừa sửa vừa tạo phiên bản.');
        $route = CrossBorderRoute::where('status', 'active')->findOrFail($data['route_id']);
        abort_unless(CrossBorderService::where('is_active', true)->whereKey($data['service_id'])->exists(), 422, 'Dịch vụ chưa hoạt động.');
        abort_if(! $cost && ! empty($data['warehouse_id']) && $data['warehouse_id'] != $route->vn_warehouse_id, 422, 'Kho phải khớp tuyến vận chuyển.');
        $bands = collect($data['details'])->sortBy('min_weight')->values();
        $previous = BigDecimal::zero();
        foreach ($bands as $i => $band) {
            $min = BigDecimal::of($band['min_weight']);
            $max = isset($band['max_weight']) ? BigDecimal::of($band['max_weight']) : null;
            $expected = ! $cost && ($i > 0 || $min->isPositive()) ? $previous?->plus('0.001') : $previous;
            abort_unless($expected && $min->isEqualTo($expected) && (! $max || $max->isGreaterThan($min)), 422,
                'Khung cân phải nối tiếp từ 0: giá bán bắt đầu bậc kế ở cận trên + 0,001 kg; giá vốn dùng cận dưới loại trừ.');
            abort_if($data['calculation_method'] === 'progressive' && $band['price_type'] !== 'per_kg', 422, 'Giá lũy tiến phải theo kg.');
            $previous = $max;
        }

        return DB::transaction(function () use ($data, $cost, $bands) {
            // Common parent lock serializes concurrent creates, including an empty rate scope.
            CrossBorderRoute::whereKey($data['route_id'])->lockForUpdate()->firstOrFail();
            $model = $cost ? PartnerRateCard::class : ShippingRate::class;
            $existing = ! empty($data['id']) ? $model::whereKey($data['id'])->lockForUpdate()->firstOrFail() : null;
            if ($existing) {
                if (! $cost) {
                    RateMutationSafety::assertEditable($existing);
                } else {
                    abort_if($existing->status === 'active' || DB::table('partner_batch_costs')->where('rate_card_id', $existing->id)->exists(), 409, 'Giá vốn đã áp dụng; hãy tạo phiên bản mới.');
                }
            }
            $offering = $cost ? PartnerServiceOffering::where('is_active', true)->where('service_id', $data['service_id'])->where('route_id', $data['route_id'])->findOrFail($data['offering_id'] ?? 0) : null;
            $scope = $cost ? ['partner_service_offering_id' => $offering->id] : [
                'cross_border_service_id' => $data['service_id'], 'cross_border_route_id' => $data['route_id'],
                'warehouse_id' => $data['warehouse_id'] ?? null, 'customer_type' => $data['customer_type'] ?? null];
            if (! $existing) {
                $duplicate = $model::with($cost ? 'tiers' : 'details')->where($scope)->where('name', $data['name'])
                    ->whereDate('effective_from', $data['effective_from'])->where('status', $data['status'])->first();
                if ($duplicate) {
                    $stored = ($cost ? $duplicate->tiers : $duplicate->details)->sortBy('sort_order')->values();
                    $same = $stored->count() === $bands->count()
                        && $duplicate->calculation_method === $data['calculation_method']
                        && $duplicate->effective_to?->toDateString() === ($data['effective_to'] ?? null)
                        && (! $cost || ($duplicate->currency === $data['currency'] && $duplicate->pricing_basis === ($data['pricing_basis'] ?? 'batch_chargeable_weight')));
                    foreach ($bands as $i => $band) {
                        $old = $stored->get($i);
                        $same = $same && $old && (float) $old->min_weight === (float) $band['min_weight']
                            && ($old->max_weight === null ? null : (float) $old->max_weight) === (isset($band['max_weight']) ? (float) $band['max_weight'] : null)
                            && (float) ($cost ? $old->unit_price : $old->price) === (float) $band['price']
                            && ($cost || $old->price_type === $band['price_type']);
                    }
                    abort_unless($same, 409, 'Đã tồn tại bảng giá cùng tên, phạm vi và ngày bắt đầu.');

                    return $this->present($duplicate->load($cost ? ['offering.service', 'offering.route', 'partner'] : ['crossBorderService', 'crossBorderRoute']), $cost);
                }
            }
            if (! empty($data['source_id'])) {
                $source = $model::whereKey($data['source_id'])->lockForUpdate()->firstOrFail();
                foreach ($scope as $key => $value) {
                    abort_if($value != $source->$key, 422, 'Phiên bản mới phải giữ nguyên phạm vi bảng giá nguồn.');
                }
                if ($data['status'] === 'active') {
                    abort_unless($data['effective_from'] > now('Asia/Ho_Chi_Minh')->toDateString() && $data['effective_from'] > $source->effective_from->toDateString(), 422, 'Phiên bản đang áp dụng phải bắt đầu từ một ngày tương lai.');
                    $end = Carbon::parse($data['effective_from'])->subDay()->toDateString();
                    // Only shorten a currently open period; never extend an expired source.
                    if (! $source->effective_to || $source->effective_to->toDateString() > $end) {
                        $source->forceFill(['effective_to' => $end, ...(! $cost ? ['valid_to' => $end] : [])])->save();
                    }
                }
            }
            if ($data['status'] === 'active') {
                $query = $model::query()->where($scope)->where('status', 'active')->when($existing, fn ($q) => $q->whereKeyNot($existing->id));
                $query->whereDate('effective_from', '<=', $data['effective_to'] ?? '9999-12-31')->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $data['effective_from']));
                abort_if($query->exists(), 422, 'Đã có bảng giá active trùng thời gian và phạm vi áp dụng.');
            }
            if (! $cost) {
                $input = $data + ['cross_border_service_id' => $data['service_id'], 'cross_border_route_id' => $data['route_id']];
                $input['details'] = $bands->map(fn ($b, $i) => $b + ['sort_order' => $i + 1])->all();
                $saved = $existing ? $this->rates->update($existing->id, $input) : $this->rates->create($input);
            } else {
                $saved = $existing ?? new PartnerRateCard;
                $saved->forceFill($scope + ['partner_id' => $offering->partner_id, 'name' => $data['name'],
                    'code' => $existing?->code ?? 'VT-'.Str::uuid(), 'currency' => $data['currency'],
                    'pricing_basis' => $data['pricing_basis'] ?? 'batch_chargeable_weight', 'calculation_method' => $data['calculation_method'],
                    'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null, 'status' => $data['status']])->save();
                // Self-referencing tier FK requires deleting from the last band backwards.
                foreach ($saved->tiers()->orderByDesc('sort_order')->get() as $tier) {
                    $tier->delete();
                }
                foreach ($bands as $i => $band) {
                    (new PartnerRateTier)->forceFill([
                        'rate_card_id' => $saved->id, 'min_weight' => $band['min_weight'], 'max_weight' => $band['max_weight'] ?? null,
                        'unit_price' => $band['price'], 'sort_order' => $i + 1])->save();
                }
            }

            return $this->present($saved->fresh($cost ? ['tiers', 'offering.service', 'offering.route', 'partner'] : ['details', 'crossBorderService', 'crossBorderRoute']), $cost);
        }, 3);
    }

    public function deactivate(Request $request): array
    {
        $cost = $request->input('kind') === 'partner';
        $this->authorizeWorkspace($request, $cost, true);
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = $request->validate(['kind' => ['required', Rule::in(['retail', 'partner'])], 'id' => 'required|integer|min:1']);

        return DB::transaction(function () use ($cost, $data) {
            $model = $cost ? PartnerRateCard::class : ShippingRate::class;
            $r = $model::whereKey($data['id'])->lockForUpdate()->firstOrFail();
            abort_if(! $cost && ! $r->cross_border_service_id, 409, 'Bảng giá luồng cũ chỉ được tra cứu.');
            abort_if($cost ? DB::table('partner_batch_costs')->where('rate_card_id', $r->id)->exists() : DB::table('payment_voucher_packages')->where('shipping_rate_id', $r->id)->exists(), 409, 'Bảng giá đã dùng; hãy tạo phiên bản mới có hiệu lực tương lai.');
            $r->forceFill(['status' => 'inactive'])->save();

            return ['id' => $r->id];
        });
    }

    public function quote(Request $request): array
    {
        $this->authorizeWorkspace($request);
        $data = $request->validate(['service_id' => 'required|integer|exists:cross_border_services,id', 'route_id' => 'required|integer|exists:cross_border_routes,id',
            'weight' => 'required|numeric|gt:0|max:9999999.999', 'date' => 'required|date_format:Y-m-d', 'customer_type' => 'nullable|string',
            'warehouse_id' => 'nullable|integer|exists:vn_warehouses,id', 'offering_id' => 'nullable|integer|exists:partner_service_offerings,id']);
        $route = CrossBorderRoute::findOrFail($data['route_id']);
        $result = $this->rates->calculateCrossBorderFee(CrossBorderWeight::kg($data['weight']), $data['service_id'], $data['route_id'], [
            'date' => $data['date'], 'customer_type' => $data['customer_type'] ?? null, 'warehouse_id' => $data['warehouse_id'] ?? $route->vn_warehouse_id]);
        $comparison = null;
        if (! empty($data['offering_id'])) {
            $this->authorizeWorkspace($request, true);
            $offering = PartnerServiceOffering::where('is_active', true)->where('service_id', $data['service_id'])->where('route_id', $data['route_id'])->findOrFail($data['offering_id']);
            $cards = PartnerRateCard::with(['tiers' => fn ($q) => $q->orderBy('sort_order')])->where('partner_service_offering_id', $offering->id)
                ->where('status', 'active')->whereDate('effective_from', '<=', $data['date'])->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $data['date']))->limit(2)->get();
            abort_unless($cards->count() === 1, 422, 'Cần đúng một bảng giá vốn có hiệu lực để so sánh.');
            $card = $cards->sole();
            abort_unless($card->currency === 'VND', 422, 'Chưa hỗ trợ so sánh khác tiền tệ; cần tỷ giá được phê duyệt.');
            $weight = CrossBorderWeight::kg($data['weight']);
            $matching = $card->tiers->filter(fn ($t) => $weight->isGreaterThan($t->min_weight) && ($t->max_weight === null || $weight->isLessThanOrEqualTo($t->max_weight)));
            abort_unless($matching->count() === 1, 422, 'Cân không khớp duy nhất một khung giá vốn.');
            $cost = $card->calculation_method === 'progressive'
                ? CrossBorderTierPricing::progressive($weight, $card->tiers->map(fn ($t) => $t->only(['id', 'min_weight', 'max_weight', 'unit_price'])), false, 0)['total']
                : $weight->multipliedBy($matching->sole()->unit_price)->toScale(0, RoundingMode::HALF_UP);
            $difference = BigDecimal::of($result['shipping_fee'])->minus($cost);
            $comparison = ['cost' => (string) $cost, 'difference' => (string) $difference,
                'percent' => (string) $difference->multipliedBy(100)->dividedBy($result['shipping_fee'],2,RoundingMode::HALF_UP)];
        }

        return ['rate_name' => $result['rate']->name, 'total' => $result['shipping_fee'], 'snapshot' => $result['rate_snapshot'], 'comparison' => $comparison];
    }
}
