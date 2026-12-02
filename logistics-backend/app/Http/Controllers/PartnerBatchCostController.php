<?php

namespace App\Http\Controllers;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\Models\CnBatch;
use App\Services\Auth\PermissionService;
use App\Services\Shipping\PartnerBatchCostService;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerBatchCostController extends Controller
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly CnBatchResolver $batches,
        private readonly PartnerBatchCostService $costs,
    ) {}

    public function show(Request $request, CnBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request, $batch);
        $cost = $batch->partnerCost()->first();

        return response()->json([
            'cost' => $cost ? $cost->only(['id', 'currency', 'chargeable_weight', 'estimated_total', 'confirmed_total',
                'surcharge_total', 'status', 'rate_snapshot', 'confirmed_at', 'confirmed_by']) +
                ['confirmed_by_name' => $cost->confirmer?->name] : null,
            'can_confirm' => $cost?->status === 'estimated'
                && $batch->handed_over_at !== null
                && config('business.writes_enabled')
                && config('business.financial_writes_enabled')
                && $this->permissions->allows($request->user(), 'payments.confirm'),
        ])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, CnBatch $batch): JsonResponse
    {
        $this->authorizeBatch($request, $batch);
        $this->permissions->authorize($request->user(), 'payments.confirm');
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $data = $request->validate([
            'freight' => ['required', 'string', 'regex:/\A\d{1,14}(?:\.\d{1,2})?\z/'],
            'surcharge' => ['required', 'string', 'regex:/\A\d{1,14}(?:\.\d{1,2})?\z/'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->costs->confirm($batch, $data['freight'], $data['surcharge'], $data['reason'] ?? '', (int) $request->user()->id);

        return $this->show($request, $batch);
    }

    private function authorizeBatch(Request $request, CnBatch $batch): void
    {
        $this->permissions->authorize($request->user(), 'cn_batches.read');
        $this->permissions->authorize($request->user(), 'payments.read');
        try {
            $this->batches->show(null, ['id' => $batch->id]);
        } catch (CnPackageInputException $exception) {
            abort($exception->status, $exception->getMessage());
        }
        abort_unless($batch->cross_border_service_id, 404);
    }
}
