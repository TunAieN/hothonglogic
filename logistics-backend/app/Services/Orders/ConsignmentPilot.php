<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CustomerAccount;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Services\Fees\QuantityFeeCalculator;
use Illuminate\Support\Facades\DB;

final class ConsignmentPilot
{
    public const WAREHOUSE_WORK_APPROVED = 'consignment_pilot_warehouse_work_approved';
    public const PREFIX = 'KG-UAT-';
    public const RATE_PREFIX = '[UAT MAIN 2026-12-14] ';
    public const LEGACY_HOLD_INSTRUCTIONS = 'Đơn ký gửi trong phạm vi phát triển chưa được lập nghĩa vụ tài chính.';
    public const HOLD_REASON = 'pilot_settlement_rollout';
    public const MESSAGE = ConsignmentReadiness::HOLD_REASON;
    public const LEGACY_MESSAGE = 'Khai báo thử đã đóng theo cơ chế cũ trước khi tiếp nhận tại kho.';

    public static function customer(?CustomerAccount $account): bool
    {
        $pilot = config('consignment.pilot', []);
        if (! $account || ($pilot['enabled'] ?? false) !== true
            || (int) $account->id !== ($pilot['account_id'] ?? null)
            || (int) $account->customer_id !== ($pilot['customer_id'] ?? null)) {
            return false;
        }
        return app(self::class)->mainDevelopmentInstance();
    }

    public function mainDevelopmentInstance(): bool
    {
        if (! app()->environment('local')) return false;
        $db = DB::selectOne('SELECT DATABASE() db, @@port port, @@server_uuid uuid');

        return $db->db === 'logistics_system' && (int) $db->port === 3310
            && $db->uuid === '00000000-0000-0000-0000-000000000000';
    }

    public static function order(Order $order): bool
    {
        return self::archived($order) || self::financeHeld($order);
    }

    public static function archived(Order $order): bool
    {
        return str_starts_with((string) $order->order_code, self::PREFIX);
    }

    public static function financeHeld(Order $order): bool
    {
        return $order->service_order_kind === 'consignment'
            && ($order->consignmentDetail?->warehouse_snapshot['finance_hold'] ?? false) === true;
    }

    public static function warehouseWorkApproval(Order $order, CnPackage $package, int $actorId): ?AuditLog
    {
        $pilot = config('consignment.pilot', []);
        if (! self::financeHeld($order) || self::archived($order) || ($pilot['enabled'] ?? false) !== true
            || $actorId !== ($pilot['staff_id'] ?? null) || (int) $order->customer_id !== ($pilot['customer_id'] ?? null)
            || (int) $package->order_id !== (int) $order->id
            || (int) $package->warehouse_id !== ($pilot['cn_warehouse_id'] ?? null)
            || (int) $order->consignmentDetail->cn_warehouse_id !== (int) $package->warehouse_id
            || in_array($order->status, ['cancelled', 'shipped', 'delivered', 'completed'], true)) {
            return null;
        }

        $approval = AuditLog::where('action', self::WAREHOUSE_WORK_APPROVED)
            ->where('entity_type', 'CnPackage')->where('entity_id', $package->id)->latest('id')->first();
        $scope = $approval?->after_data;
        if (($scope['order_id'] ?? null) !== (int) $order->id
            || ($scope['warehouse_id'] ?? null) !== (int) $package->warehouse_id
            || ($scope['actor_id'] ?? null) !== $actorId
            || ($scope['warehouse_work_only'] ?? null) !== true
            || blank($scope['approval_reference'] ?? null)) {
            return null;
        }

        return app(self::class)->mainDevelopmentInstance() || app()->environment('testing') ? $approval : null;
    }

    public static function canRecordWarehouseWork(Order $order, CnPackage $package, int $actorId): bool
    {
        if (self::warehouseWorkApproval($order, $package, $actorId)) return true;

        $pilot = config('consignment.pilot', []);
        if (! self::financeHeld($order) || self::archived($order) || ($pilot['enabled'] ?? false) !== true
            || (int) $order->customer_id !== ($pilot['customer_id'] ?? null)
            || (int) $package->order_id !== (int) $order->id
            || (int) $package->warehouse_id !== ($pilot['cn_warehouse_id'] ?? null)
            || (int) $order->consignmentDetail->cn_warehouse_id !== (int) $package->warehouse_id
            || ! $package->received_at || $package->status !== 'matched'
            || in_array($order->status, ['cancelled', 'shipped', 'delivered', 'completed'], true)
            || ! app(self::class)->mainDevelopmentInstance()) return false;

        try {
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() === 403) return false;
            throw $exception;
        }

        return true;
    }

    public static function assertChoice(int $warehouse, int $route, int $service, int $destination): void
    {
        abort_unless($warehouse === config('consignment.pilot.cn_warehouse_id')
            && $route === config('consignment.pilot.route_id')
            && $destination === config('consignment.pilot.vn_warehouse_id')
            && in_array($service, config('consignment.pilot.service_ids', []), true),
            422, 'Chọn kho, tuyến và phương thức đã mở riêng cho đợt thử ký gửi.');
    }

    public static function rates(): array
    {
        $ids = config('consignment.pilot.rate_cards', []);
        $hashes = config('consignment.pilot.rate_rule_hashes', []);
        return FeeRateCard::whereIn('id', array_values($ids))->where('status', 'draft')->get()
            ->map(function (FeeRateCard $card) use ($ids, $hashes) {
                $service = DB::table('fee_services')->where('id', $card->service_id)->where('is_active', true)->first();
                $rules = $card->getRawOriginal('quantity_rules');
                if (! $service || ! in_array($service->code, ValueAddedCatalogue::OFFERED, true)
                    || (int) $card->id !== ($ids[$service->code] ?? null)
                    || ! str_starts_with($card->name, self::RATE_PREFIX) || ! is_string($rules)
                    || ! hash_equals($hashes[$card->id] ?? '', hash('sha256', $rules))) {
                    return null;
                }
                $decoded = json_decode($rules, true, flags: JSON_THROW_ON_ERROR);
                app(QuantityFeeCalculator::class)->validate($decoded);

                return ['service_id' => (int) $service->id, 'code' => $service->code,
                    'name' => $service->name, 'description' => 'Bảng giá dự toán nội bộ, chưa dùng để thu phí.',
                    'rate_card_id' => (int) $card->id, 'version' => $card->version, 'rules' => $decoded];
            })->filter()->values()->all();
    }
}
