<?php

namespace App\GraphQL\Resolvers;

use App\Exceptions\CnPackageInputException;
use App\Models\AuditLog;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Order;
use App\Models\VnWarehouse;
use App\Services\Auth\PermissionService;
use App\Services\Orders\CrossBorderShipping;
use App\Services\Shipping\PartnerBatchCostService;
use App\Services\Warehouses\China\CrossBorderBatch;
use App\Services\Warehouses\China\DispatchProgress;
use App\Support\BusinessWriteGuard;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CnBatchResolver
{
    public function list(): Builder
    {
        $query = CnBatch::query();
        $ids = $this->allowedWarehouses();
        if ($ids !== null) {
            $query->whereIn('warehouse_id', $ids);
        }

        return $query
            ->with($this->relations())
            ->latest('created_at')
            ->latest('id');
    }

    public function show($_, array $args): CnBatch
    {
        $batch = CnBatch::query()->findOrFail($args['id']);
        $this->assertSourceAccess($batch->warehouse_id);

        return $batch->load($this->relations());
    }

    public function listForPackages($_, array $args): Builder
    {
        $this->assertSourceAccess($args['warehouse_id']);
        $query = CnBatch::query()->where('warehouse_id', $args['warehouse_id']);
        $status = $args['status'] ?? CnBatch::STATUS_PENDING;
        if (in_array($status, CnBatch::VALID_STATUSES, true)) {
            $query->where('status', $status);
        } elseif ($status !== 'all') {
            throw new CnPackageInputException('Trạng thái lô hàng không hợp lệ.');
        }

        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $pattern = '%'.strtr(mb_substr($search, 0, 100), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $rows) => $rows
                ->whereRaw("batch_code LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("note LIKE ? ESCAPE '!'", [$pattern]));
        }

        $direction = ($args['oldest_first'] ?? false) ? 'asc' : 'desc';

        return $query->orderBy('created_at', $direction)->orderBy('id', $direction);
    }

    public function receivingOptions($_, array $args): array
    {
        $this->assertSourceAccess($args['warehouse_id']);
        $source = CnWarehouse::query()->find($args['warehouse_id']);
        if (! $source) {
            throw new CnPackageInputException('Không tìm thấy kho Trung Quốc nguồn.');
        }

        return [
            'preview_code' => $this->generateBatchCode($source),
            'destinations' => VnWarehouse::query()->where('status', 'active')->orderBy('name')->orderBy('id')->get(),
            'cross_border_enabled' => app(CrossBorderShipping::class)->enabled(),
            'cross_border_offerings' => app(CrossBorderShipping::class)->enabled()
                ? app(CrossBorderShipping::class)->offerings()->whereHas('route', fn ($route) => $route->where('cn_warehouse_id', $source->id))
                    ->with(['service', 'route', 'partner'])->orderBy('id')->get()
                : [],
        ];
    }

    public function dispatchReview($_, array $args, mixed $context = null, mixed $info = null, bool $partner = false): array
    {
        $batch = CnBatch::query()->findOrFail($args['id']);
        $this->assertBatchAccess($batch, $partner);
        $batch->load(['packages.packageItems', 'destinationWarehouse']);
        $review = $this->reviewState($batch, $batch->packages);
        $canPrepare = $this->canPrepareDispatch();

        return $review + [
            'destination_ready' => $batch->destinationWarehouse?->status === 'active',
            'destinations' => $canPrepare && $batch->status === CnBatch::STATUS_PENDING
                ? VnWarehouse::query()->where('status', 'active')
                    ->when($batch->cross_border_service_id, fn ($query) => $query->whereKey($batch->destination_warehouse_id))
                    ->orderBy('name')->get() : [],
            'progress' => $canPrepare ? $this->progressView($batch, $review['version']) : null,
        ];
    }

    public function saveDispatchProgress($_, array $args, mixed $context = null, mixed $info = null, bool $partner = false): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        if (! $this->canPrepareDispatch()) {
            throw new CnPackageInputException('Bạn không có quyền lưu tiến độ xuất kho.', null, 'CN_BATCH_FORBIDDEN', 403);
        }

        return DB::transaction(function () use ($args, $partner) {
            $batch = CnBatch::query()->lockForUpdate()->findOrFail($args['id']);
            $this->assertBatchAccess($batch, $partner);
            if ($batch->status !== CnBatch::STATUS_PENDING) {
                throw new CnPackageInputException('Chỉ lô chờ xuất kho mới được sửa tiến độ.');
            }
            $input = $args['input'];
            $saved = $batch->dispatch_progress;
            $revision = (int) ($saved['revision'] ?? 0);
            if ($revision !== (int) $input['expected_revision']) {
                throw new CnPackageInputException('Tiến độ đã được người khác cập nhật. Hãy tải lại lô.', null, 'CN_BATCH_PROGRESS_CONFLICT', 409);
            }
            $packages = $batch->packages()->orderBy('cn_packages.id')->lockForUpdate()->with('packageItems')->get();
            $review = $this->reviewState($batch, $packages);
            if ($review['version'] !== $input['review_version']) {
                throw new CnPackageInputException('Dữ liệu lô đã thay đổi. Hãy tải lại lô và rà soát.', null, 'CN_BATCH_PROGRESS_CONFLICT', 409);
            }

            $step = (int) $input['step'];
            $complete = (bool) $input['complete'];
            if ($step < 1 || $step > 4 || ($step === 4 && $complete)) {
                throw new CnPackageInputException('Bước lưu tiến độ không hợp lệ.');
            }
            app(CrossBorderBatch::class)->assertNoManualFreight($batch, $input['fields']);
            $fields = DispatchProgress::normalize($input['fields']);
            DispatchProgress::checkPacking($fields, $this->calculateTotalWeight($packages), false, $packages);
            // Carry historical draft values without accepting new manual costs.
            if ($batch->cross_border_service_id) {
                $fields['freight_cost'] = $saved['fields']['freight_cost'] ?? null;
            }
            app(CrossBorderBatch::class)->assertDispatchFields($batch, $fields);
            $destinationId = $fields['destination_warehouse_id'];
            if ($destinationId !== null && ! VnWarehouse::query()->whereKey($destinationId)->where('status', 'active')->lockForUpdate()->first()) {
                throw new CnPackageInputException('Kho nhận Việt Nam không còn hoạt động. Hãy chọn lại kho nhận.', 'destination_warehouse_id');
            }
            $packageIds = $packages->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
            $reviewed = collect($input['reviewed_package_ids'])->map(fn ($id) => (string) $id)->unique()->sort()->values()->all();
            if (array_diff($reviewed, $packageIds) !== []) {
                throw new CnPackageInputException('Danh sách rà soát có kiện không thuộc lô.');
            }
            $checks = array_values(array_unique($input['review_checks']));
            sort($checks);
            $requiredChecks = ['reviewedIssues', 'reviewedList', 'reviewedRoute'];
            if (array_diff($checks, $requiredChecks) !== []) {
                throw new CnPackageInputException('Nội dung xác nhận rà soát không hợp lệ.');
            }
            $confirmed = $checks === $requiredChecks;
            $done = $this->progressView($batch, $review['version'])['completed_through'] ?? 0;
            $old = $saved['fields'] ?? [];
            if (($old['destination_warehouse_id'] ?? null) !== $destinationId
                || ($saved['reviewed_package_ids'] ?? []) !== $reviewed || ($saved['review_confirmed'] ?? false) !== $confirmed) {
                $done = 0;
            } elseif (array_intersect_key($old, array_flip(DispatchProgress::PACKING)) != array_intersect_key($fields, array_flip(DispatchProgress::PACKING))) {
                $done = min($done, 1);
            } elseif (array_intersect_key($old, array_flip(DispatchProgress::TRANSPORT)) != array_intersect_key($fields, array_flip(DispatchProgress::TRANSPORT))) {
                $done = min($done, 2);
            }
            if ($step > $done + 1) {
                throw new CnPackageInputException('Cần hoàn thành lại bước trước khi tiếp tục.');
            }
            if ($complete) {
                if ($review['issues'] !== [] || collect($review['packages'])->contains(fn ($row) => $row['issues'] !== [])
                    || $reviewed !== $packageIds || ! $confirmed || $destinationId === null) {
                    throw new CnPackageInputException('Cần rà soát đủ kiện, xác nhận danh sách và chọn kho nhận.');
                }
                if ($step >= 2) {
                    DispatchProgress::checkPacking($fields, $this->calculateTotalWeight($packages), true, $packages);
                }
                if ($step >= 3) {
                    DispatchProgress::checkTransport($fields);
                }
                $done = max($done, $step);
            }

            $progress = [
                'revision' => $revision + 1, 'completed_through' => $done, 'last_step' => $step,
                'review_version' => $review['version'], 'reviewed_package_ids' => $reviewed,
                'review_confirmed' => $confirmed, 'review_checks' => $checks, 'fields' => $fields,
                'saved_by' => (string) Auth::id(), 'saved_at' => now()->utc()->toDateTimeString(),
            ];
            if ($batch->cross_border_service_id) {
                if ($complete && $step === 2) {
                    $isPartner = app(CrossBorderBatch::class)->partnerActor();
                    $progress['packing_confirmation'] = [
                        'actor_type' => $isPartner ? 'partner' : 'internal', 'user_id' => (string) Auth::id(),
                        'confirmed_at' => now()->utc()->toDateTimeString(),
                        'reason' => $isPartner ? null : $fields['packing_confirmation_reason'],
                    ];
                    $batch->partner_confirmed_by = $isPartner ? Auth::id() : null;
                    $batch->partner_confirmed_at = $isPartner ? now() : null;
                } elseif ($done < 2) {
                    $batch->partner_confirmed_by = null;
                    $batch->partner_confirmed_at = null;
                } elseif (isset($saved['packing_confirmation'])) {
                    $progress['packing_confirmation'] = $saved['packing_confirmation'];
                }
            }
            $batch->dispatch_progress = $progress;
            $batch->save();
            $this->audit($batch, 'cn_batch_dispatch_progress_saved', [
                'revision' => $revision, 'completed_through' => $saved['completed_through'] ?? 0,
            ], [
                'revision' => $progress['revision'], 'completed_through' => $done, 'step' => $step,
                'reviewed_package_ids' => $reviewed, 'review_version' => $review['version'], 'review_checks' => $checks,
                'destination_warehouse_id' => $destinationId, 'changed_fields' => array_keys(array_diff_assoc($fields, $old)),
                'packing_confirmation' => $progress['packing_confirmation'] ?? null,
            ]);

            return $progress + ['needs_review' => false];
        }, 3);
    }

    private function canPrepareDispatch(): bool
    {
        $permissions = app(PermissionService::class);
        $actor = Auth::user();

        return $permissions->allows($actor, 'cn_batches.read')
            && ($permissions->allows($actor, 'cn_batches.update') || $permissions->allows($actor, 'cn_batches.dispatch'));
    }

    private function progressView(CnBatch $batch, string $reviewVersion): ?array
    {
        $progress = $batch->dispatch_progress;
        if ($progress === null) {
            return null;
        }
        $destinationId = $progress['fields']['destination_warehouse_id'];
        $stale = $batch->status === CnBatch::STATUS_PENDING && (
            $progress['review_version'] !== $reviewVersion
            || ($destinationId !== null && ! VnWarehouse::query()->whereKey($destinationId)->where('status', 'active')->exists())
        );
        if ($stale) {
            $progress['completed_through'] = 0;
            $progress['reviewed_package_ids'] = [];
            $progress['review_confirmed'] = false;
            $progress['review_checks'] = [];
        }

        return $progress + ['needs_review' => $stale];
    }

    public function addPackages($_, array $args, mixed $context = null, mixed $info = null, bool $partner = false): CnBatch
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args, $partner) {
            $input = $args['input'];
            $crossBorder = app(CrossBorderBatch::class);
            $partnerOffering = null;
            if ($partner) {
                $partnerOffering = $crossBorder->partnerOfferings()->with('route')->find($input['cross_border_offering_id'] ?? null);
                if (! $partnerOffering || isset($input['cn_batch_id'])) {
                    throw new CnPackageInputException('Không có quyền tạo lô với đối tác và kho đã chọn.', null, 'CN_BATCH_FORBIDDEN', 403);
                }
                $crossBorder->assertScope((int) $partnerOffering->route->cn_warehouse_id, (int) $partnerOffering->partner_id);
            }
            $packageIds = collect($input['cn_package_ids'] ?? [])
                ->map(fn ($id) => (string) $id)
                ->filter()
                ->unique()
                ->values();

            if ($packageIds->isEmpty()) {
                throw new CnPackageInputException('Vui lòng chọn ít nhất một kiện hàng.');
            }

            $packages = CnPackage::query()
                ->withExists(['batchPackages', 'packageItems' => fn (Builder $query) => $query->where('quantity', '>', 0), 'vnPackages'])
                ->whereIn('id', $packageIds)
                ->when($partnerOffering, fn ($query) => $query->where('warehouse_id', $partnerOffering->route->cn_warehouse_id))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($packages->count() !== $packageIds->count()) {
                throw new CnPackageInputException('Một hoặc nhiều kiện không còn tồn tại.');
            }

            $warehouseIds = $packages->pluck('warehouse_id')->unique();

            if ($warehouseIds->count() !== 1) {
                throw new CnPackageInputException('Các kiện phải thuộc cùng một kho Trung Quốc.');
            }

            if ($packages->contains(fn (CnPackage $package) => $package->batch_packages_exists || $package->vn_packages_exists)) {
                throw new CnPackageInputException('Một hoặc nhiều kiện đã thuộc lô hoặc đã nhập kho Việt Nam.');
            }
            if ($packages->contains(fn (CnPackage $package) => ! $package->package_items_exists)) {
                throw new CnPackageInputException('Vui lòng xác nhận sản phẩm của từng kiện trước khi thêm vào lô.');
            }

            $warehouseId = (int) $warehouseIds->first();
            if (! $partner) {
                $this->assertSourceAccess($warehouseId);
            }
            $offering = isset($input['cross_border_offering_id']) ? $crossBorder->offering($warehouseId, (int) $input['cross_border_offering_id']) : null;
            foreach ($packages as $package) {
                $issues = $this->packageIssues($package, $warehouseId);
                if ($issues !== []) {
                    throw new CnPackageInputException(($package->tracking_number ?: '#'.$package->id).': '.implode(', ', $issues).'.');
                }
            }

            $batch = null;

            if (! empty($input['cn_batch_id'])) {
                if (! app(PermissionService::class)->allows(Auth::user(), 'cn_batches.read')) {
                    throw new CnPackageInputException('Bạn không có quyền xem lô hàng hiện có.', null, 'CN_BATCH_FORBIDDEN', 403);
                }
                $batch = CnBatch::query()
                    ->lockForUpdate()
                    ->find($input['cn_batch_id']);

                if (! $batch) {
                    throw new CnPackageInputException('Lô hàng đã chọn không còn tồn tại.');
                }
                $this->assertBatchAccess($batch, $partner);
                if ($offering) {
                    throw new CnPackageInputException('Dùng cấu hình của lô đã chọn khi thêm kiện.');
                }

                if ((int) $batch->warehouse_id !== $warehouseId) {
                    throw new CnPackageInputException('Lô hàng đã chọn thuộc kho Trung Quốc khác.');
                }

                if ($batch->status !== CnBatch::STATUS_PENDING) {
                    throw new CnPackageInputException('Lô hàng đã chọn không còn nhận thêm kiện.');
                }
            } else {
                $warehouse = CnWarehouse::query()->lockForUpdate()->findOrFail($warehouseId);
                $destination = VnWarehouse::query()->lockForUpdate()->find($offering?->route->vn_warehouse_id ?? $input['destination_warehouse_id'] ?? null);
                if (! $destination || $destination->status !== 'active') {
                    throw new CnPackageInputException('Vui lòng chọn kho đích Việt Nam đang hoạt động.', 'destination_warehouse_id');
                }
                $shippingType = $offering?->service->code ?? $input['shipping_type'] ?? 'normal';
                if ($offering && ((isset($input['destination_warehouse_id']) && (int) $input['destination_warehouse_id'] !== (int) $destination->id)
                    || (isset($input['shipping_type']) && $input['shipping_type'] !== $shippingType))) {
                    throw new CnPackageInputException('Kho đích hoặc dịch vụ không khớp với tuyến đã chọn.');
                }
                if (! in_array($shippingType, ['fast', 'normal'], true)) {
                    throw new CnPackageInputException('Hình thức vận chuyển không hợp lệ.', 'shipping_type');
                }
                $note = $this->normalizeOptionalString($input['note'] ?? null);
                if ($note !== null && mb_strlen($note) > 500) {
                    throw new CnPackageInputException('Ghi chú tối đa 500 ký tự.', 'note');
                }

                $batch = new CnBatch([
                    'batch_code' => $this->generateBatchCode($warehouse, true),
                    'warehouse_id' => $warehouse->id,
                    'destination_warehouse_id' => $destination->id,
                    'destination_warehouse_name' => $destination->name,
                    'total_packages' => 0,
                    'status' => CnBatch::STATUS_PENDING,
                    'shipping_type' => $shippingType,
                    'expected_arrival_at' => $input['expected_arrival_at'] ?? null,
                    'note' => $note,
                ]);
                if ($offering) {
                    $batch->forceFill([
                        'logistics_partner_id' => $offering->partner_id, 'cross_border_route_id' => $offering->route_id,
                        'cross_border_service_id' => $offering->service_id, 'created_by' => Auth::id(),
                    ]);
                }
            }

            $crossBorder->assertPackages($batch, $packages);
            if (! $batch->exists) {
                $batch->save();
            }
            $batch->packages()->attach($packageIds->all());

            $batch->update([
                'total_packages' => $batch->packages()->count(),
                'total_weight' => $this->calculateTotalWeight($batch->packages()->get()),
            ]);

            $this->audit($batch, empty($input['cn_batch_id']) ? 'cn_batch_created' : 'cn_batch_packages_added', [], [
                'package_ids_added' => $packageIds->all(),
                'destination_warehouse_id' => $batch->destination_warehouse_id,
                'status' => $batch->status,
                ...($batch->cross_border_service_id ? $batch->only(['cross_border_service_id', 'cross_border_route_id', 'logistics_partner_id', 'created_by']) : []),
            ]);

            return $batch->fresh($this->relations());
        }, 3);
    }

    public function update($_, array $args): CnBatch
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $batch = CnBatch::query()->lockForUpdate()->findOrFail($args['id']);
            $this->assertSourceAccess($batch->warehouse_id);

            if ($batch->status !== CnBatch::STATUS_PENDING) {
                throw new HttpException(422, 'Only pending batches can be updated.');
            }

            $before = $this->editableAuditState($batch);
            $input = $args['input'] ?? [];
            $payload = [];
            app(CrossBorderBatch::class)->assertNoManualFreight($batch, $input);
            if ($batch->cross_border_service_id && (
                (array_key_exists('destination_warehouse_name', $input) && $this->normalizeOptionalString($input['destination_warehouse_name']) !== $batch->destination_warehouse_name)
                || (array_key_exists('shipping_type', $input) && $input['shipping_type'] !== $batch->shipping_type)
            )) {
                throw new CnPackageInputException('Kho đích và dịch vụ được xác định theo tuyến của lô.');
            }

            if (array_key_exists('destination_warehouse_name', $input)) {
                $payload['destination_warehouse_name'] = $this->normalizeOptionalString($input['destination_warehouse_name']);
                if ($payload['destination_warehouse_name'] !== $batch->destination_warehouse_name) {
                    $payload['destination_warehouse_id'] = null;
                }
            }

            if (array_key_exists('shipping_type', $input)) {
                $payload['shipping_type'] = $this->normalizeShippingType($input['shipping_type']);
            }

            if (array_key_exists('departed_at', $input)) {
                $payload['departed_at'] = $input['departed_at'];
            }

            if (array_key_exists('expected_arrival_at', $input)) {
                $payload['expected_arrival_at'] = $input['expected_arrival_at'];
            }

            if (array_key_exists('arrived_at', $input)) {
                $payload['arrived_at'] = $input['arrived_at'];
            }

            if (array_key_exists('note', $input)) {
                $payload['note'] = $this->normalizeOptionalString($input['note']);
            }

            if (! $batch->cross_border_service_id && array_key_exists('freight_cost', $input)) {
                $payload['freight_cost'] = isset($input['freight_cost'])
                    ? max(0, (float) $input['freight_cost'])
                    : null;
            }

            if (array_key_exists('status', $input)) {
                $status = $this->normalizeBatchStatus($input['status']);

                if ($status !== CnBatch::STATUS_PENDING) {
                    throw new HttpException(422, 'Hay dung chuc nang Xuat kho Trung Quoc de ban giao lo van chuyen.');
                }

                $payload['status'] = $status;
            }

            if ($payload !== []) {
                $batch->update($payload);
            }

            if (array_key_exists('packages', $input)) {
                $packageRows = collect($input['packages'] ?? []);

                // An empty client-side Form.List must never detach every package implicitly.
                // Removing all packages is not a valid batch operation in this workflow.
                if ($packageRows->isNotEmpty()) {
                    $this->syncEditablePackages($batch, $packageRows);
                }
            }

            $after = $this->editableAuditState($batch);
            if ($before !== $after) {
                $this->audit($batch, 'cn_batch_updated', $before, $after);
            }

            return $batch->fresh($this->relations());
        });
    }

    public function delete($_, array $args): CnBatch
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $batch = CnBatch::query()
                ->with($this->relations())
                ->lockForUpdate()
                ->findOrFail($args['id']);
            $this->assertSourceAccess($batch->warehouse_id);

            if ($batch->status !== CnBatch::STATUS_PENDING) {
                throw new HttpException(422, 'Only pending batches can be deleted.');
            }

            $batch->delete();

            return $batch;
        });
    }

    public function moveConsignmentGroup($_, array $args): CnBatch
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $permissions = app(PermissionService::class);
        $permissions->authorize(Auth::user(), 'cn_batches.read');
        $permissions->authorize(Auth::user(), 'cn_batches.update');
        $input = validator($args, ['from_batch_id' => 'required|integer|min:1',
            'destination_code' => 'required|string|max:100', 'order_code' => 'required|string|max:100',
            'reason' => 'required|string|min:10|max:500'])->validate();
        $warehouses = $this->allowedWarehouses();
        $targetId = CnBatch::where('batch_code', trim($input['destination_code']))
            ->when($warehouses !== null, fn ($query) => $query->whereIn('warehouse_id', $warehouses))->value('id');
        abort_unless($targetId && (int) $targetId !== (int) $input['from_batch_id'], 422, 'Chọn một lô đích khác lô nguồn.');

        return DB::transaction(function () use ($input, $targetId) {
            $sourceId = (int) $input['from_batch_id'];
            $batches = CnBatch::whereIn('id', [$sourceId, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($batches->count() === 2, 409, 'Lô đã thay đổi. Tải lại trước khi chuyển.');
            $source = $batches[$sourceId];
            $target = $batches[$targetId];
            foreach ($batches as $batch) {
                $this->assertSourceAccess($batch->warehouse_id);
                abort_unless($batch->status === CnBatch::STATUS_PENDING && $batch->cross_border_service_id, 409,
                    'Chỉ chuyển giữa hai lô theo dịch vụ đang chờ xuất kho.');
            }
            abort_unless(strcasecmp($target->batch_code, trim($input['destination_code'])) === 0, 409, 'Mã lô đích đã thay đổi.');
            abort_unless((int) $source->warehouse_id === (int) $target->warehouse_id, 422, 'Hai lô phải thuộc cùng kho Trung Quốc.');
            $sourcePackages = $source->packages()->orderBy('cn_packages.id')->lockForUpdate()->get();
            $targetPackages = $target->packages()->orderBy('cn_packages.id')->lockForUpdate()->get();
            $order = Order::whereIn('id', $sourcePackages->pluck('order_id')->filter()->unique())
                ->where('order_code', trim($input['order_code']))->where('service_order_kind', 'consignment')->lockForUpdate()->first();
            abort_unless($order, 409, 'Đơn ký gửi không còn trong lô nguồn. Tải lại để kiểm tra.');
            $group = $sourcePackages->where('order_id', $order->id)->values();
            abort_if($group->isEmpty(), 409, 'Nhóm kiện không còn trong lô nguồn. Tải lại để kiểm tra.');
            abort_if($group->contains(fn (CnPackage $package) => $package->vnPackages()->exists()), 409, 'Có kiện đã nhập kho Việt Nam.');

            $rules = app(CrossBorderBatch::class);
            $rules->assertPackages($source, $group);
            $source->packages()->detach($group->modelKeys());
            $rules->assertPackages($target, $targetPackages->concat($group));
            $target->packages()->attach($group->modelKeys());
            foreach ($batches as $batch) {
                $packages = $batch->packages()->get();
                $batch->update(['total_packages' => $packages->count(), 'total_weight' => $this->calculateTotalWeight($packages)]);
            }

            $this->audit($source, 'cn_batch_consignment_group_moved', ['cn_batch_id' => $sourceId], [
                'cn_batch_id' => $target->id, 'order_id' => $order->id, 'package_ids' => $group->modelKeys(), 'reason' => $input['reason'],
            ]);
            return $target->fresh($this->relations());
        }, 3);
    }

    public function dispatch($_, array $args, mixed $context = null, mixed $info = null, bool $partner = false): CnBatch
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args, $partner) {
            $batch = CnBatch::query()->lockForUpdate()->findOrFail($args['id']);
            $this->assertBatchAccess($batch, $partner);
            $permissions = app(PermissionService::class);
            app(CrossBorderBatch::class)->assertNoManualFreight($batch, $args['input'] ?? []);
            if (! $permissions->allows(Auth::user(), 'cn_batches.read') || ! $permissions->allows(Auth::user(), 'cn_batches.dispatch')) {
                throw new CnPackageInputException('Bạn không có quyền xem hoặc xuất lô hàng.', null, 'CN_BATCH_FORBIDDEN', 403);
            }
            if ($batch->cross_border_service_id && $batch->status === CnBatch::STATUS_EXPORTING
                && (int) ($batch->dispatch_progress['revision'] ?? 0) === (int) ($args['input']['progress_revision'] ?? -1)
                && $batch->partnerCost()->exists()) {
                return $batch->fresh($this->relations());
            }
            $packages = $batch->packages()->orderBy('cn_packages.id')->lockForUpdate()
                ->with(['packageItems.orderItem', 'order.customer', 'orderTracking'])->get();
            $input = $args['input'] ?? [];
            $review = $this->reviewState($batch, $packages);
            if ($review['issues'] !== []) {
                throw new CnPackageInputException($review['issues'][0]);
            }
            foreach ($review['packages'] as $packageReview) {
                if ($packageReview['issues'] !== []) {
                    $package = $packages->firstWhere('id', $packageReview['id']);
                    throw new CnPackageInputException(($package->tracking_number ?: '#'.$package->id).': '.implode(', ', $packageReview['issues']).'.');
                }
            }
            $progress = $batch->dispatch_progress;
            if (! $progress || (int) $progress['revision'] !== (int) ($input['progress_revision'] ?? 0)) {
                throw new CnPackageInputException('Hãy tải lại lô và lưu tiến độ mới nhất trước khi xuất.', null, 'CN_BATCH_PROGRESS_CONFLICT', 409);
            }
            if ($review['version'] !== $progress['review_version']) {
                throw new CnPackageInputException('Dữ liệu lô đã thay đổi. Hãy tải lại lô và rà soát trước khi xuất.');
            }
            if ($progress['completed_through'] !== 3 || ! $progress['review_confirmed']) {
                throw new CnPackageInputException('Cần hoàn thành ba bước chuẩn bị trước khi xuất kho.');
            }
            $reviewedPackageIds = collect($progress['reviewed_package_ids']);
            $expectedPackageIds = $packages->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
            if ($reviewedPackageIds->all() !== $expectedPackageIds) {
                throw new CnPackageInputException('Cần xác nhận đã rà soát từng kiện trước khi xuất kho.');
            }

            $dispatchFields = $progress['fields'];
            if ($batch->cross_border_service_id) {
                unset($dispatchFields['freight_cost']);
            }
            $input = DispatchProgress::normalize($dispatchFields);
            app(CrossBorderBatch::class)->assertDispatchFields($batch, $input);
            $destination = VnWarehouse::query()->lockForUpdate()->find($input['destination_warehouse_id']);
            if (! $destination || $destination->status !== 'active') {
                throw new CnPackageInputException('Kho nhận Việt Nam không còn hoạt động. Hãy chọn lại kho nhận.');
            }
            $packageWeight = $this->calculateTotalWeight($packages);
            DispatchProgress::checkPacking($input, $packageWeight, true, $packages);
            DispatchProgress::checkTransport($input);
            $packingConfirmation = $progress['packing_confirmation'] ?? null;
            $internalConfirmation = ($packingConfirmation['actor_type'] ?? null) === 'internal'
                && ! empty($packingConfirmation['user_id']) && ! empty($packingConfirmation['confirmed_at']);
            if ($batch->cross_border_service_id && ! $batch->partner_confirmed_at && ! $internalConfirmation) {
                throw new CnPackageInputException('Cần xác nhận thông tin đóng gói trước khi bàn giao.');
            }

            $packagingType = $input['packaging_type'];
            $actualBatchWeight = $input['actual_batch_weight'];
            $packageMaterialWeight = $input['package_material_weight'];
            $departedAt = Carbon::parse($input['departed_at'], 'UTC');
            if ($batch->cross_border_service_id && config('cross_border.partner_cost_enabled')) {
                app(PartnerBatchCostService::class)->estimateAtDispatch(
                    $batch, $packages, $input, $departedAt->copy()->setTimezone('Asia/Ho_Chi_Minh')->toDateString(), Auth::id(),
                );
            }
            $expectedArrivalAt = Carbon::parse($input['expected_arrival_at'], 'UTC');
            $length = $input['actual_length'];
            $width = $input['actual_width'];
            $height = $input['actual_height'];
            $snapshot = $packages->map(fn (CnPackage $package) => [
                'package_id' => (string) $package->id,
                'tracking_number' => $package->tracking_number,
                'order_id' => $package->order_id ? (string) $package->order_id : null,
                'order_code' => $package->order?->order_code,
                'customer_name' => $package->order?->customer?->name,
                'weight' => (float) $package->weight,
                'status' => $package->status,
                'package_condition' => $package->package_condition,
                ...($package->cross_border_service_id ? ['cross_border_service' => $package->service_snapshot] : []),
                'items' => $package->packageItems->map(fn ($item) => [
                    'order_item_id' => (string) $item->order_item_id,
                    'product_name' => $item->orderItem?->product_name,
                    'size' => $item->orderItem?->size,
                    'color' => $item->orderItem?->color,
                    'quantity' => (int) $item->quantity,
                ])->values()->all(),
            ])->values()->all();

            $carrierName = $input['carrier_name'];
            if ($batch->cross_border_service_id) {
                foreach ($packages as $package) {
                    $package->service_locked_at = now();
                    $package->save();
                }
            }
            $batch->update([
                'destination_warehouse_name' => $destination->name,
                'destination_warehouse_id' => $destination->id,
                'shipping_type' => $this->normalizeShippingType($input['shipping_type']),
                'packaging_type' => $packagingType,
                'transport_container_count' => (int) $input['transport_container_count'],
                'actual_batch_weight' => $actualBatchWeight,
                'package_material_weight' => $packageMaterialWeight,
                'actual_length' => $length,
                'actual_width' => $width,
                'actual_height' => $height,
                'actual_volume' => round(($length * $width * $height) / 1_000_000, 4),
                'carrier_name' => $carrierName,
                'transport_code' => $this->normalizeOptionalString($input['transport_code'] ?? null),
                'route_name' => $this->normalizeOptionalString($input['route_name'] ?? null),
                'vehicle_plate' => $this->normalizeOptionalString($input['vehicle_plate'] ?? null),
                'driver_name' => $this->normalizeOptionalString($input['driver_name'] ?? null),
                'driver_phone' => $this->normalizeOptionalString($input['driver_phone'] ?? null),
                ...(! $batch->cross_border_service_id ? ['freight_cost' => isset($input['freight_cost']) ? max(0, (float) $input['freight_cost']) : null] : []),
                'departed_at' => $departedAt,
                'expected_arrival_at' => $expectedArrivalAt,
                'handed_over_by' => Auth::id(),
                'handed_over_at' => now(),
                'dispatch_snapshot' => [
                    'batch_code' => $batch->batch_code,
                    'warehouse_id' => (string) $batch->warehouse_id,
                    'package_count' => $packages->count(),
                    'package_weight' => round($packageWeight, 2),
                    'item_reviewed_package_ids' => $reviewedPackageIds->all(),
                    'packages' => $snapshot,
                    ...($packingConfirmation ? ['packing_confirmation' => $packingConfirmation] : []),
                    ...($batch->cross_border_service_id ? $batch->only(['cross_border_service_id', 'cross_border_route_id', 'logistics_partner_id', 'partner_confirmed_by']) : []),
                ],
                'dispatch_note' => $this->normalizeOptionalString($input['dispatch_note'] ?? null),
                'status' => CnBatch::STATUS_EXPORTING,
            ]);
            app(\App\Services\Warehouses\China\ConsignmentDispatch::class)->recordDeparture($batch, $packages);
            $this->audit($batch, 'cn_batch_dispatched', ['status' => CnBatch::STATUS_PENDING], [
                'status' => $batch->status, 'destination_warehouse_id' => $destination->id,
                'reviewed_package_ids' => $reviewedPackageIds->all(), 'departed_at' => $departedAt->toDateTimeString(),
                'progress_revision' => $progress['revision'],
            ]);

            return $batch->fresh($this->relations());
        }, 3);
    }

    public function createVietnamInboundTask($_, array $args): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $batchIds = collect($args['input']['cn_batch_ids'] ?? [])
                ->map(fn ($id) => (string) $id)
                ->filter()
                ->unique()
                ->values();

            if ($batchIds->isEmpty()) {
                throw new HttpException(422, 'At least one batch must be selected.');
            }

            $batches = CnBatch::query()
                ->with($this->relations())
                ->whereIn('id', $batchIds)
                ->lockForUpdate()
                ->get();

            if ($batches->count() !== $batchIds->count()) {
                throw new HttpException(404, 'One or more batches were not found.');
            }
            foreach ($batches as $batch) {
                $this->assertSourceAccess($batch->warehouse_id);
            }

            $invalidBatch = $batches->first(fn (CnBatch $batch) => $batch->status !== CnBatch::STATUS_ARRIVED_VN);

            if ($invalidBatch) {
                throw new HttpException(422, 'Only batches that have arrived in Vietnam can create inbound tasks.');
            }

            $now = now();

            foreach ($batches as $batch) {
                $batch->update([
                    'status' => CnBatch::STATUS_COMPLETED,
                    'arrived_at' => $batch->arrived_at ?? $now,
                ]);
            }

            $freshBatches = CnBatch::query()
                ->with($this->relations())
                ->whereIn('id', $batchIds)
                ->get();

            return [
                'batch_ids' => $freshBatches->pluck('id')->all(),
                'total_batches' => $freshBatches->count(),
                'total_packages' => $freshBatches->sum(fn (CnBatch $batch) => $batch->packages->count()),
                'total_weight' => (float) $freshBatches->sum(fn (CnBatch $batch) => (float) ($batch->total_weight ?? 0)),
                'batches' => $freshBatches->values()->all(),
            ];
        });
    }

    private function generateBatchCode(CnWarehouse $warehouse, bool $lock = false): string
    {
        $dateCode = now()->format('dmY');
        $prefix = strtoupper($warehouse->code).$dateCode;
        $codes = CnBatch::query()->where('batch_code', 'like', $prefix.'%')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->pluck('batch_code')->flip();
        $sequence = $codes->count() + 1;
        while ($codes->has($prefix.$sequence)) {
            $sequence++;
        }

        return $prefix.$sequence;
    }

    private function allowedWarehouses(): ?array
    {
        $actor = Auth::user();
        if (app(CrossBorderBatch::class)->partnerActor()) {
            return [];
        }
        $assignments = config('cn_warehouse.batch_warehouse_assignments', []);
        if ($actor && array_key_exists($actor->id, $assignments)) {
            return array_map('strval', $assignments[$actor->id]);
        }

        return null;
    }

    private function assertBatchAccess(CnBatch $batch, bool $partner): void
    {
        if ($partner) {
            app(CrossBorderBatch::class)->assertScope((int) $batch->warehouse_id, (int) $batch->logistics_partner_id);

            return;
        }

        $this->assertSourceAccess($batch->warehouse_id);
    }

    private function assertSourceAccess(int|string $warehouseId): void
    {
        $allowed = $this->allowedWarehouses();
        if ($allowed !== null && ! in_array((string) $warehouseId, $allowed, true)) {
            throw new CnPackageInputException('Bạn không có quyền thao tác với lô của kho này.', null, 'CN_BATCH_FORBIDDEN', 403);
        }
    }

    private function packageIssues(CnPackage $package, int|string $warehouseId): array
    {
        $issues = [];
        if ((string) $package->warehouse_id !== (string) $warehouseId) {
            $issues[] = 'Kiện không thuộc kho nguồn của lô';
        }
        if (! $package->received_at) {
            $issues[] = 'Chưa tiếp nhận tại kho Trung Quốc';
        }
        if (blank($package->tracking_number) || $package->status !== 'matched') {
            $issues[] = 'Tracking chưa khớp hợp lệ';
        }
        if ((float) $package->weight <= 0) {
            $issues[] = 'Thiếu khối lượng thực tế';
        }
        if (! ($package->package_items_exists ?? $package->packageItems->contains(fn ($item) => (int) $item->quantity > 0))) {
            $issues[] = 'Chưa xác nhận sản phẩm';
        }

        return $issues;
    }

    private function reviewState(CnBatch $batch, Collection $packages): array
    {
        $issues = [];
        if ($batch->status !== CnBatch::STATUS_PENDING) {
            $issues[] = 'Chỉ lô đang chờ xuất kho mới có thể xác nhận xuất.';
        }
        if ($packages->isEmpty()) {
            $issues[] = 'Lô hàng chưa có kiện để xuất kho.';
        }
        $packages = $packages->sortBy('id')->values();
        $versionData = [
            $batch->id, $batch->warehouse_id, $batch->status, $batch->destination_warehouse_id,
            $batch->destination_warehouse_name, $batch->shipping_type,
            $packages->map(fn (CnPackage $package) => [
                $package->id, $package->warehouse_id, $package->tracking_number, $package->order_id,
                $package->order_tracking_id, $package->weight, $package->status, $package->received_at?->toDateTimeString(),
                $package->package_condition, $package->actual_length, $package->actual_width, $package->actual_height,
                $package->packageItems->sortBy('id')->values()->map(fn ($item) => [$item->id, $item->order_item_id, $item->quantity]),
            ]),
        ];
        if ($batch->cross_border_service_id) {
            $versionData[] = [$batch->cross_border_service_id, $batch->cross_border_route_id, $batch->logistics_partner_id,
                $packages->map(fn ($package) => [$package->cross_border_service_id, $package->service_snapshot])->all()];
        }
        try {
            app(CrossBorderBatch::class)->assertPackages($batch, $packages);
        } catch (CnPackageInputException $exception) {
            $issues[] = $exception->getMessage();
        }
        $version = hash('sha256', json_encode($versionData, JSON_THROW_ON_ERROR));

        return [
            'version' => $version,
            'issues' => $issues,
            'packages' => $packages->map(fn (CnPackage $package) => [
                'id' => $package->id,
                'issues' => $this->packageIssues($package, $batch->warehouse_id),
                'warnings' => match ($package->package_condition) {
                    'damaged' => ['Vỏ kiện có dấu hiệu hư hỏng. Cần rà soát trước khi xuất.'],
                    'other' => ['Vỏ kiện có ghi chú ngoại lệ. Cần rà soát trước khi xuất.'],
                    default => [],
                },
            ])->all(),
        ];
    }

    private function editableAuditState(CnBatch $batch): array
    {
        return collect($batch->getAttributes())->only(['destination_warehouse_id', 'destination_warehouse_name', 'shipping_type',
            'expected_arrival_at', 'departed_at', 'arrived_at', 'note', 'freight_cost', 'total_weight'])->all() + [
                'packages' => $batch->packages()->orderBy('cn_packages.id')->get()->map(fn (CnPackage $package) => $package->only(['id', 'weight', 'actual_length', 'actual_width', 'actual_height'])
                )->all(),
            ];
    }

    private function audit(CnBatch $batch, string $action, array $before, array $after): void
    {
        AuditLog::query()->create([
            'user_id' => Auth::id(), 'action' => $action,
            'entity_type' => CnBatch::class, 'entity_id' => $batch->id,
            'before_data' => $before, 'after_data' => $after,
            'created_at' => now(),
        ]);
    }

    private function syncEditablePackages(CnBatch $batch, Collection $rows): void
    {
        if ($rows->isEmpty()) {
            throw new HttpException(422, 'Lo hang phai co it nhat mot ma van don.');
        }

        $normalizedRows = $rows->map(function (array $row) {
            $trackingNumber = strtoupper(trim((string) ($row['tracking_number'] ?? '')));

            if ($trackingNumber === '') {
                throw new HttpException(422, 'Ma van don la bat buoc.');
            }

            $weight = (float) ($row['weight'] ?? 0);

            if ($weight <= 0) {
                throw new HttpException(422, 'Khoi luong kien phai lon hon 0.');
            }

            foreach (['actual_length', 'actual_width', 'actual_height'] as $dimension) {
                if (isset($row[$dimension]) && (float) $row[$dimension] < 0) {
                    throw new HttpException(422, 'Kich thuoc kien khong duoc am.');
                }
            }

            return [
                'id' => isset($row['id']) ? (string) $row['id'] : null,
                'tracking_number' => $trackingNumber,
                'weight' => $weight,
                'actual_length' => isset($row['actual_length']) ? (float) $row['actual_length'] : null,
                'actual_width' => isset($row['actual_width']) ? (float) $row['actual_width'] : null,
                'actual_height' => isset($row['actual_height']) ? (float) $row['actual_height'] : null,
            ];
        })->values();

        if ($normalizedRows->pluck('tracking_number')->duplicates()->isNotEmpty()) {
            throw new HttpException(422, 'Danh sach lo hang co ma van don bi trung.');
        }

        $currentPackageIds = $batch->packages()->pluck('cn_packages.id')->map(fn ($id) => (string) $id);
        $resolvedPackageIds = collect();

        foreach ($normalizedRows as $row) {
            if ($row['id'] !== null) {
                if (! $currentPackageIds->contains($row['id'])) {
                    throw new HttpException(422, 'Kien hang khong thuoc lo dang sua.');
                }

                $package = CnPackage::query()->lockForUpdate()->findOrFail($row['id']);
            } else {
                $package = CnPackage::query()
                    ->where('warehouse_id', $batch->warehouse_id)
                    ->where('tracking_number', $row['tracking_number'])
                    ->lockForUpdate()
                    ->first();

                if (! $package) {
                    throw new HttpException(422, 'Ma van don '.$row['tracking_number'].' chua ton tai trong kho Trung Quoc.');
                }

                $assignedToAnotherBatch = $package->batchPackages()
                    ->where('cn_batch_id', '!=', $batch->id)
                    ->exists();

                if ($assignedToAnotherBatch) {
                    throw new HttpException(422, 'Ma van don '.$row['tracking_number'].' da thuoc lo khac.');
                }
                if (! $currentPackageIds->contains((string) $package->id)) {
                    $issues = $this->packageIssues($package, $batch->warehouse_id);
                    if ($package->vnPackages()->exists() || $issues !== []) {
                        throw new CnPackageInputException($package->tracking_number.': '.implode(', ', $issues ?: ['Kiện đã nhập kho Việt Nam']).'.');
                    }
                }
            }

            $length = $row['actual_length'];
            $width = $row['actual_width'];
            $height = $row['actual_height'];
            $hasDimensions = $length > 0 && $width > 0 && $height > 0;
            $volume = $hasDimensions ? round(($length * $width * $height) / 1_000_000, 4) : null;
            $volumetricWeight = $hasDimensions ? round(($length * $width * $height) / 6000, 2) : null;

            $package->update([
                'weight' => $row['weight'],
                'actual_length' => $length,
                'actual_width' => $width,
                'actual_height' => $height,
                'volume' => $volume,
                'volumetric_weight' => $volumetricWeight,
                'chargeable_weight' => max($row['weight'], $volumetricWeight ?? 0),
            ]);

            if (! $currentPackageIds->contains((string) $package->id)) {
                $batch->packages()->attach($package->id);
            }

            $resolvedPackageIds->push((string) $package->id);
        }

        $removedPackageIds = $currentPackageIds->diff($resolvedPackageIds);

        if ($removedPackageIds->isNotEmpty()) {
            $batch->packages()->detach($removedPackageIds->all());
        }
        app(CrossBorderBatch::class)->assertPackages($batch, $batch->packages()->get());

        $freshPackages = $batch->packages()->get();
        $batch->update([
            'total_packages' => $freshPackages->count(),
            'total_weight' => $this->calculateTotalWeight($freshPackages),
        ]);
    }

    private function calculateTotalWeight(Collection $packages): float
    {
        return (float) $packages->sum(fn (CnPackage $package) => (float) ($package->weight ?? 0));
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized !== '' ? $normalized : null;
    }

    private function normalizeBatchStatus(mixed $value): string
    {
        $status = strtolower(trim((string) $value));

        if (! in_array($status, CnBatch::VALID_STATUSES, true)) {
            throw new HttpException(422, 'Invalid batch status.');
        }

        return $status;
    }

    private function normalizeShippingType(mixed $value): string
    {
        $type = strtolower(trim((string) $value));

        if (! in_array($type, ['fast', 'normal'], true)) {
            throw new HttpException(422, 'Invalid shipping type.');
        }

        return $type;
    }

    private function relations(): array
    {
        return [
            'warehouse',
            'batchPackages.package.order.customer',
            'batchPackages.package.orderTracking',
            'packages.order.customer',
            'packages.orderTracking',
            'packages.packageItems.orderItem',
        ];
    }
}
