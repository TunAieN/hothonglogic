<?php

namespace App\Services\Orders;

use App\Models\CnWarehouse;
use Illuminate\Support\Arr;

final class ConsignmentWarehouseAddress
{
    public static function configured(CnWarehouse $warehouse): array
    {
        $value = json_decode($warehouse->getRawOriginal('consignment_address') ?? 'null', true);

        return is_array($value) ? $value : [];
    }

    public static function isLocalDemo(array $address): bool
    {
        return ($address['local_demo'] ?? false) === true || ($address['recipient'] ?? null) === 'VT-LOCAL-DEMO';
    }

    public static function localDemoStandardIntake(): bool
    {
        return config('consignment.enabled') === true && app(ConsignmentPilot::class)->mainDevelopmentInstance();
    }

    public static function directoryEntry(CnWarehouse $warehouse, string $customerCode, bool $pilot = false): array
    {
        $address = self::configured($warehouse);
        $demo = self::isLocalDemo($address);
        $complete = filled($customerCode) && filled($address['recipient'] ?? null)
            && filled($address['phone'] ?? null) && filled($address['address_zh'] ?? null);
        $enabled = $warehouse->status === 'active' && (bool) $warehouse->consignment_enabled;

        // The existing finance-held pilot continues to support declarations
        // without sharing an operational warehouse address.
        $visible = $demo ? ($pilot || self::localDemoStandardIntake()) : ! $pilot;
        $receiving = $enabled && $complete && $visible;
        $canDeclare = $receiving || ($pilot && ! $demo && $warehouse->status === 'active');
        $publicAddress = $receiving ? Arr::only($address, [
            'phone', 'province', 'city', 'district', 'ward', 'address_detail', 'address_zh',
            'address_vi', 'postal_code', 'instructions', 'working_hours',
        ]) + ['recipient' => 'VT-'.$customerCode] : [];

        return [
            'id' => $warehouse->id,
            'name' => $warehouse->name,
            'customer_code' => $customerCode,
            'address' => $publicAddress,
            'receiving_status' => $receiving ? 'receiving' : ($complete && ! $enabled &&  $visible ? 'paused' : 'unconfigured'),
            'can_declare' => $canDeclare,
            'local_demo' => $receiving && $demo,
        ];
    }
}
