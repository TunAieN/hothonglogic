<?php

namespace App\Services\Warehouses\China;

use App\Exceptions\CnPackageInputException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

final class DispatchProgress
{
    public const PACKING = ['packaging_type', 'transport_container_count', 'actual_batch_weight',
        'package_material_weight', 'actual_length', 'actual_width', 'actual_height'];

    public const TRANSPORT = ['shipping_type', 'carrier_name', 'transport_code', 'route_name', 'vehicle_plate',
        'driver_name', 'driver_phone', 'freight_cost', 'departed_at', 'expected_arrival_at'];

    public static function normalize(array $input): array
    {
        $rules = [
            'destination_warehouse_id' => 'nullable|integer|min:1',
            'packaging_type' => 'nullable|in:bag,carton,cardboard,wood',
            'transport_container_count' => 'nullable|integer|min:1|max:2147483647',
            'actual_batch_weight' => 'nullable|numeric|min:0.01|max:99999999.99',
            'package_material_weight' => 'nullable|numeric|min:0|max:99999999.99',
            'actual_length' => 'nullable|numeric|min:0.01|max:99999999.99',
            'actual_width' => 'nullable|numeric|min:0.01|max:99999999.99',
            'actual_height' => 'nullable|numeric|min:0.01|max:99999999.99',
            'shipping_type' => 'nullable|in:normal,fast',
            'carrier_name' => 'nullable|string|max:150',
            'transport_code' => 'nullable|string|max:100',
            'route_name' => 'nullable|string|max:150',
            'vehicle_plate' => 'nullable|string|max:50',
            'driver_name' => 'nullable|string|max:100',
            'driver_phone' => 'nullable|string|max:30',
            'freight_cost' => 'nullable|numeric|min:0|max:999999999999.99',
            'departed_at' => 'nullable|date_format:Y-m-d H:i:s',
            'expected_arrival_at' => 'nullable|date_format:Y-m-d H:i:s',
            'dispatch_note' => 'nullable|string|max:4000',
            'packing_confirmation_reason' => 'nullable|string|max:1000',
        ];
        $fields = array_fill_keys(array_keys($rules), null);
        foreach ($fields as $key => $_) {
            $value = $input[$key] ?? null;
            $fields[$key] = match (true) {
                $value instanceof \DateTimeInterface => Carbon::instance($value)->utc()->toDateTimeString(),
                is_string($value) => trim($value) === '' ? null : trim($value),
                default => $value,
            };
        }
        $validator = Validator::make($fields, $rules);
        if ($validator->fails()) {
            $field = $validator->errors()->keys()[0];
            throw new CnPackageInputException('Giá trị đã nhập không hợp lệ hoặc vượt giới hạn cho phép.', $field);
        }
        foreach (['actual_batch_weight', 'package_material_weight', 'actual_length', 'actual_width', 'actual_height', 'freight_cost'] as $key) {
            if ($fields[$key] !== null) {
                $fields[$key] = round((float) $fields[$key], 2);
            }
        }
        $fields['destination_warehouse_id'] = $fields['destination_warehouse_id'] === null ? null : (string) $fields['destination_warehouse_id'];
        $fields['transport_container_count'] = $fields['transport_container_count'] === null ? null : (int) $fields['transport_container_count'];
        $fields['package_material_weight'] ??= 0.0;
        self::checkPacking($fields, 0, false);
        self::checkTransport($fields, false);

        return $fields;
    }

    public static function checkPacking(array $fields, float $packageWeight, bool $complete = true): void
    {
        if ($complete && collect(self::PACKING)->contains(fn ($key) => ! isset($fields[$key]))) {
            throw new CnPackageInputException('Cần nhập đủ số liệu đóng gói trước khi tiếp tục.');
        }
        $weight = $fields['actual_batch_weight'];
        if ($weight !== null && $fields['package_material_weight'] >= $weight) {
            throw new CnPackageInputException('Khối lượng vật liệu đóng gói phải nhỏ hơn khối lượng thực tế của lô.', 'package_material_weight');
        }
        if ($weight !== null && $weight + 0.05 < $packageWeight) {
            throw new CnPackageInputException('Khối lượng lô nhỏ hơn tổng khối lượng các kiện.', 'actual_batch_weight');
        }
        if ($fields['actual_length'] !== null && $fields['actual_width'] !== null && $fields['actual_height'] !== null
            && $fields['actual_length'] * $fields['actual_width'] * $fields['actual_height'] / 1_000_000 > 99999999.9999) {
            throw new CnPackageInputException('Thể tích lô vượt giới hạn cho phép.', 'actual_length');
        }
    }

    public static function checkTransport(array $fields, bool $complete = true): void
    {
        if ($complete && collect(['shipping_type', 'carrier_name', 'departed_at', 'expected_arrival_at'])
            ->contains(fn ($key) => ! isset($fields[$key]))) {
            throw new CnPackageInputException('Cần nhập đủ thông tin vận chuyển trước khi tiếp tục.');
        }
        if ($fields['departed_at'] && Carbon::parse($fields['departed_at'], 'UTC')->isFuture()) {
            throw new CnPackageInputException('Thời gian xuất thực tế không được ở tương lai.', 'departed_at');
        }
        if ($fields['departed_at'] && $fields['expected_arrival_at'] && $fields['expected_arrival_at'] <= $fields['departed_at']) {
            throw new CnPackageInputException('Ngày đến dự kiến phải sau thời gian xuất kho.', 'expected_arrival_at');
        }
    }
}
