<?php

namespace App\Services\Shipping;

use App\Models\AuditLog;
use App\Models\DeliveryRequest;
use App\Models\ExportItem;
use App\Models\ExportSlip;
use App\Models\GhnStagingDispatch;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\Shipment;
use App\Models\ShippingTask;
use App\Models\ShippingTaskOrder;
use App\Models\User;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use App\Services\Auth\PermissionService;
use App\Services\Delivery\DeliveryRequestService;
use App\Services\Payments\SettledPaymentSummaryService;
use App\Services\Payments\VipCodPolicy;
use App\Support\BusinessDay;
use App\Support\BusinessWriteGuard;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ShippingTaskService
{
    public function __construct(
        private readonly PickupDispatch $pickup,
        private readonly DeliveryRequestService $deliveryRequestService,
        private readonly ShippingTaskGhnPreviewService $ghnPreviewService,
        private readonly SettledPaymentSummaryService $settledPaymentSummaryService,
        private readonly DispatchEligibilityService $dispatchEligibility,
    ) {}

    public const CARRIERS = [
        'spx' => 'SPX Express',
        'ghn' => 'Giao hàng nhanh',
        'viettel_post' => 'Viettel Post',
        'ghtk' => 'GHTK',
        'vnpost' => 'VNPost',
        'jnt' => 'J&T Express',
        'other' => 'Khác',
    ];

    private const RECIPIENT_FIELDS = [
        'receiver_name', 'receiver_phone', 'province_code', 'province_name', 'district_code',
        'district_name', 'ward_code', 'ward_name', 'address_line', 'full_address',
    ];

    public function queue(array $filter, int $page, int $first): array
    {
        $this->ensurePermission('shipping_queue.read');
        $query = $this->queueOrderQuery($filter, includeReleased: true);
        $paginator = (clone $query)->paginate($first, ['orders.*'], 'page', $page);
        $method = $filter['dispatch_method'] ?? null;
        $orders = $query->get();
        $ids = $orders->flatMap->cnPackages->flatMap->vnPackages->pluck('id')->unique()->all();
        $eligible = VnPackage::query()->whereKey($ids);
        $this->dispatchEligibility->constrain($eligible, settledVoucherRequired: true);
        $ready = $eligible->pluck('id')->flip();
        $rows = collect($paginator->items())->map(fn (Order $order) => $this->queueOrderRow($order, $method, $ready))->values();
        $allRows = $orders->map(fn (Order $order) => $this->queueOrderRow($order, $method, $ready));

        return [
            'data' => $rows->all(),
            'stats' => $this->queueStats($allRows),
            'paginatorInfo' => $this->paginatorInfo($paginator),
        ];
    }

    public function queueOptions(array $orderIds): array
    {
        $this->ensurePermission('shipping_queue.read');
        $ids = $this->normalizeIds($orderIds);

        if ($ids === []) {
            return [];
        }

        $orders = $this->queueOrderQuery(['order_ids' => $ids], includeReleased: true)->get();
        $packages = $orders->flatMap->cnPackages->flatMap->vnPackages;
        $eligible = VnPackage::query()->whereKey($packages->pluck('id')->all());
        $this->dispatchEligibility->constrain($eligible, settledVoucherRequired: true);
        $ready = $eligible->pluck('id')->flip();

        return $orders->map(fn (Order $order) => $this->queueOrderRow($order, ready: $ready))
            ->values()
            ->all();
    }

    public function options(): array
    {
        $this->ensurePermission('shipping_tasks.read');

        $staff = User::query()
            ->with('role')
            ->where('status', 'active')
            ->orderBy('name')
            ->get()
            ->filter(function (User $user) {
                return $user->role?->key === 'shipping_staff'
                    || app(PermissionService::class)->allows($user, 'shipping_tasks.update');
            })
            ->values();

        return [
            'deliveryStaff' => $staff,
            'warehouses' => VnWarehouse::query()->orderBy('name')->get(),
            'carriers' => collect(self::CARRIERS)
                ->map(fn (string $name, string $code) => ['code' => $code, 'name' => $name])
                ->merge(
                    ShippingTask::query()
                        ->whereNotNull('carrier_name')
                        ->select(['carrier_code', 'carrier_name'])
                        ->distinct()
                        ->get()
                        ->map(fn (ShippingTask $task) => [
                            'code' => $task->carrier_code,
                            'name' => $task->carrier_name,
                        ])
                )
                ->unique('name')
                ->values()
                ->all(),
        ];
    }

    public function ghnPreview(array $input): array
    {
        $this->ensurePermission('shipping_tasks.create');

        return $this->ghnPreviewService->preview($input);
    }

    public function shippingContext(array $orderIds): array
    {
        $this->ensurePermission('shipping_tasks.create');

        return $this->ghnPreviewService->context($this->normalizeIds($orderIds));
    }

    public function create(array $input, ?array $draft = null): ShippingTask
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        $actor = $this->creationActor();
        // Legacy clients may still send an assignee. Creation always belongs to the authenticated actor.
        $input['delivery_staff_id'] = $actor->id;
        $pickup = ($input['delivery_method'] ?? null) === PickupDispatch::METHOD;
        if ($pickup) {
            abort_if($draft !== null || isset($input['ghn_confirmation_key']) || isset($input['ghn_service_id'])
                || isset($input['ghn_service_type_id']) || ! empty($input['cod_amount']) || ! empty($input['estimated_shipping_fee'])
                || ($input['carrier_code'] ?? 'pickup') !== 'pickup', 422, 'Nhận tại kho không dùng hãng vận chuyển hoặc COD.');
            $input = array_intersect_key($input, array_flip(['order_ids', 'package_ids', 'delivery_staff_id', 'delivery_method', 'vn_warehouse_id', 'note']));
            $input += ['carrier_code' => 'pickup', 'scheduled_delivery_date' => today()->toDateString()];
        }
        $validated = Validator::make($input, [
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['required', 'integer', Rule::exists('orders', 'id')],
            'delivery_staff_id' => ['required', Rule::exists('users', 'id')->where('status', 'active')],
            'package_ids' => [$pickup ? 'required' : 'prohibited', 'array', 'min:1'],
            'package_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'carrier_code' => ['required', Rule::in([$pickup ? 'pickup' : 'ghn'])],
            'carrier_name' => ['nullable', 'string', 'max:100'],
            'scheduled_delivery_date' => ['required', 'date', 'after_or_equal:today'],
            'vn_warehouse_id' => ['required', Rule::exists('vn_warehouses', 'id')],
            'note' => ['nullable', 'string', 'max:250'],
            'service_type' => ['nullable', 'string', 'max:100'],
            'ghn_service_id' => ['nullable', 'integer', 'min:1'],
            'ghn_service_type_id' => ['nullable', 'integer', 'min:1'],
            'delivery_method' => ['nullable', Rule::in(['door_delivery', 'warehouse_pickup', 'transshipment'])],
            'estimated_shipping_fee' => ['nullable', 'numeric', 'min:0'],
            'cod_amount' => ['nullable', 'numeric', Rule::in([0])],
            'transport_note' => ['nullable', 'string', 'max:1000'],
            'staging_cargo_description' => ['nullable', 'string', 'max:500'],
            'ghn_confirmation_key' => ['nullable', 'uuid'],
            'company_pays_ghn_difference' => ['nullable', 'boolean'],
        ])->validate();

        $orderIds = $this->normalizeIds($validated['order_ids']);
        sort($orderIds);

        return DB::transaction(function () use ($validated, $orderIds, $draft, $pickup) {
            $actor = $this->creationActor(true);
            $orders = Order::query()
                ->with('customer')
                ->whereIn('id', $orderIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($orders->count() !== count($orderIds)) {
                throw new HttpException(422, 'Một hoặc nhiều đơn hàng không còn tồn tại.');
            }

            $confirmation = [];
            if (isset($validated['ghn_confirmation_key'])) {
                $data = array_replace($validated, ['order_ids' => $orderIds]);
                ksort($data);
                $confirmation = [
                    'ghn_confirmation_key' => $validated['ghn_confirmation_key'],
                    'ghn_request_hash' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)),
                ];
                $prior = $this->creationAudit($confirmation['ghn_confirmation_key'], (int) Auth::id())->lockForUpdate()->first();
                if ($prior) {
                    abort_unless(($prior->after_data['ghn_request_hash'] ?? null) === $confirmation['ghn_request_hash'],
                        409, 'Lần xác nhận này đã gắn với dữ liệu khác. Vui lòng tải lại danh sách nhiệm vụ.');

                    $task = $this->loadTask((int) $prior->entity_id);
                    abort_if($task->status === ShippingTask::STATUS_CANCELLED, 409,
                        'Nhiệm vụ của lần xác nhận này đã hủy. Hãy chọn lại kiện từ danh sách chờ xuất.');

                    return $task;
                }
            }

            if ($pickup) {
                $packages = $this->pickup->lock($validated['package_ids'], $orders, (int) $validated['vn_warehouse_id']);
                $allocation = null;
                $isCod = false;
            } else {
                $packageQuery = VnPackage::query()
                    ->with(['cnPackage.order.customer', 'receipt.warehouse', 'cnBatch.vnBatchReceipt.warehouse', 'paymentVoucher.invoice', 'paymentVoucher.items', 'paymentVoucher.warehouse', 'paymentVoucher.deliveryRequest.address', 'paymentVoucherPackage'])
                    ->whereHas('cnPackage', fn (Builder $query) => $query->whereIn('order_id', $orderIds));
                $this->dispatchEligibility->constrain($packageQuery, settledVoucherRequired: true);
                $packages = $packageQuery->lockForUpdate()->get();
                $drafts = app(ShippingDispatchDraft::class);
                $drafts->assertUnreserved($packages, $draft['id'] ?? null);
                $allocation = $this->dispatchEligibility->allocation($packages);
                $isCod = $this->dispatchEligibility->isCod($allocation);
            }
            if (isset($validated['ghn_confirmation_key'])) {
                abort_if($packages->isEmpty(), 422, 'Kiện không còn đủ điều kiện xuất.');
                $packages->loadMissing('cnPackage.order.submittedByCustomerAccount');
                $blocker = GhnStagingRecipientPolicy::blockingReason($packages);
                abort_if($blocker !== null, 422, $blocker ?? '');
                abort_if($allocation && ! $isCod, 422, 'Phiếu công nợ trả sau chưa đủ điều kiện gửi qua GHN.');
                abort_if($isCod && (int) $allocation->approved_vnd > app(VipCodPolicy::class)->carrierLimit(),
                    422, 'COD đã duyệt vượt trần cấu hình của GHN Staging.');
                $confirmation += GhnTaskStagingLabel::feeDecision(
                    $packages, (float) $validated['estimated_shipping_fee'], (bool) ($validated['company_pays_ghn_difference'] ?? false),
                );
                if ($draft !== null) {
                    abort_unless(hash_equals($draft['fingerprint'], $drafts->fingerprint($packages, (int) ($allocation?->approved_vnd ?? 0))),
                        409, 'Dữ liệu đã đổi sau khi cấp mã GHN. Hãy đối chiếu hoặc hủy vận đơn trước khi tạo lại.');
                    $confirmation['ghn_label'] = array_intersect_key($draft, array_flip(['order_code', 'client_order_code',
                        'created_at', 'create_fee_vnd', 'carrier_status', 'quoted_fee_vnd', 'fee_difference_vnd', 'cod_vnd', 'shop_id',
                        'mode', 'snapshot', 'expected_delivery_at', 'attempted_at', 'weight', 'length', 'width', 'height', 'delivery_request_ids',
                        'district_id', 'ward_code', 'chargeable_weight_g', 'soc_fee_vnd', 'timeline']));
                }
            }
            $cargo = trim((string) ($validated['staging_cargo_description'] ?? ''));
            if ($isCod && $cargo === '') {
                throw new HttpException(422, 'Cần mô tả hàng hóa thực tế để tạo nhiệm vụ COD Staging.');
            }
            if ($allocation && ($validated['delivery_method'] ?? 'door_delivery') !== 'door_delivery') {
                throw new HttpException(422, 'Nhiệm vụ trả sau đã duyệt chỉ áp dụng cho giao tận nơi.');
            }

            if ($allocation || isset($validated['ghn_service_id'])) {
                $actualWarehouse = $this->ghnPreviewService->resolveWarehouse($packages);
                if ((int) $actualWarehouse->id !== (int) $validated['vn_warehouse_id']) {
                    throw new HttpException(422, 'Kho xuất hàng không khớp với kho thực tế của kiện hàng.');
                }
                $invalidAddress = $packages->contains(function (VnPackage $package) {
                    $request = $package->paymentVoucher?->deliveryRequest;
                    $address = $request?->address;

                    return ! $request || $request->delivery_method !== DeliveryRequest::METHOD_DELIVERY
                        || ! $address || (int) $address->district_code <= 0 || trim((string) $address->ward_code) === '';
                });
                if ($invalidAddress) {
                    throw new HttpException(422, 'Địa chỉ giao hàng chưa có mã GHN hợp lệ.');
                }
            }

            $packagesByOrder = $packages->groupBy(fn (VnPackage $package) => (int) $package->cnPackage?->order_id);
            foreach ($orderIds as $orderId) {
                if (($packagesByOrder[$orderId] ?? collect())->isEmpty()) {
                    $code = $orders[$orderId]?->order_code ?? $orderId;
                    throw new HttpException(422, "Đơn {$code} đã được tạo nhiệm vụ hoặc không còn đủ điều kiện xuất kho.");
                }
            }

            $task = ShippingTask::query()->create([
                'task_code' => 'TMP-'.Str::uuid(),
                'delivery_staff_id' => $validated['delivery_staff_id'],
                'vn_warehouse_id' => $validated['vn_warehouse_id'],
                'carrier_code' => $validated['carrier_code'],
                'carrier_name' => $pickup ? 'Nhận tại kho' : ($validated['carrier_code'] === 'other'
                    ? trim((string) ($validated['carrier_name'] ?? 'Khác'))
                    : self::CARRIERS[$validated['carrier_code']]),
                'scheduled_delivery_date' => $validated['scheduled_delivery_date'],
                'service_type' => $validated['service_type'] ?? null,
                'delivery_method' => $validated['delivery_method'] ?? null,
                'estimated_shipping_fee' => $validated['estimated_shipping_fee'] ?? 0,
                'cod_amount' => $isCod ? (int) $allocation->approved_vnd : ($validated['cod_amount'] ?? null),
                'status' => $pickup ? ShippingTask::STATUS_PREPARING : ShippingTask::STATUS_CREATED,
                'note' => $validated['note'] ?? null,
                'transport_note' => $validated['transport_note'] ?? null,
                ...($isCod ? ['staging_cargo_description' => $cargo] : []),
                'created_by' => $actor->id,
            ]);
            $task->update(['task_code' => $this->datedCode('NVX', $task->id, $task->created_at)]);
            $voucherIds = $packages->pluck('payment_voucher_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
            if ($pickup) {
                $confirmation = ['delivery_method' => PickupDispatch::METHOD, 'warehouse_id' => $task->vn_warehouse_id,
                    'customer_id' => $orders->first()->customer_id, 'status' => $task->status,
                    'pickups' => $this->pickup->attach($task, $packages)];
            } elseif ($allocation) {
                $this->dispatchEligibility->reserve($task, $allocation);
            } else {
                $this->deliveryRequestService->attachShippingTask($task, $voucherIds);
            }

            foreach ($orderIds as $orderId) {
                $orderPackages = $packagesByOrder[$orderId];
                $paidPackageValue = (float) $orderPackages->sum(fn (VnPackage $package) => $this->packagePaidValue($package));
                ShippingTaskOrder::query()->create([
                    'shipping_task_id' => $task->id,
                    'order_id' => $orderId,
                    'package_count' => $orderPackages->count(),
                    'total_weight' => round((float) $orderPackages->sum('actual_weight'), 3),
                    'total_value' => $paidPackageValue > 0
                        ? $paidPackageValue
                        : (float) ($orders[$orderId]->product_total_vnd ?? 0),
                ]);
            }

            $customerIds = $orders->pluck('customer_id')->filter()->unique()->values();
            $invoiceIds = $packages->map(fn (VnPackage $package) => $package->paymentVoucher?->invoice?->id)
                ->filter()->unique()->values();
            $deliveryAddresses = $packages->map(fn (VnPackage $package) => $package->paymentVoucher?->deliveryRequest?->address?->full_address)
                ->filter()->unique()->values();

            $slip = ExportSlip::query()->create([
                'export_code' => 'TMP-'.Str::uuid(),
                'shipping_task_id' => $task->id,
                'invoice_id' => $invoiceIds->count() === 1 ? $invoiceIds->first() : null,
                'customer_id' => $customerIds->count() === 1 ? $customerIds->first() : null,
                'delivery_address' => $pickup ? null : ($deliveryAddresses->count() === 1
                    ? $deliveryAddresses->first()
                    : ($customerIds->count() === 1 ? $orders->first()->customer?->address : null)),
                'delivery_staff_id' => $validated['delivery_staff_id'],
                'created_by' => $actor->id,
                'scheduled_delivery_date' => $validated['scheduled_delivery_date'],
                'status' => 'pending',
                'note' => $validated['note'] ?? null,
            ]);
            $slip->update(['export_code' => $this->datedCode('PXH', $slip->id, $slip->created_at)]);

            foreach ($packages as $package) {
                ExportItem::query()->create([
                    'export_id' => $slip->id,
                    'vn_package_id' => $package->id,
                ]);
            }

            VnPackage::query()->whereIn('id', $packages->pluck('id'))->update([
                'delivery_status' => $pickup ? 'export_preparing' : 'export_task_created',
            ]);

            $addresses = $packages->mapWithKeys(fn (VnPackage $package) => [
                $package->id => $package->paymentVoucher?->deliveryRequest?->address?->only(self::RECIPIENT_FIELDS),
            ])->filter();
            $vouchers = $packages->pluck('paymentVoucher')->filter()->unique('id');
            $this->audit('create_shipping_task', $task, [
                'delivery_staff_id' => $actor->id,
                'created_by' => $actor->id,
                'order_ids' => $orderIds,
                'vn_package_ids' => $packages->pluck('id')->all(),
                'export_slip_id' => $slip->id,
                'delivery_snapshot' => [
                    'addresses' => $addresses->isEmpty() ? null : Crypt::encryptString($addresses->toJson(JSON_THROW_ON_ERROR)),
                    'voucher_ids' => $voucherIds,
                    'domestic_shipping_vnd' => $pickup ? 0 : $this->settledPaymentSummaryService->summarize($vouchers)['domestic_shipping_total'],
                ],
            ] + $confirmation);

            return $this->loadTask($task->id);
        }, 3);
    }

    public function creationTask(string $key): ?ShippingTask
    {
        $this->ensurePermission('shipping_tasks.create');
        $taskId = $this->creationTaskId($key, (int) Auth::id());

        return $taskId ? $this->loadTask($taskId) : null;
    }

    public function creationTaskId(string $key, int $actor): ?int
    {
        $id = Str::isUuid($key) ? $this->creationAudit($key, $actor)->value('entity_id') : null;

        return $id === null ? null : (int) $id;
    }

    private function creationAudit(string $key, int $actor): Builder
    {
        return AuditLog::query()->where('user_id', $actor)->where('action', 'create_shipping_task')
            ->where('entity_type', 'ShippingTask')->where('after_data->ghn_confirmation_key', $key);
    }

    public function tasks(array $filter, int $page, int $first): array
    {
        $this->ensurePermission('shipping_tasks.read');
        $sortField = in_array($filter['sort_field'] ?? null, ['task_code', 'created_at', 'scheduled_delivery_date'], true)
            ? $filter['sort_field']
            : 'created_at';
        $sortDirection = strtolower((string) ($filter['sort_direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $query = ShippingTask::query()
            ->with(['deliveryStaff', 'warehouse', 'creator', 'exportSlip', 'taskOrders.order.customer'])
            ->withSum('taskOrders as total_packages', 'package_count')
            ->withSum('taskOrders as total_weight', 'total_weight')
            ->withSum('taskOrders as total_value', 'total_value')
            ->when($this->filled($filter, 'search'), function (Builder $query) use ($filter) {
                $search = trim((string) $filter['search']);
                $query->where(function (Builder $nested) use ($search) {
                    $nested->where('task_code', 'like', "%{$search}%")
                        ->orWhere('carrier_name', 'like', "%{$search}%")
                        ->orWhereHas('deliveryStaff', function (Builder $staff) use ($search) {
                            $staff->where('name', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%");
                        })
                        ->orWhereHas('exportSlip', fn (Builder $slip) => $slip->where('export_code', 'like', "%{$search}%"));
                });
            })
            ->when($this->filled($filter, 'status'), fn (Builder $query) => $filter['status'] === 'awaiting_handover'
                ? $query->whereIn('status', ['created', 'preparing']) : $query->where('status', $filter['status']))
            ->when($this->filled($filter, 'carrier_code'), fn (Builder $query) => $query->where('carrier_code', $filter['carrier_code']))
            ->when($this->filled($filter, 'delivery_staff_id'), fn (Builder $query) => $query->where('delivery_staff_id', $filter['delivery_staff_id']))
            ->tap(fn (Builder $query) => BusinessDay::constrain($query, 'created_at', $filter['date_from'] ?? null, $filter['date_to'] ?? null))
            ->orderBy($sortField, $sortDirection)
            ->orderBy('id', $sortDirection);
        $statsQuery = (clone $query)->reorder()->setEagerLoads([])->select([]);
        $paginator = $query->paginate($first, ['shipping_tasks.*'], 'page', $page);
        $stats = $statsQuery
            ->selectRaw('COUNT(*) as total_tasks')
            ->selectRaw("SUM(CASE WHEN status IN ('created', 'preparing') THEN 1 ELSE 0 END) as preparing")
            ->selectRaw("SUM(CASE WHEN status = 'ready_for_pickup' THEN 1 ELSE 0 END) as ready_for_pickup")
            ->selectRaw("SUM(CASE WHEN status = 'in_transit' THEN 1 ELSE 0 END) as in_transit")
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->first();

        return [
            'data' => collect($paginator->items())->map(fn (ShippingTask $task) => $this->taskRow($task))->all(),
            'stats' => [
                'total_tasks' => (int) ($stats?->total_tasks ?? 0),
                'ready_for_pickup' => (int) ($stats?->ready_for_pickup ?? 0),
                'preparing' => (int) ($stats?->preparing ?? 0),
                'in_transit' => (int) ($stats?->in_transit ?? 0),
                'completed' => (int) ($stats?->completed ?? 0),
                'cancelled' => (int) ($stats?->cancelled ?? 0),
            ],
            'paginatorInfo' => $this->paginatorInfo($paginator),
        ];
    }

    public function task(int|string $id): array
    {
        $this->ensurePermission('shipping_tasks.read');

        return $this->taskRow($this->loadTask((int) $id, true), true);
    }

    public function bankReview(PaymentVoucher $voucher): bool
    {
        return $voucher->paymentIntents()->where('provider', 'sepay')
            ->whereHas('webhookEvents', fn ($events) => $events->whereIn('status',
                ['received', 'processing', 'retryable_failed', 'reconciliation_needed']))->exists();
    }

    public function collectPickup($_, array $args): array
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $input = $args['input'];
        $this->ensurePermission('shipping_tasks.read');
        $this->ensurePermission('payments.confirm');
        try {
            return DB::transaction(function () use ($input) {
                // Serialize with CustomerFinanceService, manual receipts and the SePay consumer.
                $customer = \App\Models\Customer::whereIn('id', PaymentVoucher::select('customer_id')
                    ->whereKey($input['voucher']))->lockForUpdate()->firstOrFail();
                $task = ShippingTask::whereKey($input['task'])->lockForUpdate()->firstOrFail();
                $actor = User::with('role')->whereKey(Auth::id())->lockForUpdate()->first();
                abort_unless($actor && $actor->status === 'active', 403, 'Tài khoản không còn hoạt động.');
                foreach (['shipping_tasks.read', 'payments.confirm'] as $permission) {
                    app(PermissionService::class)->authorize($actor, $permission);
                }
                abort_unless((string) $task->vn_warehouse_id === $input['warehouse'], 409, 'Kho nhận đã thay đổi.');
                $vouchers = $this->pickup->lockedVouchers($task, $this->taskCreationRecord($task), PickupDispatch::READY);
                $v = $vouchers->get($input['voucher']);
                abort_unless($v && (int) $v->customer_id === $customer->id, 409, 'Phiếu không thuộc nhiệm vụ.');
                $cash = $input['method'] === 'CASH';
                $amount = $input['amount'];
                $note = trim($input['note'] ?? '');
                abort_unless(preg_match('/^[a-zA-Z0-9_-]{16,64}$/D', $input['key']) && mb_strlen($note) <= 500
                    && $amount > 0 && (float) $amount === floor($amount), 422, 'Kiểm tra mã yêu cầu, số tiền và ghi chú.');
                $key = hash('sha256', 'pickup:'.$task->id.':'.$v->id.':'.$input['key']);
                $replay = $cash && $v->transactions()->where('manual_idempotency_key', $key)->lockForUpdate()->exists();
                $remaining = (int) $v->remaining_amount;
                if (! $replay) {
                    abort_unless($remaining > 0 && $input['expected'] == $remaining && $amount <= $remaining
                        && ($cash || $amount == $remaining) && $this->pickup->approval($v) === 'approved',
                        409, 'Công nợ hoặc phê duyệt đã thay đổi. Vui lòng tải lại phiếu.');
                    abort_if($this->bankReview($v), 409, 'Có giao dịch ngân hàng đang xử lý hoặc cần đối soát.');
                }
                if ($cash) {
                    if (! $replay && $amount == $remaining) {
                        app(PermissionService::class)->authorize($actor, 'invoices.create');
                    }
                    $paid = app(\App\Services\Payments\PaymentVoucherService::class)->confirmTransaction($v->id, [
                        'amount' => $amount, 'payment_method' => 'cash', 'note' => $note, 'idempotency_key' => $key,
                    ]);
                    if (! $replay) {
                        $this->audit('pickup_cash_received', $task, ['voucher_id' => $v->id, 'amount' => $amount,
                            'transaction_id' => $paid->transactions()->where('manual_idempotency_key', $key)->value('id'),
                            'warehouse_id' => $task->vn_warehouse_id, 'remaining' => $paid->remaining_amount]);
                    }

                    return ['remaining' => $paid->remaining_amount];
                }
                abort_unless(config('sepay.direct_voucher_payment_enabled') && config('sepay.webhook_enabled'),
                    409, 'Chưa bật xác nhận chuyển khoản trực tiếp qua SePay.');
                $finance = app(\App\Services\Payments\CustomerFinanceService::class);
                $intent = $finance->createSepayIntent($customer->id, 'voucher_payment', $remaining, $key, $v->id);
                $qr = $finance->qrPayload($intent);
                abort_unless($qr['qr_url'] && $qr['display_status'] === 'pending', 409, 'QR không còn hiệu lực. Hãy làm mới.');

                return ['remaining' => $remaining, 'qr' => $qr];
            }, 3);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw new \GraphQL\Error\UserError($e->getMessage());
        }
    }

    public function cancellationOutcome(int $taskId): array
    {
        $task = ShippingTask::query()->with('exportSlip.items')->findOrFail($taskId);
        if ($task->status !== 'cancelled' || ! $task->exportSlip) {
            return [];
        }
        $ids = $this->exportHistoryItems($task->exportSlip, false)->pluck('vn_package_id')->unique()->all();
        $packages = VnPackage::query()->whereKey($ids)->with(['exportItem', 'paymentVoucher.deliveryRequest']);
        if (Schema::hasTable('payment_collection_authorizations')) {
            $packages->with('paymentVoucher.collectionAuthorization');
        }
        $eligible = VnPackage::query()->whereKey($ids);
        $this->dispatchEligibility->constrain($eligible, settledVoucherRequired: true);
        $ready = $eligible->pluck('id')->flip();

        return $packages->orderBy('id')->get()->map(function (VnPackage $package) use ($task, $ready) {
            [$status, $reason] = match (true) {
                (int) $package->exportItem?->export_id === (int) $task->exportSlip->id =>
                    ['held', 'Kiện còn giữ liên kết xuất. Cần hoàn tất đối soát vận đơn và xác nhận hàng tại kho.'],
                $package->exportItem !== null => ['reassigned', 'Kiện đã được gắn vào phiếu xuất khác.'],
                $package->paymentVoucher?->deliveryRequest?->delivery_method === DeliveryRequest::METHOD_PICKUP =>
                    ($why = $this->pickup->reason($package, (int) $package->cnPackage?->order?->customer_id))
                        ? ['blocked', $why] : ['ready', 'Kiện đã trở lại hàng chờ nhận tại kho.'],
                $ready->has($package->id) => ['ready', 'Kiện đã trở lại danh sách sẵn sàng xuất.'],
                default => ['blocked', $this->dispatchEligibility->releasedPackageBlockReason($package)],
            };

            return ['id' => (string) $package->id, 'tracking_number' => $package->tracking_number_snapshot,
                'status' => $status, 'reason' => $reason];
        })->all();
    }

    public function updateStatus(int|string $id, string $status, ?string $note = null, bool $warehouseConfirmed = false, ?string $reason = null): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        $status = strtolower(trim($status));
        if ($status === ShippingTask::STATUS_CANCELLED) {
            $permissions = app(PermissionService::class);
            abort_unless($permissions->allows(Auth::user(), 'shipping_tasks.update')
                || $permissions->allows(Auth::user(), 'exports.cancel')
                || $permissions->allows(Auth::user(), 'export.cancel'), 403, 'Bạn không có quyền hủy nhiệm vụ.');
        } else {
            $this->ensurePermission($status === ShippingTask::STATUS_COMPLETED ? 'shipping_tasks.complete' : 'shipping_tasks.update');
        }

        $transitions = [
            ShippingTask::STATUS_CREATED => [ShippingTask::STATUS_PREPARING, ShippingTask::STATUS_IN_TRANSIT, ShippingTask::STATUS_CANCELLED],
            ShippingTask::STATUS_PREPARING => [ShippingTask::STATUS_IN_TRANSIT, ShippingTask::STATUS_CANCELLED],
            ShippingTask::STATUS_IN_TRANSIT => ['start_delivery', ShippingTask::STATUS_COMPLETED],
            ShippingTask::STATUS_COMPLETED => [],
            ShippingTask::STATUS_CANCELLED => [],
        ];

        return DB::transaction(function () use ($id, $status, $transitions, $note, $warehouseConfirmed, $reason) {
            $task = ShippingTask::query()->with('exportSlip.items')->lockForUpdate()->findOrFail($id);
            $currentStatus = (string) $task->status;
            $pickup = $task->delivery_method === PickupDispatch::METHOD && $task->carrier_code === 'pickup';
            if ($status === PickupDispatch::READY) {
                $actor = User::with('role')->whereKey(Auth::id())->lockForUpdate()->first();
                abort_unless($actor && $actor->status === 'active', 403, 'Tài khoản không còn hoạt động.');
                app(PermissionService::class)->authorize($actor, 'shipping_tasks.update');
                $ids = $this->pickup->prepare($task, $this->taskCreationRecord($task));
                $this->audit('update_shipping_task_status', $task, [
                    'from' => $currentStatus, 'to' => $status, 'package_ids' => $ids,
                    'vn_warehouse_id' => $task->vn_warehouse_id, 'export_slip_id' => $task->exportSlip->id,
                ]);

                return $this->taskRow($this->loadTask($task->id));
            }
            if ($pickup) {
                $transitions[PickupDispatch::READY] = [ShippingTask::STATUS_CANCELLED];
            }
            abort_if(($pickup || $currentStatus === PickupDispatch::READY) && $status !== ShippingTask::STATUS_CANCELLED, 409, 'Nhiệm vụ nhận tại kho không bàn giao qua luồng vận chuyển.');
            $legacyCancellation = $status === 'cancelled' && $currentStatus === 'cancelled'
                && $task->exportSlip?->items->isNotEmpty();
            if ($status === $currentStatus && ! $legacyCancellation) {
                return $this->taskRow($this->loadTask((int) $task->id));
            }
            if (! $legacyCancellation && ! in_array($status, $transitions[$currentStatus] ?? [], true)) {
                throw new HttpException(422, 'Không thể chuyển nhiệm vụ từ trạng thái hiện tại sang trạng thái đã chọn.');
            }

            $packages = $this->lockedPackages($task);
            $carrierOrderCode = null;
            $labels = app(GhnTaskStagingLabel::class);
            $tracked = $labels->hasCarrierReservation($task)
                || $this->currentShipments($task->deliveryRequests()->pluck('id'))->where('carrier_code', 'ghn')->whereNotNull('carrier_order_id')->exists();
            if ($status === 'start_delivery') {
                abort_if($tracked || $task->cod_amount > 0, 409, 'Đồng bộ trạng thái giao hàng từ GHN.');
                if ($this->dispatchPhase($task) === 'handed_over') {
                    $this->audit('shipping_task_delivery_started', $task, ['from' => $currentStatus, 'to' => $currentStatus]);
                }

                return $this->taskRow($this->loadTask((int) $task->id));
            }
            abort_if($status === ShippingTask::STATUS_COMPLETED && $tracked, 409,
                'Đồng bộ kết quả giao hàng từ GHN trên nhiệm vụ.');
            if ($status === ShippingTask::STATUS_CANCELLED) {
                $dispatch = Schema::hasTable('ghn_staging_dispatches')
                    ? GhnStagingDispatch::query()->where('shipping_task_id', $task->id)
                        ->whereIn('state', ['sending', 'uncertain', 'created'])->lockForUpdate()->first()
                    : null;
                abort_unless($warehouseConfirmed, 422, 'Xác nhận kiện còn tại kho và chưa bàn giao.');
                $note = trim($note ?? '');
                Validator::make(['reason' => $reason, 'note' => $note], [
                    'reason' => ['required', Rule::in(['created_by_mistake', 'incorrect_delivery_details', 'change_delivery_method',
                        'change_carrier', 'postpone_delivery', 'other'])],
                    'note' => ['required_if:reason,other', 'nullable', 'string', 'max:500'],
                ], [
                    'reason.required' => 'Chọn lý do hủy nhiệm vụ.',
                    'reason.in' => 'Lý do hủy nhiệm vụ không hợp lệ.',
                    'note.required_if' => 'Nhập ghi chú khi chọn lý do khác.',
                    'note.max' => 'Ghi chú tối đa 500 ký tự.',
                ])->validate();
                $cancellation = ['reason' => $reason, 'note' => $note === '' ? null : $note, 'warehouse_confirmed' => true];
                $expected = $legacyCancellation ? ['export_cancelled'] : ['export_task_created', 'export_preparing'];
                abort_if($packages->contains(fn (VnPackage $package) => ! in_array($package->delivery_status, $expected, true))
                    || ($legacyCancellation && AuditLog::query()->whereIn('entity_type', ['ShippingTask', ShippingTask::class])
                        ->where('entity_id', $task->id)->whereIn('after_data->to', ['in_transit', 'completed', 'delivery_failed', 'returned'])->exists()),
                    409, 'Không thể xác nhận các kiện này chưa rời kho.');
                abort_if(Schema::hasTable('payment_collection_authorizations') && \App\Models\PaymentCollectionAuthorization::query()
                    ->where('shipping_task_id', $task->id)->whereNotNull('handed_over_at')->lockForUpdate()->first(),
                    409, 'Nhiệm vụ đã bàn giao phải được xử lý theo luồng hoàn hàng.');
                $carrierOrderCode = $dispatch?->order_code ?? ($labels->view($task)['order_code'] ?? null);
                $carrierShipments = $this->currentShipments($task->deliveryRequests()->pluck('id'))->whereNotNull('carrier_order_id');
                abort_if($carrierShipments->when($carrierOrderCode, fn (Builder $query) => $query->where('carrier_order_id', '!=', $carrierOrderCode))->exists(),
                    409, 'Cần xác minh vận đơn đã hủy với hãng vận chuyển.');
                if ($dispatch) {
                    abort_unless($dispatch->state === 'created' && $dispatch->order_code, 409, 'Cần đối soát kết quả cấp mã GHN trước khi hủy.');
                    app(GhnStagingDispatchService::class)->cancelBeforeHandover($task, $dispatch, $cancellation);

                    return $this->taskRow($this->loadTask((int) $task->id));
                }
                $carrierOrderCode = $labels->assertReleaseAllowed($task, false, allowCarrierCancellation: ! $legacyCancellation);
            }
            if ($status === ShippingTask::STATUS_IN_TRANSIT) {
                $labels->assertNoCancellationInProgress($task);
                if ($task->delivery_method !== 'warehouse_pickup') {
                    abort_unless($warehouseConfirmed, 422, 'Xác nhận đã bàn giao kiện thực tế cho đơn vị vận chuyển.');
                    $labels->assertHandoverAllowed($task);
                }
            }
            if ($status === ShippingTask::STATUS_COMPLETED) {
                abort_if($packages->contains('delivery_status', 'delivery_failed'), 409, 'Cần xử lý các kiện giao thất bại trước.');
            }
            $finalStatus = $status === 'completed' && $this->hasReleasedPackages($task) ? 'partially_delivered' : $status;
            if ($pickup) {
                $this->pickup->release($task);
            }
            $releasedDeliveryStatus = $pickup || $finalStatus === 'partially_delivered' ? null : $this->dispatchEligibility->transition($task, $status);
            if ($status === ShippingTask::STATUS_CANCELLED) {
                if ($releasedDeliveryStatus === null) {
                    $this->dispatchEligibility->archiveExportReservation($task);
                }
                $this->restoreWarehousePackages($packages, $releasedDeliveryStatus);
            }
            $task->update(['status' => $finalStatus]);
            $requestStatus = match ($status) {
                ShippingTask::STATUS_IN_TRANSIT => 'shipped',
                ShippingTask::STATUS_COMPLETED => 'delivered',
                ShippingTask::STATUS_CANCELLED => $releasedDeliveryStatus === 'waiting_payment'
                    ? DeliveryRequest::STATUS_AWAITING_PAYMENT
                    : DeliveryRequest::STATUS_READY_TO_SHIP,
                default => DeliveryRequest::STATUS_PROCESSING,
            };
            if (! $pickup && $finalStatus !== 'partially_delivered') {
                $deliveryRequestIds = $task->deliveryRequests()->pluck('id');
                $task->deliveryRequests()->update([
                    'status' => $requestStatus,
                    'shipping_task_id' => $status === ShippingTask::STATUS_CANCELLED ? null : $task->id,
                ]);
                if (in_array($status, [ShippingTask::STATUS_IN_TRANSIT, ShippingTask::STATUS_COMPLETED, ShippingTask::STATUS_CANCELLED], true)) {
                    $this->currentShipments($deliveryRequestIds)->update(['status' => match ($status) {
                        ShippingTask::STATUS_IN_TRANSIT => 'in_transit',
                        ShippingTask::STATUS_COMPLETED => 'delivered',
                        default => 'cancelled',
                    }]);
                }
            }
            $slipStatus = match ($status) {
                ShippingTask::STATUS_IN_TRANSIT => 'in_transit',
                ShippingTask::STATUS_COMPLETED => 'delivered',
                ShippingTask::STATUS_CANCELLED => 'cancelled',
                default => 'pending',
            };
            $deliveryStatus = match ($status) {
                ShippingTask::STATUS_PREPARING => 'export_preparing',
                ShippingTask::STATUS_IN_TRANSIT => 'in_delivery',
                ShippingTask::STATUS_COMPLETED => 'delivered',
                default => 'export_task_created',
            };
            if ($task->exportSlip) {
                $task->exportSlip->update(['status' => $finalStatus === 'partially_delivered' ? $finalStatus : $slipStatus]);
                if ($status !== ShippingTask::STATUS_CANCELLED) {
                    VnPackage::query()->whereKey($packages->modelKeys())->update(['delivery_status' => $deliveryStatus]);
                }
                if ($status === ShippingTask::STATUS_COMPLETED) {
                    app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($task->exportSlip->items->pluck('vn_package_id')->all());
                }
            }
            if ($finalStatus === 'partially_delivered') {
                $this->dispatchEligibility->finishReturnedDispatch($task, true);
                $this->syncPackageRequests($task, $packages, true);
            }

            $this->audit('update_shipping_task_status', $task, [
                'from' => $currentStatus,
                'to' => $finalStatus,
                'package_ids' => $packages->modelKeys(),
                ...($status === ShippingTask::STATUS_IN_TRANSIT && $warehouseConfirmed ? ['warehouse_handed_over' => true] : []),
                ...($status === ShippingTask::STATUS_CANCELLED ? $cancellation + ['ghn_order_code' => $carrierOrderCode] : []),
            ]);

            return $this->taskRow($this->loadTask((int) $task->id));
        }, 3);
    }

    public function updatePackages(int $id, string $action, array $packageIds, string $evidence, bool $inspectionPassed = false): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $permission = match ($action) {
            'failure' => 'payment_collection.report_delivery',
            'receive_return' => 'payment_collection.receive_return',
            'delivered' => 'shipping_tasks.complete',
            'retry' => 'shipping_tasks.update',
            default => throw new HttpException(422, 'Thao tác giao hàng không hợp lệ.'),
        };
        $this->ensurePermission($permission);
        abort_if($action === 'receive_return' && ! $inspectionPassed, 422, 'Kho phải xác nhận đã nhận lại kiện và kiểm tra đạt.');
        $data = Validator::make(['ids' => $packageIds, 'evidence' => trim($evidence)], [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer', 'distinct'],
            'evidence' => [in_array($action, ['failure', 'receive_return'], true) ? 'required' : 'nullable', 'string', 'max:500'],
        ])->validate();
        $packageIds = collect($this->normalizeIds($data['ids']));
        $target = match ($action) {
            'failure' => 'delivery_failed', 'retry' => 'in_delivery',
            'delivered' => 'delivered', 'receive_return' => 'returned',
        };

        return DB::transaction(function () use ($id, $action, $packageIds, $target, $data) {
            $task = ShippingTask::query()->with('exportSlip.items')->lockForUpdate()->findOrFail($id);
            $packages = $this->lockedPackages($task);
            $selected = $packages->whereIn('id', $packageIds);
            if ($action === 'receive_return' && $task->exportSlip) {
                $alreadyReleased = DB::table('collection_released_exports')->where('export_id', $task->exportSlip->id)
                    ->whereIn('vn_package_id', $packageIds)->count();
                if ($alreadyReleased === $packageIds->count() && $task->status !== 'cancelled') {
                    return $this->taskRow($this->loadTask($id));
                }
            }
            if ($selected->count() === $packageIds->count() && $selected->every(fn (VnPackage $package) => $package->delivery_status === $target)
                && $action !== 'receive_return') {
                return $this->taskRow($this->loadTask($id));
            }
            abort_unless(in_array($task->status, ['in_transit', 'delivery_failed', 'returned'], true)
                && $selected->count() === $packageIds->count() && $task->delivery_method !== 'warehouse_pickup', 409,
                'Các kiện không thuộc nhiệm vụ đang giao hoặc đang chờ nhận lại.');
            $labels = app(GhnTaskStagingLabel::class);
            abort_if(($action !== 'receive_return' && ($labels->hasCarrierReservation($task)
                || $this->currentShipments($task->deliveryRequests()->pluck('id'))->where('carrier_code', 'ghn')->whereNotNull('carrier_order_id')->exists()))
                || (float) $task->cod_amount > 0 || (Schema::hasTable('ghn_staging_dispatches')
                && GhnStagingDispatch::query()->where('shipping_task_id', $id)->whereIn('state', ['sending', 'uncertain', 'created'])->exists()),
                409, 'Đồng bộ tiến trình vận đơn qua luồng xác minh GHN.');
            $allowed = match ($action) {
                'retry' => ['delivery_failed', 'in_delivery'],
                'receive_return' => ['delivery_failed', 'returned'],
                default => ['in_delivery', $target],
            };
            abort_if($selected->contains(fn (VnPackage $package) => ! in_array($package->delivery_status, $allowed, true)),
                409, 'Trạng thái kiện không phù hợp với thao tác.');

            $from = $task->status;
            if ($action === 'receive_return') {
                $labels->assertReleaseAllowed($task, true);
                abort_if($selected->contains(fn (VnPackage $package) => ! $package->received_at
                    || ! in_array($package->error_resolution_status, [null, 'resolved'], true)),
                    422, 'Có kiện có ngoại lệ kho cần xử lý trước khi xác nhận.');
                $this->dispatchEligibility->archiveExportReservation($task, $packageIds);
                VnPackage::query()->whereKey($selected->modelKeys())->update(['inspection_status' => VnPackage::STATUS_INSPECTED]);
                $this->restoreWarehousePackages($selected);
                $packages = $packages->whereNotIn('id', $packageIds);
            } else {
                VnPackage::query()->whereKey($selected->modelKeys())->update(['delivery_status' => $target]);
                foreach ($selected as $package) {
                    $package->delivery_status = $target;
                }
                if ($action === 'delivered') {
                    app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($selected->modelKeys());
                }
            }
            $released = $this->hasReleasedPackages($task);
            $status = match (true) {
                $packages->contains('delivery_status', 'in_delivery') => 'in_transit',
                $packages->contains('delivery_status', 'delivery_failed') => 'delivery_failed',
                $packages->contains('delivery_status', 'returned') => 'returned',
                $packages->isEmpty() => 'returned',
                $released => 'partially_delivered',
                default => 'completed',
            };
            if ($action === 'delivered') {
                if ($status === 'completed') {
                    $this->dispatchEligibility->transition($task, ShippingTask::STATUS_COMPLETED);
                } else {
                    $this->dispatchEligibility->recordPartialDelivery($task);
                }
            }
            if ($action === 'failure' || ($action === 'retry' && ! $packages->contains('delivery_status', 'delivery_failed'))) {
                $this->dispatchEligibility->markDeliveryFailure($task, $action === 'failure');
            }
            if ($released && ($packages->isEmpty() || $status === 'partially_delivered')) {
                $this->dispatchEligibility->finishReturnedDispatch($task, $packages->isNotEmpty());
            }
            $task->update(['status' => $status]);
            $task->exportSlip->update(['status' => $status === 'completed' ? 'delivered' : $status]);
            $this->syncPackageRequests($task, $packages, $released);
            $this->audit('shipping_packages_'.$action, $task, [
                'from' => $from, 'to' => $status, 'package_ids' => $packageIds->all(), 'evidence' => $data['evidence'],
            ]);

            return $this->taskRow($this->loadTask($id));
        }, 3);
    }

    /** Apply only a status verified against this task's Staging label, under the task lock. */
    public function applyVerifiedLabelStatus(ShippingTask $task, string $orderCode, ?string $carrierStatus): void
    {
        $mapped = match ($carrierStatus) {
            'picked', 'storing', 'transporting', 'sorting', 'delivering' => ['in_transit', 'in_transit', 'shipped', 'in_delivery'],
            'delivered' => ['completed', 'delivered', 'delivered', 'delivered'],
            'delivery_fail' => ['delivery_failed', 'delivery_failed', 'delivery_failed', 'delivery_failed'],
            'waiting_to_return', 'return', 'return_transporting', 'return_sorting', 'returning', 'return_fail' =>
                ['returning', 'returning', 'returning', 'returning'],
            'returned' => ['returned', 'returned', 'returned', 'returned'],
            default => null,
        };
        if (! $mapped || $task->cod_amount > 0 || $task->delivery_method === 'warehouse_pickup'
            || in_array($task->status, ['completed', 'cancelled', 'returned', 'partially_delivered'], true)) {
            return;
        }
        [$status, $slipStatus, $requestStatus, $packageStatus] = $mapped;
        $packages = $this->lockedPackages($task->loadMissing('exportSlip.items'));
        if ($packages->isEmpty() || ($status === $task->status && $packages->every(fn ($package) => $package->delivery_status === $packageStatus))) {
            return;
        }
        if (in_array($task->status, ['created', 'preparing'], true)) {
            $this->dispatchEligibility->transition($task, ShippingTask::STATUS_IN_TRANSIT);
        }
        if ($status === ShippingTask::STATUS_COMPLETED) {
            $this->dispatchEligibility->transition($task, $status);
        }
        if ($status === 'delivery_failed' || $task->status === 'delivery_failed') {
            $this->dispatchEligibility->markDeliveryFailure($task, $status === 'delivery_failed');
        }
        $from = $task->status;
        $affected = $packages->where('delivery_status', '!=', 'delivered')->modelKeys();
        VnPackage::query()->whereKey($affected)->update(['delivery_status' => $packageStatus,
            ...($carrierStatus === 'returned' ? ['inspection_status' => VnPackage::STATUS_PENDING] : []),
        ]);
        $task->update(['status' => $status]);
        $task->exportSlip?->update(['status' => $slipStatus]);
        $requestIds = $task->deliveryRequests()->pluck('id');
        $task->deliveryRequests()->update(['status' => $requestStatus]);
        $this->currentShipments($requestIds)->where('carrier_order_id', $orderCode)->update(['status' => $slipStatus]);
        if ($status === ShippingTask::STATUS_COMPLETED) {
            app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($affected);
        }
        $this->audit(match (true) {
            $status === 'delivery_failed' => 'shipping_packages_failure',
            $status === 'completed' => 'shipping_packages_delivered',
            $from === 'delivery_failed' && $status === 'in_transit' => 'shipping_packages_retry',
            default => 'shipping_task_ghn_sync',
        }, $task, ['from' => $from, 'to' => $status, 'package_ids' => $affected, 'carrier_status' => $carrierStatus]);
    }

    private function lockedPackages(ShippingTask $task): Collection
    {
        return VnPackage::query()->whereKey($task->exportSlip?->items->pluck('vn_package_id')->all() ?? [])
            ->orderBy('id')->lockForUpdate()->get();
    }

    private function hasReleasedPackages(ShippingTask $task): bool
    {
        return $task->exportSlip && Schema::hasTable('collection_released_exports')
            && DB::table('collection_released_exports')->where('export_id', $task->exportSlip->id)->exists();
    }

    private function restoreWarehousePackages(Collection $packages, ?string $status = null): void
    {
        foreach ($packages as $package) {
            $package->update(['delivery_status' => $status ?? ($package->payment_status === 'paid' ? 'ready_for_delivery' : 'waiting_payment')]);
        }
    }

    private function currentShipments(Collection $requestIds): Builder
    {
        return Shipment::query()->whereIn('delivery_request_id', $requestIds)
            ->whereNotIn('status', ['cancelled', 'cancel', 'returned', 'delivered', 'partially_delivered']);
    }

    private function syncPackageRequests(ShippingTask $task, Collection $packages, bool $released): void
    {
        $returnedVoucherIds = $released ? DB::table('collection_released_exports')
            ->join('vn_packages', 'vn_packages.id', '=', 'collection_released_exports.vn_package_id')
            ->where('export_id', $task->exportSlip->id)->pluck('vn_packages.payment_voucher_id') : collect();
        foreach ($task->deliveryRequests()->with('paymentVoucher')->lockForUpdate()->get() as $request) {
            $group = $packages->where('payment_voucher_id', $request->payment_voucher_id);
            $hasReturns = $returnedVoucherIds->contains($request->payment_voucher_id);
            $status = match (true) {
                $group->contains('delivery_status', 'in_delivery') => 'shipped',
                $group->contains('delivery_status', 'delivery_failed') => 'delivery_failed',
                $group->contains('delivery_status', 'returned') => 'returned',
                $hasReturns => $request->paymentVoucher?->status === PaymentVoucher::STATUS_PAID
                    ? DeliveryRequest::STATUS_READY_TO_SHIP : DeliveryRequest::STATUS_AWAITING_PAYMENT,
                default => 'delivered',
            };
            $reopen = in_array($status, [DeliveryRequest::STATUS_READY_TO_SHIP, DeliveryRequest::STATUS_AWAITING_PAYMENT], true);
            $request->update(['status' => $status, 'shipping_task_id' => $reopen ? null : $task->id]);
            $this->currentShipments(collect([$request->id]))->update(['status' => match (true) {
                $reopen => $group->isEmpty() ? 'returned' : 'partially_delivered',
                $status === 'shipped' => 'in_transit',
                default => $status,
            }]);
        }
    }

    public function slips(array $filter, int $page, int $first): array
    {
        $this->ensurePermission('export_slips.read');
        $sortDirection = strtolower((string) ($filter['sort_direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $query = ExportSlip::query()
            ->whereNotNull('shipping_task_id')
            ->with(['task.deliveryStaff', 'task.warehouse', 'task.taskOrders.order.customer', 'creator', 'items.package.paymentVoucherPackage'])
            ->when($this->filled($filter, 'search'), function (Builder $query) use ($filter) {
                $search = trim((string) $filter['search']);
                $query->where(function (Builder $nested) use ($search) {
                    $nested->where('export_code', 'like', "%{$search}%")
                        ->orWhereHas('task', function (Builder $task) use ($search) {
                            $task->where('task_code', 'like', "%{$search}%")
                                ->orWhere('carrier_name', 'like', "%{$search}%")
                                ->orWhereHas('deliveryStaff', function (Builder $staff) use ($search) {
                                    $staff->where('name', 'like', "%{$search}%")
                                        ->orWhere('phone', 'like', "%{$search}%");
                                });
                        });
                });
            })
            ->when($this->filled($filter, 'status'), fn (Builder $query) => $query->whereHas('task', fn (Builder $task) =>
                $filter['status'] === 'awaiting_handover' ? $task->whereIn('status', ['created', 'preparing']) : $task->where('status', $filter['status'])))
            ->when($this->filled($filter, 'carrier_code'), fn (Builder $query) => $query->whereHas('task', fn (Builder $task) => $task->where('carrier_code', $filter['carrier_code'])))
            ->when($this->filled($filter, 'delivery_staff_id'), fn (Builder $query) => $query->whereHas('task', fn (Builder $task) => $task->where('delivery_staff_id', $filter['delivery_staff_id'])))
            ->tap(fn (Builder $query) => BusinessDay::constrain($query, 'created_at', $filter['date_from'] ?? null, $filter['date_to'] ?? null))
            ->orderBy('created_at', $sortDirection)
            ->orderBy('id', $sortDirection);
        $paginator = $query->paginate($first, ['exports.*'], 'page', $page);
        $attempts = DB::table('export_items')->select('export_id', 'vn_package_id');
        if (Schema::hasTable('collection_released_exports')) {
            $attempts->unionAll(DB::table('collection_released_exports')->select('export_id', 'vn_package_id'));
        }
        $packageStats = ExportSlip::query()
            ->whereNotNull('exports.shipping_task_id')
            ->leftJoinSub($attempts, 'attempts', 'attempts.export_id', '=', 'exports.id')
            ->leftJoin('vn_packages', 'vn_packages.id', '=', 'attempts.vn_package_id')
            ->selectRaw('COUNT(DISTINCT exports.id) as total_slips')
            ->selectRaw('COUNT(attempts.vn_package_id) as total_packages')
            ->selectRaw('COALESCE(SUM(vn_packages.actual_weight), 0) as total_weight')
            ->first();
        $totalValue = ShippingTaskOrder::query()
            ->join('shipping_tasks', 'shipping_tasks.id', '=', 'shipping_task_orders.shipping_task_id')
            ->join('exports', 'exports.shipping_task_id', '=', 'shipping_tasks.id')
            ->sum('shipping_task_orders.total_value');

        return [
            'data' => collect($paginator->items())->map(fn (ExportSlip $slip) => $this->slipRow($slip))->all(),
            'stats' => [
                'total_slips' => (int) ($packageStats?->total_slips ?? 0),
                'total_packages' => (int) ($packageStats?->total_packages ?? 0),
                'total_weight' => round((float) ($packageStats?->total_weight ?? 0), 3),
                'total_value' => (float) $totalValue,
            ],
            'paginatorInfo' => $this->paginatorInfo($paginator),
        ];
    }

    public function slip(int|string $id): array
    {
        $this->ensurePermission('export_slips.read');
        $slip = ExportSlip::query()
            ->whereNotNull('shipping_task_id')
            ->with([
                'task.deliveryStaff',
                'task.warehouse',
                'task.creator',
                'task.taskOrders.order.customer',
                'task.deliveryRequests.address',
                'task.deliveryRequests.shipments',
                'creator',
                'items.package.cnPackage.order.customer',
                'items.package.paymentVoucherPackage',
                'items.package.paymentVoucher.items',
                'items.package.paymentVoucher.transactions.confirmer',
            ])
            ->findOrFail($id);

        return $this->slipRow($slip, true);
    }

    public function presentTask(ShippingTask $task, bool $withDetails = false): array
    {
        return $this->taskRow($withDetails ? $this->loadTask($task->id, true) : $task, $withDetails);
    }

    public function customerHistory(Order $order): array
    {
        $packages = VnPackage::query()->whereHas('cnPackage', fn (Builder $query) => $query->where('order_id', $order->id))
            ->get(['id', 'tracking_number_snapshot', 'delivery_status'])->keyBy('id');
        $attempts = DB::table('export_items')->whereIn('vn_package_id', $packages->keys())
            ->select('export_id', 'vn_package_id', 'created_at as reserved_at')->selectRaw('NULL as released_at');
        if (Schema::hasTable('collection_released_exports')) {
            $attempts->unionAll(DB::table('collection_released_exports')->whereIn('vn_package_id', $packages->keys())
                ->select('export_id', 'vn_package_id', 'reserved_at', 'released_at'));
        }
        $rows = DB::query()->fromSub($attempts, 'attempts')
            ->join('exports', 'exports.id', '=', 'attempts.export_id')
            ->leftJoin('shipping_tasks', 'shipping_tasks.id', '=', 'exports.shipping_task_id')
            ->orderByDesc('attempts.reserved_at')->orderByDesc('attempts.export_id')
            ->get(['attempts.*', 'exports.export_code', 'exports.shipping_task_id', 'shipping_tasks.task_code',
                'shipping_tasks.delivery_method', 'shipping_tasks.status as task_status']);
        $actions = ['shipping_packages_failure' => 'delivery_failed', 'shipping_packages_retry' => 'in_delivery',
            'pickup_handover_completed' => 'delivered', 'shipping_packages_delivered' => 'delivered', 'shipping_packages_receive_return' => 'return_received'];
        $events = AuditLog::query()->where('entity_type', 'ShippingTask')->whereIn('entity_id', $rows->pluck('shipping_task_id')->filter()->unique())
            ->whereIn('action', array_keys($actions))->orderBy('created_at')->orderBy('id')->get()->groupBy('entity_id');
        $creations = $this->creationRecords()->whereIn('entity_id', $rows->pluck('shipping_task_id')->filter()->unique())
            ->get()->keyBy('entity_id');
        $addresses = $creations->map(fn (AuditLog $log) => $this->historicalAddresses((int) $log->entity_id, $log->after_data));
        $phases = ShippingTask::query()->whereKey($rows->whereNull('released_at')->pluck('shipping_task_id')->filter()->unique()->all())
            ->get()->mapWithKeys(fn (ShippingTask $task) => [$task->id => $this->dispatchPhase($task)]);

        return $rows
            ->map(fn ($row) => [
                'package_id' => $row->vn_package_id,
                'tracking_number' => $packages[$row->vn_package_id]->tracking_number_snapshot,
                'export_code' => $row->export_code, 'task_code' => $row->task_code,
                'delivery_method' => $row->delivery_method,
                'delivery_address' => $addresses->get($row->shipping_task_id, [])[$row->vn_package_id] ?? null,
                'carrier_order_code' => $creations->get($row->shipping_task_id)?->after_data['ghn_label']['order_code'] ?? null,
                'status' => $row->released_at ? ($row->task_status === 'cancelled' ? 'cancelled' : 'return_received')
                    : ($phases->get($row->shipping_task_id) === 'handed_over' && $packages[$row->vn_package_id]->delivery_status === 'in_delivery'
                        ? 'handed_over' : $packages[$row->vn_package_id]->delivery_status),
                'reserved_at' => $row->reserved_at, 'released_at' => $row->released_at,
                'events' => $events->get($row->shipping_task_id, collect())
                    ->filter(fn (AuditLog $event) => in_array((int) $row->vn_package_id, array_map('intval', $event->after_data['package_ids'] ?? []), true))
                    ->map(fn (AuditLog $event) => ['status' => $actions[$event->action], 'occurred_at' => $event->created_at])->values()->all(),
            ])->all();
    }

    private function queueOrderQuery(array $filter, bool $includeReleased = false): Builder
    {
        $packageConstraint = function ($query) use ($filter, $includeReleased) {
            $method = $filter['dispatch_method'] ?? null;
            $receive = $filter['receive_method'] ?? null;
            $showPickup = $includeReleased && ! in_array($method, ['attention', 'cod_pending', 'cod_review', 'cod_blocked'], true);
            if (in_array($method, ['attention', 'cod_pending', 'cod_review', 'cod_blocked'], true)) {
                $ready = VnPackage::query()->select('id');
                $this->dispatchEligibility->constrain($ready, settledVoucherRequired: true);
                $query->whereNotIn('vn_packages.id', $ready)->whereDoesntHave('exportItem')->where(function (Builder $blocked) use ($method) {
                    if (Schema::hasTable('payment_collection_authorizations')) {
                        $blocked->where(fn (Builder $cod) => $cod->whereNotNull('received_at')->where('payment_status', '!=', 'paid')
                            ->whereHas('paymentVoucher', fn (Builder $voucher) => $voucher
                                ->whereIn('status', [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID])
                                ->whereHas('collectionAuthorization', fn (Builder $case) => $case
                                    ->whereNull('shipping_task_id')->whereNull('handed_over_at')
                                    ->whereIn('method', DispatchEligibilityService::COD_METHODS)
                                    ->when(in_array($method, ['cod_review', 'cod_blocked'], true), fn (Builder $status) => $status
                                        ->where('status', $method === 'cod_review' ? '=' : '!=', 'requested')))));
                    } else {
                        $blocked->whereRaw('1 = 0');
                    }
                    if ($method === 'attention' && Schema::hasTable('collection_released_exports')) {
                        $blocked->orWhereExists(fn ($archive) => $archive->from('collection_released_exports')
                            ->whereColumn('collection_released_exports.vn_package_id', 'vn_packages.id'));
                    }
                });
            } elseif ($showPickup && $receive === 'pickup') {
                $this->pickup->visible($query);
            } elseif ($showPickup) {
                $query->where(fn ($visible) => $visible
                    ->where(fn ($ready) => $this->dispatchEligibility->constrain($ready, settledVoucherRequired: true))
                    ->when($receive !== 'delivery', fn ($q) => $q->orWhere(fn ($r) => $this->pickup->visible($r)))
                    ->when(Schema::hasTable('collection_released_exports'), fn ($q) => $q->orWhere(fn ($released) => $released
                        ->whereDoesntHave('paymentVoucher.deliveryRequest', fn ($r) => $r->where('delivery_method', DeliveryRequest::METHOD_PICKUP))
                        ->whereDoesntHave('exportItem')->whereNotNull('received_at')
                        ->whereIn('delivery_status', ['ready_for_delivery', 'waiting_payment'])
                        ->whereExists(fn ($archive) => $archive->from('collection_released_exports')
                            ->join('exports', 'exports.id', '=', 'collection_released_exports.export_id')
                            ->where('exports.status', 'cancelled')
                            ->whereColumn('collection_released_exports.vn_package_id', 'vn_packages.id')))));
            } else {
                $this->dispatchEligibility->constrain($query, settledVoucherRequired: true);
            }
            if (! $showPickup || $receive === 'delivery') {
                $query->whereDoesntHave('paymentVoucher.deliveryRequest', fn ($r) => $r->where('delivery_method', DeliveryRequest::METHOD_PICKUP));
            }
            if ($method === 'prepaid') {
                $query->where('payment_status', 'paid');
            } elseif (in_array($method, ['cod', 'postpaid'], true)) {
                if (! Schema::hasTable('payment_collection_authorizations')) {
                    $query->whereRaw('1 = 0');
                } else {
                    $methods = $method === 'cod' ? DispatchEligibilityService::COD_METHODS : ['postpaid'];
                    $query->where('payment_status', '!=', 'paid')->whereHas('paymentVoucher.collectionAuthorization',
                        fn (Builder $case) => $case->whereIn('method', $methods));
                }
            }
            if ($this->filled($filter, 'date_from') || $this->filled($filter, 'date_to')) {
                $query->whereHas('paymentVoucher.transactions', fn (Builder $tx) => BusinessDay::constrain(
                    $tx->where('status', \App\Models\PaymentTransaction::STATUS_CONFIRMED),
                    'received_at',
                    $filter['date_from'] ?? null,
                    $filter['date_to'] ?? null,
                ));
            }
        };

        return Order::query()
            ->with('customer')
            ->with(['cnPackages' => function ($query) use ($packageConstraint, $filter) {
                $query->when($this->filled($filter, 'carrier'), fn ($q) => $q->where('carrier', $filter['carrier']))
                    ->with(['vnPackages' => function ($query) use ($packageConstraint) {
                        $packageConstraint($query);
                        $query->with(['paymentVoucher.deliveryRequest', 'paymentVoucher.transactions', 'paymentVoucher.invoice', 'paymentVoucher.warehouse', 'paymentVoucherPackage', 'receipt.warehouse', 'cnBatch.vnBatchReceipt.warehouse']);
                        if (Schema::hasTable('payment_collection_authorizations')) {
                            $query->with(['paymentVoucher.collectionAuthorization', 'paymentVoucher.deliveryRequest']);
                        }
                    }]);
            }])
            ->whereHas('cnPackages', function (Builder $cnPackages) use ($packageConstraint, $filter) {
                $cnPackages
                    ->when($this->filled($filter, 'carrier'), fn (Builder $q) => $q->where('carrier', $filter['carrier']))
                    ->whereHas('vnPackages', $packageConstraint);
            })
            ->when(isset($filter['order_ids']) && is_array($filter['order_ids']), fn (Builder $q) => $q->whereIn('id', $filter['order_ids']))
            ->when($this->filled($filter, 'search'), function (Builder $query) use ($filter, $packageConstraint) {
                $search = trim((string) $filter['search']);
                $query->where(function (Builder $nested) use ($search, $packageConstraint) {
                    $nested->where('order_code', 'like', "%{$search}%")
                        ->orWhereHas('customer', function (Builder $customer) use ($search) {
                            $customer->where('name', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%");
                        })
                        ->orWhereHas('cnPackages.vnPackages', function (Builder $package) use ($search, $packageConstraint) {
                            $packageConstraint($package);
                            $package->where('tracking_number_snapshot', 'like', "%{$search}%");
                        });
                });
            })
            ->latest('updated_at')
            ->latest('id');
    }

    private function queueOrderRow(Order $order, ?string $filterMethod = null, ?Collection $ready = null): array
    {
        $cnPackages = $order->cnPackages;
        $packages = $cnPackages->flatMap->vnPackages->values();
        $paidAt = $packages
            ->map(fn (VnPackage $package) => $package->paymentVoucher?->transactions
                ->where('status', \App\Models\PaymentTransaction::STATUS_CONFIRMED)->max('received_at'))
            ->filter()
            ->sortDesc()
            ->first();
        $carriers = $cnPackages->flatMap(fn ($cn) => $cn->vnPackages->map(fn ($package) =>
            $package->paymentVoucher?->deliveryRequest?->delivery_method === DeliveryRequest::METHOD_PICKUP
                ? 'Nhận tại kho' : $cn->carrier))->filter()->unique()->values();

        return [
            'id' => (string) $order->id,
            'order_code' => $order->order_code,
            'tracking_numbers' => $packages->pluck('tracking_number_snapshot')->filter()->values()->all(),
            'customer_name' => $order->customer?->name ?? '-',
            'customer_phone' => $order->customer?->phone,
            'customer_address' => $order->customer?->address,
            'carrier' => $carriers->count() === 1 ? $carriers->first() : ($carriers->isEmpty() ? null : 'Nhiều đơn vị'),
            'payment_date' => $paidAt instanceof Carbon ? $paidAt : ($paidAt ? Carbon::parse($paidAt) : null),
            'package_count' => $packages->count(),
            'total_weight' => round((float) $packages->sum('actual_weight'), 3),
            'settled_value' => ($settledValue = $this->settledVoucherValue($packages)) > 0
                ? $settledValue
                : ($packages->every(fn ($package) => $package->payment_status === 'paid') ? (float) ($order->product_total_vnd ?? 0) : 0),
            'total_value' => ($paidValue = (float) $packages->sum(fn (VnPackage $package) => $this->packagePaidValue($package))) > 0
                ? $paidValue
                : (float) ($order->product_total_vnd ?? 0),
            'status' => $filterMethod === 'attention' ? 'blocked' : ($filterMethod === 'cod_pending' ? 'cod_review'
                : (in_array($filterMethod, ['cod_review', 'cod_blocked'], true) ? $filterMethod : 'pending')),
            'packages' => $packages->map(function (VnPackage $package) use ($ready, $order) {
                $voucher = $package->paymentVoucher;
                $case = $voucher?->relationLoaded('collectionAuthorization') ? $voucher->collectionAuthorization : null;
                $cod = $package->payment_status !== 'paid' && $this->dispatchEligibility->isCod($case);
                $held = $cod && $case->status === 'approved' && $case->approval_expires_at?->isFuture()
                    && ! $case->vip_cod_released_at && ! $case->returned_at;
                $request = $voucher?->deliveryRequest;
                $pickup = $request?->delivery_method === DeliveryRequest::METHOD_PICKUP;
                $reason = $pickup ? $this->pickup->reason($package, (int) $order->customer_id) : null;
                $canDispatch = $pickup ? $reason === null : ($ready === null || $ready->has($package->id));

                return [
                    ...$this->packageRow($package),
                    'dispatch_method' => $package->payment_status === 'paid' ? 'prepaid' : ($case?->method ?? 'postpaid'),
                    'remaining_vnd' => (float) ($voucher?->remaining_amount ?? 0),
                    'payment_voucher_id' => $voucher?->id,
                    'cod_held_vnd' => $held ? (int) $case->approved_vnd : null,
                    'can_dispatch' => $canDispatch,
                    'dispatch_reason' => $canDispatch ? null : ($reason ?? $this->dispatchEligibility->releasedPackageBlockReason($package)),
                    'receive_method' => $pickup ? 'pickup' : 'delivery',
                    'receive_warehouse_id' => $this->pickup->warehouse($package)?->id,
                    'voucher_code' => $voucher?->voucher_code,
                    'paid_vnd' => $voucher?->paid_amount,
                    'customer_id' => $order->customer_id,
                    'payment_plan' => $pickup ? ($request->checkout_method === 'prepaid' ? 'Thanh toán trước'
                        : ($case?->method === 'pickup'
                            ? ($canDispatch && $package->payment_status !== 'paid' ? 'Thanh toán tại kho · Đã duyệt' : 'Thanh toán tại kho')
                            : 'Thanh toán trước')) : null,
                    'dispatch_warehouse' => ($package->receipt?->warehouse ?? $package->cnBatch?->vnBatchReceipt?->warehouse
                        ?? $voucher?->warehouse)?->name,
                ];
            })->all(),
        ];
    }

    private function packageRow(VnPackage $package): array
    {
        return [
            'id' => (string) $package->id,
            'tracking_number' => $package->tracking_number_snapshot,
            'payment_status' => $package->payment_status,
            'length' => (float) ($package->actual_length ?? 0),
            'width' => (float) ($package->actual_width ?? 0),
            'height' => (float) ($package->actual_height ?? 0),
            'weight' => (float) ($package->actual_weight ?? 0),
        ];
    }

    private function queueStats(Collection $rows): array
    {
        return [
            'total_orders' => $rows->count(),
            'total_packages' => (int) $rows->sum('package_count'),
            'dispatchable_packages' => $rows->flatMap(fn (array $row) => $row['packages'])->where('can_dispatch', true)->count(),
            'total_weight' => round((float) $rows->sum('total_weight'), 3),
            'total_value' => (float) $rows->sum('settled_value'),
        ];
    }

    private function settledVoucherValue(Collection $packages): float
    {
        return (float) $packages
            ->pluck('paymentVoucher')
            ->filter(fn (?PaymentVoucher $voucher) => $voucher?->status === PaymentVoucher::STATUS_PAID
                && (float) $voucher->remaining_amount <= 0)
            ->unique('id')
            ->sum(fn (PaymentVoucher $voucher) => (float) $voucher->subtotal);
    }

    private function taskRow(ShippingTask $task, bool $withDetails = false): array
    {
        $creation = $withDetails ? $this->taskCreationRecord($task) : [];
        $items = $withDetails && $task->exportSlip ? $this->exportHistoryItems($task->exportSlip, true) : collect();
        $vouchers = $withDetails ? $this->historicalVouchers($creation, $items) : collect();
        $settledByOrder = $withDetails ? $this->taskOrderSettledValues($items, $vouchers) : [];
        $row = [
            'id' => (string) $task->id,
            'task_code' => $task->task_code,
            'export_slip_id' => $task->exportSlip ? (string) $task->exportSlip->id : null,
            'export_code' => $task->exportSlip?->export_code,
            'delivery_staff_name' => $task->deliveryStaff?->name,
            'delivery_staff_id' => $task->deliveryStaff ? (string) $task->deliveryStaff->id : null,
            'delivery_staff_phone' => $task->deliveryStaff?->phone,
            'carrier_code' => $task->carrier_code,
            'carrier_name' => $task->carrier_name,
            'warehouse_name' => $task->warehouse?->name,
            'order_count' => $task->taskOrders->count(),
            'total_packages' => (int) ($task->total_packages ?? $task->taskOrders->sum('package_count')),
            'total_weight' => (float) ($task->total_weight ?? $task->taskOrders->sum('total_weight')),
            'total_value' => (float) ($task->total_value ?? $task->taskOrders->sum('total_value')),
            'created_at' => $task->created_at,
            'scheduled_delivery_date' => $task->scheduled_delivery_date?->toDateString(),
            'status' => $task->status,
            'dispatch_phase' => $this->dispatchPhase($task),
            'note' => $task->note,
            'service_type' => $task->service_type,
            'delivery_method' => $task->delivery_method,
            'estimated_shipping_fee' => (float) ($task->estimated_shipping_fee ?? 0),
            'cod_amount' => $task->cod_amount !== null ? (float) $task->cod_amount : null,
            'transport_note' => $task->transport_note,
            'orders' => $task->taskOrders->map(fn (ShippingTaskOrder $taskOrder) => [
                'id' => (string) $taskOrder->order_id,
                'order_code' => $taskOrder->order?->order_code,
                'customer_name' => $taskOrder->order?->customer?->name,
                'package_count' => $taskOrder->package_count,
                'total_weight' => $taskOrder->total_weight,
                'total_value' => $taskOrder->total_value,
                'settled_total' => $settledByOrder[(int) $taskOrder->order_id] ?? null,
            ])->values()->all(),
        ];

        if (! $withDetails) {
            return $row;
        }

        if ($task->delivery_method === PickupDispatch::METHOD && $task->carrier_code === 'pickup') {
            if (Schema::hasTable('payment_collection_authorizations')) {
                $vouchers->load('collectionAuthorization');
            }
            $vouchers->load(['transactions' => fn ($q) => $q->where('status', 'confirmed')->latest('id')->with('confirmer')]);
            $row['pickup_detail'] = [
                'warehouse_id' => $task->vn_warehouse_id,
                'can_invoice' => app(PermissionService::class)->allows(Auth::user(), 'invoices.create'),
                'can_collect' => app(PermissionService::class)->allows(Auth::user(), 'payments.confirm'),
                'updated_at' => $task->updated_at,
                'warehouse_address' => $task->warehouse?->address,
                'vouchers' => $vouchers->map(fn ($v) => [
                    'id' => $v->id, 'code' => $v->voucher_code, 'subtotal' => $v->subtotal,
                    'deposit' => $v->deposit_applied, 'credit' => $v->customer_credit_applied,
                    'paid' => $v->paid_amount, 'remaining' => $v->remaining_amount, 'status' => $v->status,
                    'bank_review' => $this->bankReview($v),
                    'receipts' => $v->transactions->map(fn ($tx) => [
                        'code' => $tx->transaction_code, 'method' => $tx->payment_method,
                        'amount' => $tx->amount, 'at' => $tx->received_at,
                        'actor' => $tx->confirmer?->name ?: ($tx->provider ?: $tx->confirmation_source),
                    ])->values()->all(),
                    'approval' => $v->relationLoaded('collectionAuthorization') ? $this->pickup->approval($v) : 'none',
                ])->values()->all(),
            ];
        }
        $financials = $this->historicalFinancials($creation, $vouchers, $task);
        $collectedFee = $financials['domestic_shipping_total'];
        $currentFee = (float) ($task->estimated_shipping_fee ?? 0);
        $difference = round($currentFee - $collectedFee, 0);

        $row['financials'] = $financials;
        $row['delivery_address'] = $this->taskRecipient($task, $creation);
        $row['dispatch_outcome'] = $task->status === 'cancelled' ? $this->cancellationOutcome($task->id) : [];
        $row['ghn'] = [
            'mode' => strtolower(trim((string) config('services.ghn.mode', 'preview'))),
            'service_name' => $task->service_type,
            'collected_fee' => $collectedFee,
            'current_fee' => $currentFee,
            'fee_difference' => $difference,
            'fee_status' => $difference > 0 ? 'increased' : ($difference < 0 ? 'decreased' : 'matched'),
        ];
        $row['shipment'] = $this->shipmentPresentation($task);

        return $row;
    }

    private function taskOrderSettledValues(Collection $items, Collection $vouchers): array
    {
        $voucherOrders = $items
            ->map(fn (ExportItem $item) => $item->package)
            ->filter()
            ->groupBy('payment_voucher_id')
            ->map(fn (Collection $packages) => $packages
                ->map(fn (VnPackage $package) => (int) $package->cnPackage?->order_id)
                ->filter()->unique()->sort()->values());
        $totals = [];

        foreach ($vouchers as $voucher) {
            // PaymentVoucher stores one gross subtotal. When it covers several orders,
            // attribute it once to the first task order because the schema has no exact
            // allocation for voucher-level GHN/surcharge items.
            $orderId = (int) ($voucherOrders->get($voucher->id)?->first() ?? $voucher->order_id ?? 0);
            if ($orderId > 0) {
                $totals[$orderId] = ($totals[$orderId] ?? 0) + (float) $voucher->subtotal;
            }
        }

        return $totals;
    }

    private function dispatchPhase(ShippingTask $task): string
    {
        if (in_array($task->status, ['created', 'preparing'], true) && $task->delivery_method !== 'warehouse_pickup') {
            return 'awaiting_handover';
        }
        if ($task->status !== 'in_transit' || $task->delivery_method === 'warehouse_pickup') {
            return $task->status;
        }
        $status = app(GhnTaskStagingLabel::class)->view($task)['carrier_status'] ?? null;
        if ($task->cod_amount > 0 && Schema::hasTable('ghn_staging_dispatches')) {
            $status = GhnStagingDispatch::query()->where('shipping_task_id', $task->id)->where('state', 'created')
                ->value('carrier_status') ?? $status;
        }
        if ($status !== null) {
            return in_array($status, ['ready_to_pick', 'picking', 'picked'], true) ? 'handed_over' : 'in_transit';
        }
        $last = AuditLog::query()->where('entity_type', 'ShippingTask')->where('entity_id', $task->id)
            ->where(fn (Builder $query) => $query->where('action', 'shipping_task_delivery_started')
                ->orWhere('after_data->warehouse_handed_over', true))->latest('id')->first();

        return ($last?->after_data['warehouse_handed_over'] ?? false) ? 'handed_over' : 'in_transit';
    }

    private function slipRow(ExportSlip $slip, bool $withDetails = false): array
    {
        $task = $slip->task;
        $taskOrders = $task?->taskOrders ?? collect();
        $items = $this->exportHistoryItems($slip, $withDetails);
        $released = $items->where('released', true)->pluck('vn_package_id');
        $row = [
            'id' => (string) $slip->id,
            'export_code' => $slip->export_code,
            'task_id' => $task ? (string) $task->id : null,
            'task_code' => $task?->task_code,
            'status' => $task?->status ?? match ($slip->status) {
                'in_transit' => ShippingTask::STATUS_IN_TRANSIT,
                'delivered' => ShippingTask::STATUS_COMPLETED,
                'returned' => ShippingTask::STATUS_CANCELLED,
                default => ShippingTask::STATUS_CREATED,
            },
            'created_at' => $slip->created_at,
            'scheduled_delivery_date' => $slip->scheduled_delivery_date?->toDateString(),
            'creator_name' => $slip->creator?->name,
            'delivery_staff_name' => $task?->deliveryStaff?->name,
            'delivery_staff_phone' => $task?->deliveryStaff?->phone,
            'carrier_code' => $task?->carrier_code,
            'carrier_name' => $task?->carrier_name,
            'warehouse_name' => $task?->warehouse?->name,
            'warehouse_address' => $task?->warehouse?->address,
            'note' => $task?->note ?? $slip->note,
            'order_count' => $taskOrders->count(),
            'total_packages' => $items->count(),
            'total_weight' => round((float) $items->sum(fn (ExportItem $item) => $item->package?->actual_weight ?? 0), 3),
            'total_value' => (float) $taskOrders->sum('total_value'),
        ];

        if (! $withDetails) {
            return $row;
        }

        $row['customers'] = $taskOrders->map(function (ShippingTaskOrder $taskOrder) {
            $customer = $taskOrder->order?->customer;

            return [
                'order_code' => $taskOrder->order?->order_code,
                'name' => $customer?->name,
                'phone' => $customer?->phone,
                'address' => $customer?->address,
            ];
        })->values()->all();
        $row['orders'] = $taskOrders->map(function (ShippingTaskOrder $taskOrder) {
            return [
                'id' => (string) $taskOrder->order_id,
                'order_code' => $taskOrder->order?->order_code,
                'customer_name' => $taskOrder->order?->customer?->name,
                'package_count' => $taskOrder->package_count,
                'total_weight' => $taskOrder->total_weight,
                'total_value' => $taskOrder->total_value,
            ];
        })->values()->all();
        $row['packages'] = $items->map(function (ExportItem $item) use ($released, $task) {
            $package = $item->package;
            $order = $package?->cnPackage?->order;
            $customer = $order?->customer;

            return [
                ...$this->packageRow($package),
                'dispatch_status' => $released->contains($item->vn_package_id)
                    ? ($task?->status === 'cancelled' ? 'cancelled' : 'return_received')
                    : $package->delivery_status,
                'order_id' => $order ? (string) $order->id : null,
                'order_code' => $order?->order_code,
                'customer_name' => $customer?->name,
                'customer_phone' => $customer?->phone,
                'value' => ($paidValue = $this->packagePaidValue($package)) > 0
                    ? $paidValue
                    : (float) ($order?->product_total_vnd ?? 0),
            ];
        })->values()->all();
        $row['service_type'] = $task?->service_type;
        $row['delivery_method'] = $task?->delivery_method;
        $row['transport_note'] = $task?->transport_note;
        $packages = $items->map(fn (ExportItem $item) => $item->package)->filter()->values();
        $creation = $task ? $this->taskCreationRecord($task) : [];
        $vouchers = $this->historicalVouchers($creation, $items);
        $financials = $this->historicalFinancials($creation, $vouchers, $task);
        $row['payment'] = [
            ...$this->slipPaymentSummary($items),
            'voucher_codes' => $vouchers->pluck('voucher_code')->filter()->values()->all(),
            'settled_total' => $financials['settled_total'],
            'remaining_amount' => $financials['remaining_amount'],
        ];
        $row['financials'] = $financials;
        $collectedFee = $financials['domestic_shipping_total'];
        $currentFee = (float) ($task?->estimated_shipping_fee ?? 0);
        $difference = round($currentFee - $collectedFee, 0);
        $row['delivery_address'] = $task ? $this->taskRecipient($task, $creation) : null;
        $row['ghn'] = [
            'mode' => strtolower(trim((string) config('services.ghn.mode', 'preview'))),
            'service_id' => null,
            'service_name' => $task?->service_type,
            'package_count' => $packages->count(),
            'total_weight' => round((float) $packages->sum('actual_weight'), 3),
            'length' => (float) $packages->max('actual_length'),
            'width' => (float) $packages->max('actual_width'),
            'height' => (float) $packages->sum('actual_height'),
            'collected_fee' => $collectedFee,
            'current_fee' => $currentFee,
            'fee_difference' => $difference,
            'fee_status' => $difference > 0 ? 'increased' : ($difference < 0 ? 'decreased' : 'matched'),
        ];
        $row['shipment'] = $this->shipmentPresentation($task);
        $row['history'] = $task ? AuditLog::query()
            ->with('user')
            ->where(fn($q)=>$q->whereIn('entity_type', ['ShippingTask', ShippingTask::class])
                ->orWhere(fn($q)=>$q->where('entity_type','PickupPass')->where('action','pickup_verified'))
                ->orWhere('entity_type','PickupDraft'))
            ->where('entity_id', $task->id)
            ->latest('created_at')
            ->latest('id')
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => (string) $log->id,
                'action' => $log->action,
                'from_status' => $log->after_data['from'] ?? null,
                'to_status' => $log->after_data['to'] ?? null,
                'actor_name' => $log->user?->name,
                'created_at' => $log->created_at,
                'package_ids' => array_map('strval', $log->after_data['package_ids'] ?? $log->after_data['vn_package_ids'] ?? []),
                'evidence' => $log->after_data['evidence'] ?? null,
                'reason' => $log->after_data['reason'] ?? null,
                'note' => $log->after_data['note'] ?? null,
            ])->all() : [];

        return $row;
    }

    private function exportHistoryItems(ExportSlip $slip, bool $withDetails): Collection
    {
        $items = $slip->items;
        if (! Schema::hasTable('collection_released_exports')) {
            return $items;
        }
        $archived = ExportItem::hydrate(DB::table('collection_released_exports')->where('export_id', $slip->id)
            ->select('source_export_item_id as id', 'export_id', 'vn_package_id', 'reserved_at as created_at')
            ->selectRaw('1 as released')->get()->map(fn ($item) => (array) $item)->all());
        if ($withDetails && $archived->isNotEmpty()) {
            $archived->load('package.cnPackage.order.customer', 'package.paymentVoucher.items');
        }

        return $items->concat($archived);
    }

    private function creationRecords(): Builder
    {
        return AuditLog::query()->where('entity_type', 'ShippingTask')->where('action', 'create_shipping_task');
    }

    public function taskCreationRecord(ShippingTask $task): array
    {
        return $this->creationRecords()->where('entity_id', $task->id)->first()?->after_data ?? [];
    }

    private function historicalAddresses(int $taskId, array $creation): array
    {
        try {
            if (isset($creation['delivery_snapshot'])) {
                $encrypted = $creation['delivery_snapshot']['addresses'];

                return $encrypted ? json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR) : [];
            }

            return app(ShippingDispatchDraft::class)->historicalRecipient($taskId, $creation);
        } catch (DecryptException|\JsonException) {
            return [];
        }
    }

    private function taskRecipient(ShippingTask $task, array $creation): ?array
    {
        $addresses = collect($this->historicalAddresses($task->id, $creation))->unique();
        if ($addresses->isEmpty() && ! isset($creation['delivery_snapshot'])
            && in_array($task->status, [ShippingTask::STATUS_CREATED, ShippingTask::STATUS_PREPARING], true)
            && $task->deliveryRequests->count() === 1) {
            return $task->deliveryRequests->first()->address?->only(self::RECIPIENT_FIELDS);
        }

        return $addresses->count() === 1 ? $addresses->first() : null;
    }

    private function historicalVouchers(array $creation, Collection $items): Collection
    {
        if (isset($creation['delivery_snapshot']['voucher_ids'])) {
            return PaymentVoucher::query()->with('items')->whereKey($creation['delivery_snapshot']['voucher_ids'])->get();
        }

        return $items->pluck('package.paymentVoucher')->filter()->unique('id')->values();
    }

    private function historicalFinancials(array $creation, Collection $vouchers, ?ShippingTask $task): array
    {
        $result = $this->settledPaymentSummaryService->summarize($vouchers, (float) ($task?->cod_amount ?? 0));
        $historicalFee = $creation['delivery_snapshot']['domestic_shipping_vnd'] ?? null;
        $label = $creation['ghn_label'] ?? [];
        if ($historicalFee === null && isset($label['quoted_fee_vnd'], $label['fee_difference_vnd'])) {
            $historicalFee = $label['quoted_fee_vnd'] - $label['fee_difference_vnd'];
        }
        if ($historicalFee !== null) {
            $result['domestic_shipping_total'] = (float) $historicalFee;
        }

        return $result;
    }

    private function shipmentPresentation(?ShippingTask $task): array
    {
        $shipment = $task ? $this->shipmentForTask($task) : null;
        $label = $task && ! $shipment?->carrier_order_id ? app(GhnTaskStagingLabel::class)->view($task) : [];

        return [
            'exists' => $shipment !== null,
            'carrier_order_id' => $shipment?->carrier_order_id ?? $label['order_code'] ?? null,
            'tracking_number' => $shipment?->tracking_number,
            'status' => $shipment?->status ?? $label['carrier_status'] ?? null,
        ];
    }

    private function shipmentForTask(ShippingTask $task): ?Shipment
    {
        if (Schema::hasTable('ghn_staging_dispatches')) {
            $dispatch = GhnStagingDispatch::query()->where('shipping_task_id', $task->id)->with('shipment')->first();
            if ($dispatch?->shipment) {
                return $dispatch->shipment;
            }
        }

        return $task->deliveryRequests->flatMap->shipments
            ->first(fn (Shipment $shipment) => (int) ($shipment->raw_response['shipping_task_id'] ?? 0) === $task->id)
            ?? Shipment::query()->where('raw_response->shipping_task_id', $task->id)->latest('id')->first()
            ?? $task->deliveryRequests->flatMap->shipments->sortByDesc('id')->first(fn (Shipment $shipment) =>
                ! isset($shipment->raw_response['shipping_task_id'])
                && ! in_array($shipment->status, ['cancelled', 'cancel', 'returned', 'partially_delivered'], true));
    }

    private function slipPaymentSummary(Collection $items): array
    {
        $packages = $items->map(fn (ExportItem $item) => $item->package)->filter()->values();
        $paidPackages = $packages->where('payment_status', 'paid');
        $vouchers = $packages->pluck('paymentVoucher')->filter()->unique('id')->values();
        $transactions = $vouchers->flatMap->transactions
            ->where('status', 'confirmed')
            ->unique('id')
            ->sortByDesc('received_at')
            ->values();
        $latest = $transactions->first();
        $fallbackPaidAt = $paidPackages->pluck('payment_locked_at')->filter()->sortDesc()->first();
        $allPaid = $packages->isNotEmpty() && $paidPackages->count() === $packages->count();

        return [
            'status' => $allPaid ? 'paid' : ($paidPackages->isNotEmpty() ? 'partial' : 'unpaid'),
            'paid_package_count' => $paidPackages->count(),
            'total_package_count' => $packages->count(),
            'paid_at' => $latest?->received_at ?? $fallbackPaidAt,
            'payment_method' => $latest?->payment_method ?? ($vouchers->pluck('payment_method_expected')->filter()->unique()->count() === 1 ? $vouchers->first()?->payment_method_expected : null),
            'transaction_code' => $latest?->bank_transaction_code ?: $latest?->transaction_code,
            'bank_name' => $latest?->bank_name,
            'confirmed_by' => $latest?->confirmer?->name,
            'paid_amount' => $transactions->isNotEmpty()
                ? (float) $transactions->sum('amount')
                : (float) $packages->sum(fn (VnPackage $package) => $this->packagePaidValue($package)),
        ];
    }

    private function loadTask(int $id, bool $withDetails = false): ShippingTask
    {
        $relations = ['deliveryStaff', 'warehouse', 'creator', 'exportSlip', 'taskOrders.order.customer'];
        if ($withDetails) {
            $relations = array_merge($relations, [
                'exportSlip.items.package.cnPackage.order',
                'exportSlip.items.package.paymentVoucher.items',
                'deliveryRequests.address',
                'deliveryRequests.shipments',
                'deliveryRequests.paymentVoucher.items',
            ]);
        }

        return ShippingTask::query()
            ->with($relations)
            ->withSum('taskOrders as total_packages', 'package_count')
            ->withSum('taskOrders as total_weight', 'total_weight')
            ->withSum('taskOrders as total_value', 'total_value')
            ->findOrFail($id);
    }

    private function packagePaidValue(VnPackage $package): float
    {
        return (float) ($package->paymentVoucherPackage?->total_amount ?? 0);
    }

    private function datedCode(string $prefix, int $id, Carbon $createdAt): string
    {
        $businessDate = $createdAt->copy()->setTimezone((string) config('app.business_timezone', 'Asia/Ho_Chi_Minh'));

        return sprintf('%s-%s-%04d', $prefix, $businessDate->format('Ymd'), $id);
    }

    private function paginatorInfo($paginator): array
    {
        return [
            'currentPage' => $paginator->currentPage(),
            'lastPage' => $paginator->lastPage(),
            'perPage' => $paginator->perPage(),
            'total' => $paginator->total(),
            'firstItem' => $paginator->firstItem(),
            'lastItem' => $paginator->lastItem(),
        ];
    }

    private function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($id) => (int) $id, $ids))));
    }

    private function ensurePermission(string $permission): void
    {
        app(PermissionService::class)->authorize(Auth::user(), $permission);
    }

    public function creationActor(bool $lock = false): User
    {
        abort_unless(Auth::id(), 401, 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.');
        $query = User::query()->with('role')->whereKey(Auth::id());
        $actor = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($actor && $actor->status === 'active', 403, 'Tài khoản không còn hoạt động. Không thể tạo nhiệm vụ xuất hàng.');
        app(PermissionService::class)->authorize($actor, 'shipping_tasks.create');

        return $actor;
    }

    private function audit(string $action, object $entity, array $after): void
    {
        AuditLog::query()->create([
            'user_id' => Auth::id(),
            'action' => $action,
            'entity_type' => class_basename($entity),
            'entity_id' => $entity->id ?? null,
            'before_data' => null,
            'after_data' => $after,
            'ip' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
            'created_at' => now(),
        ]);
    }

    private function filled(array $values, string $key): bool
    {
        return array_key_exists($key, $values)
            && $values[$key] !== null
            && trim((string) $values[$key]) !== '';
    }
}
