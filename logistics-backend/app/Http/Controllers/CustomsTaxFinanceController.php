<?php

namespace App\Http\Controllers;

use App\Models\CnBatch;
use App\Services\Auth\PermissionService;
use App\Services\Reports\CustomsTaxReporting;
use App\Services\Shipping\PartnerCustomsTax;
use App\Support\BusinessWriteGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CustomsTaxFinanceController extends Controller
{
    public function __construct(private readonly PermissionService $permissions, private readonly CustomsTaxReporting $reports,
        private readonly PartnerCustomsTax $partner) {}

    public function report(Request $request): JsonResponse
    {
        $this->permissions->authorize($request->user(), 'revenue_report.read');
        return response()->json($this->reports->report($this->filters($request)))->header('Cache-Control', 'private, no-store');
    }

    public function details(Request $request, CnBatch $batch): JsonResponse
    {
        $this->permissions->authorize($request->user(), 'revenue_report.read');
        return response()->json($this->reports->details($this->filters($request), $batch->id))->header('Cache-Control', 'private, no-store');
    }

    public function partner(Request $request, CnBatch $batch): JsonResponse
    {
        foreach (['cn_batches.read', 'cn_batches.tax_read', 'payments.read'] as $name) {
            $this->permissions->authorize($request->user(), $name);
        }
        return response()->json($this->partner->view($batch) + ['can_record' => config('business.writes_enabled')
            && config('business.financial_writes_enabled') && $this->permissions->allows($request->user(), 'payments.confirm')])
            ->header('Cache-Control', 'private, no-store');
    }

    public function record(Request $request, CnBatch $batch): JsonResponse
    {
        foreach (['cn_batches.read', 'cn_batches.tax_read', 'payments.read', 'payments.confirm'] as $name) {
            $this->permissions->authorize($request->user(), $name);
        }
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->partner->record($batch, $request->user(), $request->validate([
            'kind' => ['required', 'in:advance,settlement'], 'amount_vnd' => ['required', 'integer', 'min:1', 'max:9999999999999'],
            'reference' => ['required', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:1000'],
            'occurred_at' => ['required', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/'],
            'request_key' => ['required', 'uuid'],
        ]));
        return $this->partner($request, $batch->fresh());
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'dateFrom' => ['required', 'date_format:Y-m-d'], 'dateTo' => ['required', 'date_format:Y-m-d', 'after_or_equal:dateFrom'],
            'batchId' => ['nullable', 'integer', 'min:1'], 'customerId' => ['nullable', 'integer', 'min:1'],
            'orderId' => ['nullable', 'integer', 'min:1'], 'partnerId' => ['nullable', 'integer', 'min:1'],
            'orderKind' => ['nullable', 'in:purchase,consignment'], 'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }
}
