<?php

namespace App\Services\Fees;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\CustomerAccount;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceChargeLine;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Services\Finance\FinancialCommandService;
use App\Services\Orders\ConsignmentAccess;
use App\Services\Orders\ConsignmentPilot;
use App\Services\Orders\ConsignmentScope;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ConsignmentPriceConsent
{
    private const EVENTS = ['vas_fee_offer_sent', 'vas_fee_offer_accepted', 'vas_fee_offer_rejected'];
    private const DIMENSIONS = ['weight_kg', 'length_cm', 'width_cm', 'height_cm'];

    public function __construct(private ValueAddedService $fees, private QuantityFeeCalculator $calculator) {}

    public function adminView(Order $order, OrderServiceRequest $request, OrderServiceTask $task, int $actorId): ?array
    {
        if (($request->price_snapshot['code'] ?? null) !== 'WOOD_PACKING' || ! ConsignmentPilot::financeHeld($order)) return null;
        $latest = $this->latest($task);
        $package = CnPackage::find($task->cn_package_id);
        if ($package && ConsignmentPilot::canRecordWarehouseWork($order, $package, $actorId)) {
            $quote = $this->prepare($order, $request, $task, $package, false);
            if ($quote && (! $latest || $latest->after_data['fingerprint'] !== $quote['fingerprint'])) {
                return $this->publicData($quote + ['status' => 'draft']) + ['fingerprint' => $quote['fingerprint']];
            }
        }

        return $latest ? $this->publicData($latest->after_data) + [
            'staff' => $latest->user?->name ?? $latest->after_data['staff'] ?? null,
            'sent_at' => $latest->after_data['sent_at'],
        ] : null;
    }

    public function adminHistory(array $taskIds): \Illuminate\Support\Collection
    {
        return AuditLog::where('entity_type', 'OrderServiceTask')->whereIn('entity_id', $taskIds)
            ->whereIn('action', self::EVENTS)->with('user:id,name')->orderByDesc('id')->get()
            ->groupBy('entity_id')->map(fn ($events) => $events->map(fn ($event) => [
                'id' => $event->id,
                'status' => match ($event->action) {
                    'vas_fee_offer_accepted' => 'accepted',
                    'vas_fee_offer_rejected' => 'rejected',
                    default => 'sent',
                },
                'at' => $event->created_at,
                'staff' => $event->user?->name ?? $event->after_data['staff'] ?? null,
                'basis' => $event->after_data['new_basis'] ?? null,
                'amount_vnd' => $event->after_data['amount_vnd'] ?? null,
                'response_reason' => $event->after_data['response_reason'] ?? null,
            ])->values());
    }

    public function customerViews(Order $order): array
    {
        if (! ConsignmentPilot::financeHeld($order)) return [];
        $tasks = OrderServiceTask::whereIn('request_id', OrderServiceRequest::where('order_id', $order->id)->select('id'))->pluck('id');
        return AuditLog::where('entity_type', 'OrderServiceTask')->whereIn('action', self::EVENTS)
            ->whereIn('entity_id', $tasks)->latest('id')->get()->unique('entity_id')
            ->map(fn (AuditLog $row) => $this->publicData($row->after_data))->values()->all();
    }

    public function send(int $taskId, int $actorId, string $fingerprint): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        return $this->withTask($taskId, function ($order, $request, $task, $package) use ($actorId, $fingerprint) {
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
            abort_unless(ConsignmentPilot::canRecordWarehouseWork($order, $package, $actorId), 403, 'Bạn chưa được cấp quyền xử lý kiện tại kho.');
            $quote = $this->prepare($order, $request, $task, $package, true);
            abort_unless($quote, 409, 'Dịch vụ chưa đủ điều kiện gửi xác nhận chi phí.');
            abort_unless(hash_equals($quote['fingerprint'], $fingerprint), 409, 'Số tiền đề xuất đã thay đổi. Vui lòng tải lại chi tiết kiện.');
            $latest = $this->latest($task);
            if ($latest && $latest->after_data['fingerprint'] === $quote['fingerprint']) return $this->publicData($latest->after_data);

            $record = $quote + ['token' => (string) Str::uuid(), 'status' => 'pending',
                'staff' => \App\Models\User::findOrFail($actorId)->name, 'sent_at' => now()->toIso8601String()];
            $this->record($task, self::EVENTS[0], $record, $actorId);

            return $this->publicData($record);
        });
    }

    public function decide(int $taskId, CustomerAccount $account, string $token, string $decision, ?string $reason): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        return $this->withTask($taskId, function ($order, $request, $task, $package) use ($account, $token, $decision, $reason) {
            abort_unless((int) $account->customer_id === (int) $order->customer_id && $order->service_order_kind === 'consignment', 404);
            $latest = $this->latest($task);
            abort_unless($latest && hash_equals($latest->after_data['token'], $token), 409, 'Yêu cầu đã thay đổi. Vui lòng tải lại chi tiết đơn.');
            $record = $latest->after_data;
            $status = $decision === 'accept' ? 'accepted' : 'rejected';
            if ($record['status'] === $status) return $this->publicData($record);
            abort_unless($record['status'] === 'pending' && ConsignmentPilot::financeHeld($order), 409, 'Yêu cầu này đã được xử lý.');
            $quote = $this->prepare($order, $request, $task, $package, true);
            abort_unless($quote && hash_equals($record['fingerprint'], $quote['fingerprint']), 409, 'Thông số hoặc bảng giá đã thay đổi. Kho cần gửi yêu cầu mới.');
            if ($status === 'accepted') {
                $this->fees->applyCustomerHeldPriceConsent($task, $request, $order, $account, $record);
            } else {
                abort_unless(mb_strlen(trim((string) $reason)) >= 5, 422, 'Vui lòng nhập lý do cần hỗ trợ.');
                $case = app(\App\Services\Support\SupportCaseService::class)->create([
                    'idempotency_key' => $token, 'type' => 'support', 'category' => 'fee_dispute',
                    'title' => 'Xác nhận chi phí đóng gỗ cho kiện '.Str::limit($package->tracking_number, 120),
                    'description' => 'Khách cần làm rõ chi phí đóng gỗ. '.trim($reason), 'order_id' => $order->id,
                    'request_context' => ['fee_component' => 'service'],
                ], null, (int) $order->customer_id, (int) $account->id);
                $record['support_case_id'] = $case->id;
                $record['support_case_code'] = $case->code;
            }
            $record['status'] = $status;
            $record['decided_at'] = now()->toIso8601String();
            $record['customer_account_id'] = $account->id;
            $record['response_reason'] = $status === 'rejected' ? trim($reason) : null;
            $this->record($task, $status === 'accepted' ? self::EVENTS[1] : self::EVENTS[2], $record);

            return $this->publicData($record);
        });
    }

    private function withTask(int $taskId, callable $work): array
    {
        $hint = OrderServiceTask::findOrFail($taskId);
        $orderId = OrderServiceRequest::findOrFail($hint->request_id)->order_id;
        return DB::transaction(function () use ($hint, $orderId, $work) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $request = OrderServiceRequest::where('order_id', $orderId)->lockForUpdate()->findOrFail($hint->request_id);
            $task = OrderServiceTask::where('request_id', $request->id)->lockForUpdate()->findOrFail($hint->id);
            $package = CnPackage::where('order_id', $orderId)->lockForUpdate()->findOrFail($task->cn_package_id);

            return $work($order, $request, $task, $package);
        }, 3);
    }

    private function prepare(Order $order, OrderServiceRequest $request, OrderServiceTask $task, CnPackage $package, bool $lock): ?array
    {
        $old = $request->price_snapshot;
        if (! ConsignmentPilot::financeHeld($order) || ConsignmentPilot::archived($order)
            || in_array($order->status, ['cancelled','completed','shipped','delivered'], true)
            || $request->status !== 'requested' || ($old['code'] ?? null) !== 'WOOD_PACKING'
            || ($old['rules']['measurement_basis'] ?? null) !== 'before_each_service'
            || $task->status !== 'in_progress' || $task->amount_vnd !== null || $task->confirmed_cost_vnd !== null
            || empty($task->calculation_snapshot['warehouse_only_finance_pending'])
            || empty($task->calculation_snapshot['work_confirmed_at']) || empty($task->evidence)
            || $package->batchPackages()->exists() || OrderServiceChargeLine::where('service_task_id', $task->id)->exists()) return null;

        if ($lock) ConsignmentScope::assertUnfunded($order->id);
        $shock = OrderServiceTask::where('cn_package_id', $package->id)->where('status', 'completed')
            ->whereIn('request_id', OrderServiceRequest::where('order_id', $order->id)
                ->where('status', 'requested')->where('price_snapshot->code', 'SHOCK_PROTECTION')->select('id'))->first();
        if (! $shock || CnPackageMeasurement::where('cn_package_id', $package->id)
            ->where('service_task_id', $shock->id)->where('stage', 'after_shock')->exists()) return null;

        $measure = CnPackageMeasurement::where('cn_package_id', $package->id)->where('stage', 'initial')->oldest('id')->first();
        if (! $measure) return null;
        if ($lock) {
            DB::table('fee_services')->where('id', $request->service_id)->lockForUpdate()->first();
        }
        $offer = collect($this->fees->catalogue())->first(fn ($row) => (int) $row['service_id'] === (int) $request->service_id);
        if (($offer['rules']['measurement_basis'] ?? null) !== 'initial'
            || ($offer['pricing_policy'] ?? null) !== 'wood_max_kg_m3_v1'
            || count($offer['paired_prices'] ?? []) !== 2) return null;
        $cards = FeeRateCard::whereIn('id', array_column($offer['paired_prices'], 'rate_card_id'))->get();
        if ($cards->count() !== 2 || $cards->contains(fn ($card) => ! $card->approved_at || $card->approved_at->isFuture())) return null;

        $input = $measure->only(self::DIMENSIONS);
        $calculation = $this->calculator->calculate($offer['rules'], ['package'=>'1'] + $this->calculator->measurements($input, $offer['rules']['volumetric_divisor']));
        $amount = (int) $calculation['amount_vnd'];
        $known = (int) OrderServiceTask::where('status', 'completed')
            ->whereIn('request_id', OrderServiceRequest::where('order_id', $order->id)->where('status', 'requested')->select('id'))->sum('amount_vnd');
        $quote = ['task_id'=>$task->id, 'tracking'=>$package->tracking_number, 'service'=>'Đóng gỗ',
            'old_basis'=>'Thông số sau bọc chống sốc', 'new_basis'=>'Thông số nhập kho ban đầu',
            'reason'=>'Thỏa thuận trước cần số đo sau chống sốc. Phương án này dùng số đo nhập kho đã ghi nhận.',
            'measurement'=>$input, 'amount_vnd'=>$amount, 'total_vnd'=>$known + $amount,
            'photos'=>array_map(fn ($i) => '/customer-portal/value-added-tasks/'.$task->id.'/evidence/'.$i, array_keys($task->evidence)),
            'offer'=>$offer, 'before'=>$request->only(['rate_card_id','price_snapshot','accepted_at','consent_evidence']),
            'measurement_id'=>$measure->id, 'work_hash'=>$task->calculation_snapshot['work_hash'] ?? null];
        $quote['fingerprint'] = FinancialCommandService::hash($quote + ['evidence'=>$task->evidence]);

        return $quote;
    }

    private function latest(OrderServiceTask $task): ?AuditLog
    {
        return AuditLog::where('entity_type', 'OrderServiceTask')->where('entity_id', $task->id)
            ->whereIn('action', self::EVENTS)->latest('id')->first();
    }

    private function publicData(array $record): array
    {
        return Arr::only($record, ['task_id','tracking','service','old_basis','new_basis','reason','measurement','amount_vnd',
            'total_vnd','photos','token','status','sent_at','decided_at','response_reason','support_case_id','support_case_code']);
    }

    private function record(OrderServiceTask $task, string $action, array $record, ?int $staff = null): void
    {
        AuditLog::create(['user_id'=>$staff, 'action'=>$action, 'entity_type'=>'OrderServiceTask',
            'entity_id'=>$task->id, 'after_data'=>$record, 'created_at'=>now()]);
    }
}
