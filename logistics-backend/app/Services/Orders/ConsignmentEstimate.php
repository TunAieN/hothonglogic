<?php

namespace App\Services\Orders;

use App\Models\Customer;
use App\Services\Fees\QuantityFeeCalculator;
use App\Services\Shipping\CrossBorderWeight;
use App\Services\Shipping\ShippingRateService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Validator;

final class ConsignmentEstimate
{
    public function forOrder(\App\Models\Order $order, array $assembly): array
    {
        $detail = $order->consignmentDetail;
        $rows = [];
        $tasks = \App\Models\OrderServiceTask::whereIn('request_id', \App\Models\OrderServiceRequest::where('order_id', $order->id)->where('status', '!=', 'cancelled')->select('id'))->where('status', '!=', 'cancelled')->get();
        foreach ($assembly['packages'] ?? [] as $package) {
            $withService = $tasks->contains('cn_package_id', $package['id']);
            $stage = $package['freight_stage'] ?? ($withService ? 'final' : 'initial');
            $source = match ($stage) {
                'initial' => $package['intake'] ?? null,
                'after_wood' => $package['after_wood']?->toArray() ?? (isset($package['final']) ? $package['final']->toArray() : null),
                default => $package['final']?->toArray(),
            };
            if (! $source) return ['status' => 'blocked', 'reason' => 'Kiện #'.$package['id'].' chưa có thông số tính cước phù hợp.'];
            $source = collect($source)->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm'])->all();
            $rows[] = $source + ['item_quantity' => 1, 'cn_package_id' => $package['id'], 'measurement_stage' => $stage];
        }
        if (! $rows || ! $detail) return ['status' => 'blocked', 'reason' => 'Chưa có kiện và số đo thực nhận.'];
        try {
            $quote = $this->calculate($order->customer, ['cn_warehouse_id' => $detail->cn_warehouse_id, 'route_id' => $detail->route_id,
                'transport_service_id' => $detail->transport_service_id, 'packages' => $rows, 'service_ids' => []], ConsignmentPilot::financeHeld($order));
            foreach ($quote['packages'] as $i => &$package) $package += ['cn_package_id' => $rows[$i]['cn_package_id'], 'measurement_stage' => $rows[$i]['measurement_stage']];
            unset($package);
            return ['status' => 'estimated', 'quote' => $quote, 'notice' => 'Cước dự tính theo số đo thực tế và bảng cước hiện hành; không tạo nghĩa vụ thanh toán.'];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException|\DomainException|\Illuminate\Validation\ValidationException $exception) {
            return ['status' => 'blocked', 'reason' => $exception->getMessage()];
        }
    }

    public function calculate(Customer $customer, array $input, bool $pilot = false): array
    {
        $data = Validator::make($input, ['cn_warehouse_id' => 'required|integer|min:1', 'route_id' => 'required|integer|min:1', 'transport_service_id' => 'required|integer|min:1',
            'packages' => 'required|array|min:1|max:100', 'packages.*.weight_kg' => 'required|decimal:0,9|gt:0|max:100000',
            'packages.*.length_cm' => 'required|decimal:0,9|gt:0|max:10000', 'packages.*.width_cm' => 'required|decimal:0,9|gt:0|max:10000',
            'packages.*.height_cm' => 'required|decimal:0,9|gt:0|max:10000', 'packages.*.item_quantity' => 'required|integer|min:1|max:100000',
            'service_ids' => 'present|array|max:3', 'service_ids.*' => 'required|integer|distinct'])->validate();
        $offering = app(CrossBorderShipping::class)->offerings()->with('route')->where('route_id', $data['route_id'])->where('service_id', $data['transport_service_id'])
            ->whereHas('route', fn ($q) => $q->where('cn_warehouse_id', $data['cn_warehouse_id']))->first();
        abort_unless($offering && \App\Models\CnWarehouse::whereKey($data['cn_warehouse_id'])->where('status', 'active')
            ->when(! $pilot, fn ($query) => $query->where('consignment_enabled', true))->exists(), 422, 'Tuyến hoặc kho không tiếp nhận ký gửi.');
        if ($pilot) {
            ConsignmentPilot::assertChoice((int) $data['cn_warehouse_id'], (int) $offering->route_id, (int) $offering->service_id, (int) $offering->route->vn_warehouse_id);
        }
        $catalogue = collect($pilot ? (ValueAddedCatalogue::published() ?: ConsignmentPilot::rates()) : ValueAddedCatalogue::published())->keyBy('service_id');
        foreach ($data['service_ids'] as $id) abort_unless($catalogue->has($id), 409, 'Dịch vụ/bảng giá không còn khả dụng.');
        $calculator = app(QuantityFeeCalculator::class);
        $rows = [];
        foreach ($data['packages'] as $index => $package) {
            $actual = CrossBorderWeight::kg($package['weight_kg']);
            $volume = CrossBorderWeight::volumetric(['actual_length' => $package['length_cm'], 'actual_width' => $package['width_cm'], 'actual_height' => $package['height_cm']]);
            $quote = app(ShippingRateService::class)->calculateCrossBorderFee(BigDecimal::max($actual, $volume), (int) $data['transport_service_id'], (int) $data['route_id'],
                ['warehouse_id' => $offering->route->vn_warehouse_id, 'customer_type' => $customer->vip_group]);
            $services = [];
            foreach ($data['service_ids'] as $id) {
                $card = $catalogue[$id];
                $quantities = $calculator->measurements($package, (string) $card['rules']['volumetric_divisor'])
                    + ['item' => (string) $package['item_quantity'], 'package' => '1'];
                $calculation = $calculator->calculate($card['rules'], $quantities);
                $services[] = ['service_id' => $id, 'code' => $card['code'], 'name' => $card['name'], 'rate_card_id' => $card['rate_card_id'],
                    'version' => $card['version'], 'amount_vnd' => $calculation['amount_vnd'], 'calculation' => $calculation];
            }
            $rows[] = ['index' => $index + 1, 'actual_kg' => (string) $actual, 'volumetric_kg' => (string) $volume,
                'chargeable_kg' => (string) BigDecimal::max($actual, $volume), 'shipping_fee_vnd' => (int) $quote['shipping_fee'], 'rate_snapshot' => $quote['rate_snapshot'], 'services' => $services];
        }
        $shipping = array_sum(array_column($rows, 'shipping_fee_vnd'));
        $vas = array_sum(array_map(fn ($row) => array_sum(array_column($row['services'], 'amount_vnd')), $rows));
        return ['is_estimate' => true, 'packages' => $rows, 'shipping_total_vnd' => $shipping, 'services_total_vnd' => $vas,
            'estimated_total_vnd' => $shipping + $vas, 'notice' => 'Dự toán theo thông số bạn cung cấp; cước và phí thực tế được khóa sau tiếp nhận, thực hiện dịch vụ và cân đo. Phí giao nội địa/lưu kho chưa phát sinh không nằm trong dự toán.'];
    }
}
