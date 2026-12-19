<?php

namespace App\Services\Shipping;

use App\Models\ShippingRate;
use App\Services\Orders\CrossBorderShipping;
use App\Services\Orders\OrderPricingService;
use Brick\Math\BigDecimal;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read-only customer projection. Never queries partner rate cards or mutates orders. */
final class CustomerPricingQuote
{
    public function __construct(private ShippingRateService $rates, private OrderPricingService $orders, private CrossBorderShipping $shipping) {}

    public function isQaDemo(): bool
    {
        if (config('pricing_quote.qa_demo') !== true) {
            return false;
        }
        abort_unless(app()->environment('testing'), 503);
        $db = config('database.connections.mysql');
        abort_if(filled($db['url'] ?? null), 503);
        \App\Support\DatabaseSafetyGuard::assertSafeTestDatabase(config('database.default'), $db['database'], 'logistics_system_test',
            $db['host'], $db['port'], '127.0.0.1', 3311, $db['username'], 'viettrung_qa_runner');
        return true;
    }

    public function exchange(): ?array
    {
        $rate = $this->orders->getActiveExchangeRate();
        return $rate && BigDecimal::of($rate->rate)->isPositive() ? [
            'rate' => (string) $rate->rate, 'effective_from' => $rate->effective_from?->toIso8601String(),
            'updated_at' => $rate->updated_at?->toIso8601String(),
            'checked_at' => now()->toIso8601String(),
            ...app(\App\Services\ExchangeRates\ExchangeRateSyncService::class)->referenceHealth(),
            'notice' => 'Tỷ giá đang được áp dụng trong hệ thống. Ngày cập nhật dữ liệu có thể khác ngày tra cứu; tỷ giá đơn hàng được xác nhận khi xử lý.',
        ] : null;
    }

    public function options(?string $group): array
    {
        if (! $this->shipping->enabled() || ! config('cross_border.customer_billing_enabled')) {
            return [];
        }
        // QA is server controlled. Owner-approved retail pairs may retain DEMO catalogue metadata.
        $demo = $this->isQaDemo();
        $approved = ShippingRate::whereIn('id', config('pricing_quote.public_rate_ids', []))->get(['cross_border_service_id','cross_border_route_id']);
        return $this->shipping->offerings()->with(['service', 'route.vnWarehouse'])
            ->when(! $demo, fn ($q) => $q->where(function($scope) use($approved) {
                $scope->where(fn($commercial)=>$commercial
                ->whereHas('service', fn ($q) => $q->where('is_demo', false))
                ->whereHas('route', fn ($q) => $q->where('is_demo', false))
                ->whereHas('partner', fn ($q) => $q->where('is_demo', false)));
                foreach($approved as $rate)$scope->orWhere(fn($pair)=>$pair->where('service_id',$rate->cross_border_service_id)->where('route_id',$rate->cross_border_route_id));
            }))
            ->get()->unique(fn ($o) => $o->service_id.':'.$o->route_id)->values()
            ->map(function ($o) use ($group, $demo) {
                $criteria = ['warehouse_id' => $o->route->vn_warehouse_id, 'customer_type' => $group];
                try {
                    $rate = $this->rates->findExactCrossBorderRate($o->service_id, $o->route_id, $criteria);
                    $error = $rate ? null : 'Cước cho phương án này cần được xác nhận. Vui lòng liên hệ nhận báo giá.';
                } catch (HttpException $e) {
                    $rate = null;
                    $error = 'Cước cho phương án này đang được kiểm tra. Vui lòng liên hệ nhận báo giá.';
                }
                if ($rate && ! $demo && !in_array((int)$rate->id, config('pricing_quote.public_rate_ids', []),true) && str_contains(strtoupper($rate->name), '[DEMO]')) {
                    $rate = null;
                    $error = 'Cước cho phương án này cần được xác nhận. Vui lòng liên hệ nhận báo giá.';
                }
                return [
                    'key' => $o->service_id.':'.$o->route_id, 'service_id' => $o->service_id,
                    'service_name' => $o->service->name, 'route_id' => $o->route_id, 'route_name' => $o->route->name,
                    'service_code' => $o->service->code, 'eta_min_days'=>$o->service->eta_min_days, 'eta_max_days'=>$o->service->eta_max_days,
                    'warehouse_id' => $o->route->vn_warehouse_id, 'destination' => $o->route->vnWarehouse->name,
                    'pricing_scope' => $rate && filled($rate->customer_type) ? 'account' : 'public',
                    'rate' => $rate ? $this->presentRate($rate) : null, 'configuration_error' => $error,
                ];
            })->all();
    }

    private function presentRate(ShippingRate $rate): array
    {
        return [
            'id' => $rate->id, 'name' => $rate->name, 'method' => $rate->calculation_method ?? 'whole_weight',
            'effective_from' => ($rate->effective_from ?? $rate->valid_from)?->toDateString(),
            'effective_to' => ($rate->effective_to ?? ($rate->effective_from ? null : $rate->valid_to))?->toDateString(),
            'details' => $rate->details->map(fn ($d) => [
                'min' => (string) ($d->min_weight ?? $d->weight_from),
                'max' => ($d->max_weight ?? $d->weight_to) === null ? null : (string) ($d->max_weight ?? $d->weight_to),
                'price' => (string) ($d->price ?? $d->price_per_kg), 'type' => $d->price_type ?: 'per_kg',
            ])->values()->all(),
        ];
    }

    public function catalogue(?string $group): array
    {
        $options = $this->options($group);
        return [
            'demo' => $this->isQaDemo(),
            'exchange_rate' => $this->exchange(), 'options' => $options,
            'audience' => collect($options)->contains('pricing_scope', 'account') ? 'Có bảng giá theo chính sách tài khoản; xem phạm vi áp dụng từng tuyến.' : 'Bảng giá khách hàng công khai',
            'purchase_fee' => app(\App\Services\Fees\PurchaseFeeService::class)->catalogue(),
            'additional_services' => [
                ['id' => 'inspection', 'name' => 'Kiểm hàng', 'message' => 'Báo giá sau kiểm tra'],
                ['id' => 'wooden', 'name' => 'Đóng kiện gỗ', 'message' => 'Báo giá sau kiểm tra'],
            ],
            'notice' => 'Cước theo kg tính phí; hàng cồng kềnh quy đổi từ kích thước. Chưa có biểu cước riêng theo m³.',
            'weight_policy' => [
                'weight' => 'Cân tính phí là giá trị lớn hơn giữa cân thực tế và cân quy đổi. Khối lượng làm tròn HALF_UP đến 3 chữ số thập phân; cước làm tròn đến đồng.',
                'bulky' => 'Cân quy đổi (kg) = dài × rộng × cao (cm) / 6000, làm tròn HALF_UP đến 3 chữ số thập phân. Chưa có cước riêng theo m³.',
            ],
            'fetched_at' => now()->toIso8601String(),
        ];
    }

    public function estimate(array $data, ?string $group, ?int $customerId = null): array
    {
        $missing = [];
        $lines = [];
        $exchange = $this->exchange();
        $amountCny = null;
        if ($data['service_type'] === 'purchase') {
            $amountCny = $this->orders->multiplyCnyByQuantity((string) $data['product_price_cny'], (int) $data['quantity']);
            if ($exchange) {
                // Bound the integer conversion used by the existing order pricing engine.
                abort_if(BigDecimal::of($amountCny)->multipliedBy($exchange['rate'])->isGreaterThan('9000000000000'), 422, 'Giá trị quy đổi vượt giới hạn tính toán.');
                $lines[] = ['code' => 'goods', 'label' => 'Giá trị hàng hóa', 'amount_vnd' => $this->orders->convertCnyToVnd($amountCny, $exchange['rate'])];
            } else {
                $missing[] = 'Chưa có tỷ giá CNY/VND hợp lệ.';
            }
            $purchaseFee = app(\App\Services\Fees\PurchaseFeeService::class)->quote($exchange ? $this->orders->convertCnyToVnd($amountCny, $exchange['rate']) : null);
            if (isset($purchaseFee['final_amount_vnd'])) {
                $lines[] = ['code'=>'purchase_fee','label'=>$purchaseFee['calculation_method'] === 'progressive_tier' ? 'Phí mua hộ lũy tiến từng phần' : 'Phí mua hộ ('.$purchaseFee['percentage'].'%)','amount_vnd'=>$purchaseFee['final_amount_vnd']];
            } else { $missing[] = $purchaseFee['message']; }
            $missing[] = 'Ship nội địa Trung Quốc: xác nhận theo shop.';
        }
        $option = collect($this->options($group))->first(fn ($o) => $o['service_id'] == ($data['service_id'] ?? 0) && $o['route_id'] == ($data['route_id'] ?? 0) && $o['warehouse_id'] == ($data['warehouse_id'] ?? 0));
        $actual = CrossBorderWeight::kg($data['weight_kg']);
        $volume = CrossBorderWeight::volumetric($data);
        $weight = BigDecimal::max($actual, $volume);
        abort_if($weight->isGreaterThan('9999999.999'), 422, 'Cân tính phí vượt giới hạn nghiệp vụ.');
        $terms = null;
        if (! $option || ! $option['rate']) {
            $missing[] = $option['configuration_error'] ?? 'Vui lòng chọn phương thức vận chuyển và kho nhận, hoặc liên hệ để được báo cước.';
        } else {
            try {
                $fee = $this->rates->calculateCrossBorderFee($weight, (int) $data['service_id'], (int) $data['route_id'], [
                    'warehouse_id' => (int) $data['warehouse_id'], 'customer_type' => $group,
                ]);
                $lines[] = ['code' => 'freight', 'label' => 'Vận chuyển Trung Quốc – Việt Nam', 'amount_vnd' => $fee['shipping_fee']];
                $terms = $fee['rate_snapshot'];
            } catch (HttpException $e) {
                $missing[] = $e->getMessage();
            }
        }
        foreach ($data['additional_services'] ?? [] as $id) {
            $missing[] = ($id === 'inspection' ? 'Kiểm hàng' : 'Đóng kiện gỗ').': báo giá sau kiểm tra.';
        }
        $missing[] = 'Phụ phí tại kho (nếu có): báo sau kiểm tra.';
        $domestic = ['status'=>'pickup','customer_fee_vnd'=>0,'notice'=>'Nhận tại kho: không phát sinh chặng giao tận nhà.'];
        if ($data['delivery_method'] === 'delivery') {
            try {
                abort_if($option && (int)($data['domestic']['warehouse_id']??0)!==(int)$option['warehouse_id'],422,
                    'Kho giao nội địa phải khớp kho nhận của tuyến Trung Quốc – Việt Nam.');
                $domestic = app(DomesticDeliveryQuote::class)->quote($data['domestic'] ?? [], $customerId) + ['status'=>'quoted'];
                if ($domestic['customer_fee_vnd'] !== null) {
                    $lines[] = ['code'=>'domestic','label'=>'Giao hàng nội địa Việt Nam','amount_vnd'=>$domestic['customer_fee_vnd']];
                } else {
                    $missing[] = 'Giao nội địa: đã có báo giá GHN tham khảo; phí thu khách cần xác nhận.';
                }
            } catch (\Illuminate\Validation\ValidationException $error) {
                $domestic=['status'=>'incomplete','error'=>'Cần nhập đủ địa chỉ và cân nặng/kích thước từng kiện.','fields'=>$error->errors()];
                $missing[]=$domestic['error'];
            } catch (HttpException $error) {
                $domestic=['status'=>'unavailable','error'=>$error->getMessage()];
                $missing[]=$error->getMessage();
            }
        }
        return [
            'demo' => $this->isQaDemo(),
            'stage' => 'before_warehouse_measurement',
            'lines' => $lines, 'purchase_fee' => $purchaseFee ?? null, 'exchange_rate' => $data['service_type'] === 'purchase' ? $exchange : null,
            'product_total_cny' => $amountCny, 'actual_weight' => (string) $actual, 'volumetric_weight' => (string) $volume,
            'chargeable_weight' => (string) $weight, 'rate_terms' => $terms,
            'domestic' => $domestic,
            'shipping_total_vnd' => isset($terms) && ($domestic['status'] === 'pickup' || isset($domestic['carrier_fee_vnd']))
                ? collect($lines)->where('code','freight')->sum('amount_vnd') + ($domestic['carrier_fee_vnd']??0) : null,
            'shipping_total_source' => !empty($domestic['staging']) ? 'GHN Staging · báo giá thử nghiệm' : 'Cước dự kiến',
            'carrier_reference_total_vnd' => isset($domestic['carrier_fee_vnd']) && $domestic['customer_fee_vnd'] === null
                ? array_sum(array_column($lines,'amount_vnd')) + $domestic['carrier_fee_vnd'] : null,
            'known_total_vnd' => $lines ? array_sum(array_column($lines, 'amount_vnd')) : null,
            'total_vnd' => null, 'status' => 'partial', 'missing' => $missing,
            'calculated_at' => now()->toIso8601String(),
            'notice' => 'Báo giá tham khảo. Giá cuối cùng xác nhận theo cân đo, phí thực tế và chính sách tại thời điểm xử lý. Không tạo đơn hàng hoặc chứng từ.',
        ];
    }
}
