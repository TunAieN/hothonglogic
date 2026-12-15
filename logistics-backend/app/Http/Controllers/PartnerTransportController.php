<?php

namespace App\Http\Controllers;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Orders\CrossBorderShipping;
use App\Services\Warehouses\China\CrossBorderBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerTransportController extends Controller
{
    public function __construct(
        private readonly CrossBorderShipping $shipping,
        private readonly CrossBorderBatch $scope,
        private readonly CnBatchResolver $batches,
        private readonly PermissionService $permissions,
    ) {}

    public function workspace(Request $request): JsonResponse
    {
        $this->requirePartner();
        $canCreate = $this->permissions->allows($request->user(), 'cn_batches.create');
        $canRead = $this->permissions->allows($request->user(), 'cn_batches.read');
        abort_unless($canCreate || $canRead, 403, 'Bạn chưa được cấp quyền quản lý lô.');
        $filter = $request->validate(['offering_id' => ['sometimes', 'integer', 'min:1'], 'tracking' => ['sometimes', 'string', 'max:100']]);
        $offerings = $canCreate ? $this->scope->partnerOfferings()->with(['route', 'service', 'partner'])->orderBy('id')->get() : collect();
        $offering = isset($filter['offering_id']) ? $offerings->firstWhere('id', $filter['offering_id']) : null;
        abort_if(isset($filter['offering_id']) && ! $offering, 404);
        $packages = $offering ? CnPackage::query()
            ->where('warehouse_id', $offering->route->cn_warehouse_id)->where('cross_border_service_id', $offering->service_id)
            ->where('service_snapshot->route_id', $offering->route_id)->whereNotNull('received_at')
            ->where('status', 'matched')->where('weight', '>', 0)
            ->whereHas('packageItems', fn ($items) => $items->where('quantity', '>', 0))
            ->doesntHave('batchPackages')->doesntHave('vnPackages')->whereNull('service_locked_at')
            ->when(isset($filter['tracking']), fn ($query) => $query->where('tracking_number', $filter['tracking']))
            ->orderByDesc('id')->limit(100)->get(['id', 'tracking_number', 'weight']) : [];

        return response()->json([
            'offerings' => $offerings->map(fn ($row) => ['id' => $row->id, 'service' => $row->service->name, 'route' => $row->route->name, 'partner' => $row->partner->name]),
            'packages' => $packages,
            'batches' => $canRead ? $this->scope->partnerBatches()->with(['warehouse:id,name', 'crossBorderRoute:id,name', 'logisticsPartner:id,name'])
                ->latest('id')->limit(100)->get()->map($this->summary(...)) : [],
            'can_create' => $canCreate,
        ])->header('Cache-Control', 'no-store');
    }

    public function create(Request $request): JsonResponse
    {
        $this->requirePartner('cn_batches.create');
        $data = $request->validate([
            'cross_border_offering_id' => ['required', 'integer', 'min:1'],
            'cn_package_ids' => ['required', 'array', 'min:1', 'max:100'],
            'cn_package_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $batch = $this->run(fn () => $this->batches->addPackages(null, ['input' => $data], partner: true));

        return response()->json($this->summary($batch), 201);
    }

    public function review(Request $request, int $batch): JsonResponse
    {
        $this->requirePartner('cn_batches.read');
        $record = $this->scope->partnerBatches()->findOrFail($batch);
        $review = $this->run(fn () => $this->batches->dispatchReview(null, ['id' => $batch], partner: true));
        $review['destinations'] = collect($review['destinations'])->map(fn ($row) => $row->only(['id', 'name', 'code']));
        unset($review['progress']['fields']['freight_cost']);

        return response()->json([
            'batch' => $this->summary($record),
            'packages' => $record->packages()->select(['cn_packages.id', 'tracking_number', 'weight', 'actual_length', 'actual_width', 'actual_height', 'cn_packages.status', 'package_condition'])
                ->withCount(['packageItems' => fn ($items) => $items->where('quantity', '>', 0)])->get()
                ->map(fn ($package) => $package->only(['id', 'tracking_number', 'weight', 'actual_length', 'actual_width', 'actual_height', 'status', 'package_condition', 'package_items_count'])),
            'review' => $review,
            'can_prepare' => $this->permissions->allows($request->user(), 'cn_batches.update') || $this->permissions->allows($request->user(), 'cn_batches.dispatch'),
            'can_dispatch' => $this->permissions->allows($request->user(), 'cn_batches.dispatch'),
        ])->header('Cache-Control', 'no-store');
    }

    public function saveProgress(Request $request, int $batch): JsonResponse
    {
        $this->requirePartner('cn_batches.read');
        $this->scope->partnerBatches()->findOrFail($batch);
        $data = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:0'],
            'review_version' => ['required', 'string', 'size:64'],
            'step' => ['required', 'integer', 'between:1,4'],
            'complete' => ['required', 'boolean'],
            'reviewed_package_ids' => ['present', 'array', 'max:100'],
            'reviewed_package_ids.*' => ['required', 'integer', 'min:1'],
            'review_checks' => ['present', 'array', 'max:3'],
            'review_checks.*' => ['required', 'string', 'max:20'],
            'fields' => ['required', 'array'],
            'fields.freight_cost' => ['prohibited'],
        ]);
        // Laravel removes sibling keys when only fields.freight_cost has a nested
        // rule. DispatchProgress normalizes and validates the operational fields.
        $data['fields'] = $request->input('fields');
        $progress = $this->run(fn () => $this->batches->saveDispatchProgress(null, ['id' => $batch, 'input' => $data], partner: true));
        unset($progress['fields']['freight_cost']);

        return response()->json($progress);
    }

    public function dispatch(Request $request, int $batch): JsonResponse
    {
        $this->requirePartner('cn_batches.read');
        $this->requirePartner('cn_batches.dispatch');
        $this->scope->partnerBatches()->findOrFail($batch);
        $data = $request->validate(['progress_revision' => ['required', 'integer', 'min:1'], 'freight_cost' => ['prohibited']]);
        $record = $this->run(fn () => $this->batches->dispatch(null, ['id' => $batch, 'input' => $data], partner: true));

        return response()->json($this->summary($record));
    }

    private function requirePartner(?string $permission = null): void
    {
        abort_unless($this->shipping->enabled() && $this->scope->partnerActor(), 404);
        if ($permission) {
            $this->permissions->authorize(auth()->user(), $permission);
        }
    }

    private function summary(CnBatch $batch): array
    {
        $batch->loadMissing(['warehouse:id,name', 'crossBorderRoute:id,name', 'logisticsPartner:id,name']);

        return $batch->only(['id', 'batch_code', 'status', 'shipping_type', 'destination_warehouse_id', 'destination_warehouse_name',
            'total_packages', 'warehouse_id', 'cross_border_service_id', 'cross_border_route_id', 'logistics_partner_id', 'created_by', 'partner_confirmed_by', 'handed_over_by']) + [
                'warehouse_name' => $batch->warehouse?->name, 'route_name' => $batch->crossBorderRoute?->name, 'partner_name' => $batch->logisticsPartner?->name,
            ];
    }

    private function run(callable $action): mixed
    {
        try {
            return $action();
        } catch (CnPackageInputException $exception) {
            abort($exception->status, $exception->getMessage());
        }
    }
}
