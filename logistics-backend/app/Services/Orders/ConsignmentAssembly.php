<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ConsignmentAssembly
{
    public const COMPLETED = 'consignment_package_processing_completed';

    public static function intake(CnPackage $package): array
    {
        return ['weight_kg' => $package->weight, 'length_cm' => $package->actual_length,
            'width_cm' => $package->actual_width, 'height_cm' => $package->actual_height];
    }

    public static function validDimensions(array $values): bool
    {
        foreach (['weight_kg', 'length_cm', 'width_cm', 'height_cm'] as $field) {
            if (! is_numeric($values[$field] ?? null) || (float) $values[$field] <= 0) return false;
        }
        return true;
    }

    public function inspect(Order $order, Collection $packages, Collection $verifications, Collection $requests, Collection $measurements, ?array $loaded = null): array
    {
        $trackings = $loaded['trackings'] ?? $order->orderTrackings()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))
            ->with('trackingItems.orderItem')->orderBy('id')->get();
        $cases = $loaded['cases'] ?? DB::table('support_cases')->where('order_id', $order->id)->whereIn('type', ['cancel', 'cn_warehouse'])
            ->get(['cn_package_id', 'status', 'type']);
        $openCases = $cases->whereNotIn('status', ['closed', 'resolved', 'rejected']);
        $completion = $loaded['completion'] ?? AuditLog::where('action', self::COMPLETED)->where('entity_type', 'CnPackage')
            ->whereIn('entity_id', $packages->modelKeys())->orderByDesc('id')->get()->unique('entity_id')->keyBy('entity_id');
        $detail = $order->consignmentDetail;
        $warehouse = $detail?->cn_warehouse_id;
        $alreadyLocked = $detail && filled($detail->confirmed_scope_hash) && app(ConsignmentScope::class)->matchesConfirmed($detail);
        $codes = $requests->mapWithKeys(fn ($request) => [$request->id => $request->price_snapshot['code'] ?? null]);
        $results = [];
        foreach ($packages as $package) {
            if (! $package->received_at || $package->status === 'cancelled') continue;
            $history = $measurements->get($package->id, collect())->sortBy(fn ($m) => [$m->measured_at->format('Y-m-d H:i:s.u'), $m->stage === 'final' ? 1 : 0, $m->id])->values();
            $initial = $history->firstWhere('stage', 'initial');
            $final = $history->last(fn ($row) => $row->stage === 'final');
            $intake = $initial?->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm', 'volume_m3', 'volumetric_kg', 'chargeable_kg'])
                ?? (self::intake($package) + ['volume_m3' => $package->volume, 'volumetric_kg' => $package->volumetric_weight, 'chargeable_kg' => $package->chargeable_weight]);
            $verification = $verifications->get($package->id);
            $actual = $package->packageItems->groupBy('order_item_id')->map(fn ($items) => (int) $items->sum('quantity'))->sortKeys()->all();
            $verified = $verification ? json_decode($verification->verified_items, true, flags: JSON_THROW_ON_ERROR) : [];
            ksort($verified);
            $linked = $trackings->firstWhere('id', $package->order_tracking_id);
            $expected = $linked?->trackingItems->pluck('quantity', 'order_item_id')->map(fn ($n) => (int) $n)->all() ?? [];
            $valid = $verification?->status === 'verified' && $actual === $verified && $verified !== []
                && (int) $package->warehouse_id === (int) $warehouse && $package->status === 'matched';
            $damageUnresolved = $package->package_condition === 'damaged' && ! $cases->where('type', 'cn_warehouse')
                ->where('cn_package_id', $package->id)->whereIn('status', ['closed', 'resolved'])->count();
            $issue = $damageUnresolved || $openCases->contains(fn ($case) => ! $case->cn_package_id || (int) $case->cn_package_id === (int) $package->id)
                || ($trackings->isNotEmpty() && (! $linked || collect($verified)->contains(fn ($qty, $id) => $qty > ($expected[$id] ?? 0))));
            $tasks = $requests->flatMap->tasks->where('cn_package_id', $package->id)->values();
            $awaitsWork = fn ($task) => ! in_array($task->status, ['completed', 'cancelled'], true)
                && empty($task->calculation_snapshot['work_confirmed_at']);
            $pending = $tasks->contains($awaitsWork);
            $woodWaitsForShock = $tasks->contains(fn ($task) => $codes->get($task->request_id) === 'SHOCK_PROTECTION' && $awaitsWork($task));
            $issue = $issue || $tasks->contains('status', 'incident');
            $changedShape = $tasks->contains(fn ($task) => in_array($codes->get($task->request_id), ['WOOD_PACKING', 'SHOCK_PROTECTION'], true)
                && ($task->status !== 'cancelled' || ! empty($task->calculation_snapshot['work_confirmed_at'])))
                || $history->contains(fn ($row) => in_array($row->stage, ['after_wood', 'after_shock'], true));
            $wood = $tasks->first(fn ($task) => $codes->get($task->request_id) === 'WOOD_PACKING' && $task->status !== 'cancelled');
            $woodWork = $wood?->calculation_snapshot['work_confirmed_at'] ?? $wood?->completed_at;
            $afterWood = $woodWork ? $history->last(fn ($row) => $row->stage === 'after_wood'
                && (int) $row->service_task_id === (int) $wood->id && $row->measured_at->gte($woodWork)) : null;
            $separateWork = (bool) $package->order_tracking_id;
            $needsMeasurement = $wood ? ! $afterWood : $changedShape;
            $validFinal = $final && self::validDimensions($final->only(['weight_kg', 'length_cm', 'width_cm', 'height_cm']))
                && ! $tasks->contains(function ($task) use ($final) {
                    $work = $task->calculation_snapshot['work_confirmed_at'] ?? $task->completed_at;
                    if (! empty($task->calculation_snapshot['warehouse_only_finance_pending'])) {
                        return (int) $final->id <= (int) ($task->calculation_snapshot['measurement_floor_id'] ?? PHP_INT_MAX);
                    }
                    return $work && \Carbon\Carbon::parse($work)->gt($final->measured_at)
                        && (int) ($task->calculation_snapshot['measurement_id'] ?? 0) !== (int) $final->id;
                });
            $fingerprint = hash('sha256', json_encode([$package->order_tracking_id, $package->received_at, $verified,
                $final?->id, self::intake($package), $tasks->map(fn ($task) => [$task->id, $task->status])], JSON_THROW_ON_ERROR));
            // Pricing alone must not erase an already recorded physical completion.
            $priorPhysicalFingerprint = hash('sha256', json_encode([$package->order_tracking_id, $package->received_at, $verified,
                $final?->id, self::intake($package), $tasks->map(fn ($task) => [$task->id,
                    $task->status === 'completed' && ! empty($task->calculation_snapshot['calculation_only_finance_held']) ? 'in_progress' : $task->status])], JSON_THROW_ON_ERROR));
            $finished = $valid && ! $pending && ! $issue && $validFinal
                && (($completion->get($package->id)?->after_data['fingerprint'] ?? null) === $fingerprint
                    || ($completion->get($package->id)?->after_data['fingerprint'] ?? null) === $priorPhysicalFingerprint
                    || $trackings->isEmpty() || $alreadyLocked);
            $status = match (true) {
                $issue => 'incident', ! $valid => 'verify', $pending => 'service', $finished => 'done',
                $needsMeasurement && ! $validFinal => 'measure',
                ! $validFinal && ! self::validDimensions($intake) => 'intake_missing', default => 'finish',
            };
            $results[$package->id] = ['id' => $package->id, 'tracking_id' => $package->order_tracking_id,
                'code' => $package->tracking_number, 'status' => $status, 'expected' => $expected,
                'actual' => $actual, 'verified' => $valid ? $verified : [], 'verification' => $valid ? $verification : null,
                'intake' => $intake, 'received_at' => $package->received_at, 'receiver' => $package->receiver_name,
                'final' => $validFinal ? $final : null, 'needs_measurement' => $needsMeasurement || ! self::validDimensions($intake),
                'uses_receiving_measurements' => $separateWork, 'wood_task_id' => $wood?->id,
                'after_wood' => $afterWood, 'freight_stage' => $wood ? 'after_wood' : ($changedShape ? 'final' : 'initial'),
                'fingerprint' => $fingerprint, 'wood_waits_for_shock' => $woodWaitsForShock,
                'completed_at' => $finished ? $completion->get($package->id)?->created_at : null];
        }

        $rows = $trackings->map(function ($tracking) use ($results) {
            $physical = collect($results)->where('tracking_id', $tracking->id);
            $received = [];
            foreach ($physical as $package) foreach ($package['verified'] as $itemId => $qty) {
                $received[$itemId] = ($received[$itemId] ?? 0) + $qty;
            }
            $expected = $tracking->trackingItems->pluck('quantity', 'order_item_id')->map(fn ($n) => (int) $n)->sortKeys()->all();
            ksort($received);
            return ['id' => $tracking->id, 'code' => $tracking->tracking_number, 'expected' => array_sum($expected),
                'verified' => array_sum($received), 'complete' => $expected !== [] && $received === $expected && ! $physical->contains('status', 'incident'),
                'short' => array_sum(array_map(fn ($id) => max(0, $expected[$id] - ($received[$id] ?? 0)), array_keys($expected))),
                'products' => $tracking->trackingItems->map(fn ($item) => $item->orderItem?->product_name)->filter()->values(),
                'package_ids' => $physical->pluck('id')->values()];
        });
        $done = collect($results)->where('status', 'done')->count();
        return ['trackings' => $rows, 'tracking_total' => $rows->count(), 'tracking_complete' => $rows->where('complete', true)->count(),
            'packages' => array_values($results), 'package_total' => count($results), 'package_complete' => $done,
            'incident' => $openCases->isNotEmpty() || collect($results)->contains('status', 'incident')];
    }
}
