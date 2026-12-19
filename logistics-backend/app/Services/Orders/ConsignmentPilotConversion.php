<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\OrderServiceChargeLine;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Services\Fees\ServiceChargeBilling;
use App\Services\Finance\FinancialCommandService;
use App\Services\Payments\ConsignmentShippingDeposit;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ConsignmentPilotConversion
{
    public const CONVERTED = 'consignment_legacy_hold_converted';

    public function preview(int $orderId): array
    {
        [$order, $detail, $packages, $requests, $tasks] = $this->load($orderId);

        return $this->assess($order, $detail, $packages, $requests, $tasks);
    }

    public function apply(int $orderId, int $actorId, string $expectedSha, string $approval): array
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        abort_unless(config('consignment.enabled') === true, 409, 'Chưa mở nghiệp vụ ký gửi chính thức.');
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $expectedSha)
            && hash_equals('APPROVE-CONSIGNMENT-LEGACY-CONVERSION '.$expectedSha, $approval), 422,
            'Cần phê duyệt đúng dấu vân tay hồ sơ chuyển đổi.');

        return DB::transaction(function () use ($orderId, $actorId, $expectedSha, $approval) {
            [$order, $detail, $packages, $requests, $tasks] = $this->load($orderId, lock: true);
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $detail->cn_warehouse_id);
            ConsignmentAccess::staff($actorId, 'payment_vouchers.update');

            $prior = AuditLog::where('entity_type', 'Order')->where('entity_id', $orderId)->where('action', self::CONVERTED)->first();
            if ($prior) {
                abort_unless(hash_equals($prior->after_data['plan_sha256'] ?? '', $expectedSha), 409,
                    'Đơn đã được chuyển đổi theo hồ sơ khác.');
                return ['converted' => false, 'audit_id' => $prior->id, 'line_ids' => $prior->after_data['line_ids']];
            }

            $plan = $this->assess($order, $detail, $packages, $requests, $tasks);
            abort_unless($plan['eligible'] && hash_equals($plan['sha256'], $expectedSha), 409,
                'Hồ sơ chuyển đổi đã thay đổi hoặc chưa đủ điều kiện. '.implode(' ', $plan['reasons']));

            $lineIds = $tasks->map(fn ($task) => app(ServiceChargeBilling::class)
                ->record($task, $requests->get($task->request_id))->id)->values()->all();
            $snapshot = $detail->warehouse_snapshot;
            $before = array_intersect_key($snapshot, array_flip(['finance_hold', 'finance_hold_reason', 'instructions']));
            unset($snapshot['finance_hold_reason'], $snapshot['instructions']);
            $snapshot['finance_hold'] = false;
            $detail->update(['warehouse_snapshot' => $snapshot]);

            $state = app(ConsignmentReadiness::class)->inspect($order->fresh());
            abort_unless($state['ready_for_dispatch'], 409, implode(' ', $state['reasons']));
            $audit = AuditLog::create(['user_id' => $actorId, 'action' => self::CONVERTED, 'entity_type' => 'Order',
                'entity_id' => $orderId, 'before_data' => $before,
                'after_data' => ['finance_hold' => false, 'plan_sha256' => $expectedSha, 'owner_approval' => $approval,
                    'task_ids' => $tasks->keys()->values()->all(), 'line_ids' => $lineIds,
                    'amount_vnd' => $plan['total_vnd'], 'policy' => 'settlement_only_v1'],
                'created_at' => now()]);

            return ['converted' => true, 'audit_id' => $audit->id, 'line_ids' => $lineIds];
        }, 3);
    }

    private function load(int $orderId, bool $lock = false): array
    {
        // Same order lock used by package completion and billing. No external actions in the transaction.
        $order = Order::when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($orderId);
        abort_unless($order->service_order_kind === 'consignment', 422, 'Chỉ áp dụng cho đơn ký gửi.');
        $detail = OrderConsignmentDetail::where('order_id', $orderId)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        $packages = CnPackage::where('order_id', $orderId)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $requests = OrderServiceRequest::where('order_id', $orderId)->where('status', '!=', 'cancelled')
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $tasks = OrderServiceTask::whereIn('request_id', $requests->keys())->where('status', '!=', 'cancelled')
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');

        return [$order, $detail, $packages, $requests, $tasks];
    }

    private function assess(Order $order, OrderConsignmentDetail $detail, Collection $packages, Collection $requests, Collection $tasks): array
    {
        $snapshot = $detail->warehouse_snapshot ?? [];
        $creation = AuditLog::where('entity_type', 'Order')->where('entity_id', $order->id)
            ->where('action', 'consignment_created')->oldest('id')->first();
        $reasons = [];
        $knownReason = ($snapshot['finance_hold_reason'] ?? null) === ConsignmentPilot::HOLD_REASON
            || (! array_key_exists('finance_hold_reason', $snapshot)
                && ($snapshot['instructions'] ?? null) === ConsignmentPilot::LEGACY_HOLD_INSTRUCTIONS);
        if (($snapshot['finance_hold'] ?? null) !== true || ! $knownReason || ConsignmentPilot::archived($order)
            || ($creation?->after_data['finance_hold'] ?? null) !== true
            || ($creation?->after_data['request_hash'] ?? null) !== $detail->request_hash) {
            $reasons[] = 'Không chứng minh được nguồn gốc khóa tiếp nhận cũ.';
        }
        foreach ($snapshot as $key => $value) {
            if (filled($value) && ! in_array($key, ['finance_hold', 'finance_hold_reason'], true)
                && (str_contains(strtolower($key), 'hold') || in_array($key, ['risk_flags', 'dispute', 'discrepancy'], true))) {
                $reasons[] = 'Có khóa hoặc dấu hiệu rủi ro khác cần xử lý riêng.';
                break;
            }
        }
        if (! in_array($order->status, ['waiting_cn_warehouse', 'receiving'], true) || ! ConsignmentShippingDeposit::settlementOnly($detail)
            || $detail->shipping_deposit_voucher_id || $detail->confirmed_scope_hash || $order->paymentVouchers()->exists()) {
            $reasons[] = 'Đơn có chứng từ tài chính, phạm vi đã khóa hoặc trạng thái không phù hợp; cần đối soát riêng.';
        }
        if (DB::table('support_cases')->where('order_id', $order->id)
            ->whereNotIn('status', ['closed', 'resolved', 'rejected'])->exists()
            || DB::table('cn_batch_packages')->whereIn('cn_package_id', $packages->modelKeys())->exists()
            || $packages->contains(fn ($package) => $package->vnPackages()->exists())) {
            $reasons[] = 'Đơn có hồ sơ chưa xử lý, đã vào lô hoặc đã nhập kho Việt Nam.';
        }
        $selection = $order->crossBorderSelection()->first();
        if ($selection?->status !== 'confirmed' || ! app(CrossBorderShipping::class)->offerings()
            ->where('route_id', $detail->route_id)->where('service_id', $detail->transport_service_id)->exists()
            || $packages->contains(fn ($package) =>
                (int) $package->cross_border_service_id !== (int) $detail->transport_service_id
                || (int) ($package->service_snapshot['selection_id'] ?? 0) !== (int) $selection?->id
                || (int) ($package->service_snapshot['selection_version'] ?? 0) !== (int) $selection?->version
                || (int) ($package->service_snapshot['route_id'] ?? 0) !== (int) $detail->route_id
                || (int) ($package->service_snapshot['vn_warehouse_id'] ?? 0) !== (int) $detail->vn_warehouse_id)) {
            $reasons[] = 'Tuyến, kho đích hoặc phương thức chưa được xác nhận đồng nhất.';
        }
        $readiness = app(ConsignmentReadiness::class)->inspect($order);
        array_push($reasons, ...array_diff($readiness['reasons'], [ConsignmentReadiness::HOLD_REASON], $readiness['dispatch_fee_reasons']));

        $currentLines = OrderServiceChargeLine::with('charge')->whereIn('service_task_id', $tasks->keys())->get()->keyBy('service_task_id');
        $proofs = [];
        foreach ($tasks as $task) {
            $request = $requests->get($task->request_id);
            $result = $task->calculation_snapshot ?? [];
            $line = $currentLines->get($task->id);
            if (! $packages->contains('id', $task->cn_package_id)
                || $task->status !== 'completed' || $task->amount_vnd === null || (int) $task->amount_vnd < 0
                || ! $task->completed_at || ! $task->evidence || ! $request->accepted_at
                || (int) ($result['price']['service_id'] ?? 0) !== (int) $request->service_id
                || ($result['price']['code'] ?? null) !== ($request->price_snapshot['code'] ?? null)
                || ! array_key_exists('amount_vnd', $result) || (int) $result['amount_vnd'] !== (int) $task->amount_vnd
                || ! $this->matchesLine($line, $task, $request)) {
                $reasons[] = 'Kết quả hoặc nguồn phí dịch vụ của kiện #'.$task->cn_package_id.' chưa đủ bằng chứng.';
            }
            $proofs[] = ['id' => $task->id, 'package_id' => $task->cn_package_id, 'amount_vnd' => $task->amount_vnd,
                'evidence_sha256' => FinancialCommandService::hash([$result, $task->evidence, $request->price_snapshot,
                    $request->accepted_at?->toIso8601String(), $task->performed_by, $task->completed_at?->toIso8601String()]),
                'existing_line_id' => $line?->id];
        }

        $plan = ['order_id' => $order->id, 'creation_audit_id' => $creation?->id,
            'warehouse_snapshot_sha256' => FinancialCommandService::hash($snapshot),
            'package_ids' => $packages->modelKeys(), 'selection_id' => $selection?->id, 'selection_version' => $selection?->version,
            'processing_fingerprints' => array_column($readiness['assembly']['packages'], 'fingerprint', 'id'),
            'tasks' => $proofs, 'total_vnd' => (int) $tasks->sum('amount_vnd'),
            'eligible' => $reasons === [], 'reasons' => array_values(array_unique($reasons))];

        return $plan + ['sha256' => FinancialCommandService::hash($plan)];
    }

    private function matchesLine(?OrderServiceChargeLine $line, OrderServiceTask $task, OrderServiceRequest $request): bool
    {
        return ! $line || (! $line->active_voucher_item_id
            && (int) $line->cn_package_id === (int) $task->cn_package_id
            && (int) $line->amount_vnd === (int) $task->amount_vnd
            && (int) $line->charge->order_id === (int) $request->order_id
            && (int) $line->charge->service_id === (int) $request->service_id
            && FinancialCommandService::hash($line->calculation_snapshot) === FinancialCommandService::hash($task->calculation_snapshot));
    }
}
