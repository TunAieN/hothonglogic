<?php

namespace App\Services\Fees;

use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use Illuminate\Support\Arr;

final class ValueAddedCustomerView
{
    public static function task(OrderServiceTask $task, OrderServiceRequest $request): array
    {
        // Explicit public calculation fields: never expose staff identities, cost input or its hashes.
        $snapshot = collect($task->calculation_snapshot ?? [])->only([
            'amount_vnd', 'unrounded_vnd', 'components', 'rules', 'price', 'measurement_id', 'measurement_stage', 'measurement_input', 'quantity_inputs', 'work_confirmed_at', 'warehouse_only_finance_pending',
        ])->all();
        $offer = app(ValueAddedService::class)->parcelConsentOffer($task, $request);
        return $task->only(['id', 'cn_package_id', 'status', 'actual_quantity', 'amount_vnd', 'note', 'completed_at'])
            + ($offer ? ['parcel_scope_offer' => Arr::only($offer, ['tracking', 'items', 'hash', 'price'])] : [])
            + ['pricing' => app(ValueAddedService::class)->pricingState($task, $request),
                'calculation_snapshot' => $snapshot, 'evidence_urls' => self::hasCustomerEvidence($task)
                ? array_map(fn ($index) => '/customer-portal/value-added-tasks/'.$task->id.'/evidence/'.$index, array_keys($task->evidence ?? [])) : []];
    }

    public static function hasCustomerEvidence(OrderServiceTask $task): bool
    {
        return $task->status === 'completed' || ($task->status === 'in_progress'
            && ! empty($task->calculation_snapshot['warehouse_only_finance_pending'])
            && ! empty($task->calculation_snapshot['work_confirmed_at']));
    }
}
