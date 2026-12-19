<?php

namespace App\GraphQL\Resolvers;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTracking;
use App\Models\OrderTrackingItem;
use App\Models\TaobaoPurchaseOrder;
use App\Services\Orders\OrderDepositPolicyService;
use App\Services\Orders\OrderPricingService;
use App\Services\Payments\PaymentVoucherService;
use App\Support\BusinessWriteGuard;
use App\Support\ListRelationSelection;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OrderResolver
{
    public function __construct(
        private readonly OrderPricingService $pricingService,
        private readonly PaymentVoucherService $paymentVoucherService,
        private readonly OrderDepositPolicyService $depositPolicyService,
    ) {}

    public function list($_, array $args, mixed $context = null, ?ResolveInfo $info = null): Builder
    {
        return $this->filteredOrders($args['filter'] ?? [])
            ->with(ListRelationSelection::relations($info, [
                'items' => ['items'], 'customer' => ['customer'],
                'creator' => ['creator'], 'accountManager' => ['accountManager'], 'approver' => ['approver'],
                'purchaseAssignment' => ['purchaseAssignment.owner'],
                'cn_packages' => ['cnPackages.warehouse', 'cnPackages.orderTracking'],
                'order_trackings' => ['orderTrackings.trackingItems.orderItem', 'orderTrackings.packages'],
                'depositVoucher' => ['depositVoucher.transactions'], 'deliveryRequest' => ['deliveryRequest.address'],
                'depositPolicySnapshot' => ['depositPolicySnapshot'],
            ], $this->orderRelations()))
            ->latest('created_at')
            ->latest('id');
    }

    public function serviceOrderKind(Order $order): string
    {
        return $order->service_order_kind ?? 'purchase';
    }

    public function consignmentDeclaredTotals(Order $order): array
    {
        if ($order->service_order_kind !== 'consignment'
            || (\App\Services\Orders\ConsignmentPilot::archived($order) && (int) Auth::id() !== config('consignment.pilot.staff_id'))) return [];

        $assigned = config('cn_warehouse.batch_warehouse_assignments', [])[Auth::id()] ?? null;
        if ($assigned !== null && ! in_array((int) $order->consignmentDetail?->cn_warehouse_id, array_map('intval', $assigned), true)) return [];

        return app(\App\Services\Orders\ConsignmentDeclarationItems::class)->totals($order);
    }

    public function statusCounts($_, array $args): array
    {
        $counts = $this->filteredOrders($args['filter'] ?? [])->toBase()
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) AS pending, COUNT(CASE WHEN status = ? THEN 1 END) AS purchasing',
                ['pending', 'purchasing'])
            ->first();

        return ['pending' => (int) $counts->pending, 'purchasing' => (int) $counts->purchasing];
    }

    private function filteredOrders(array $filter): Builder
    {
        return Order::query()
            ->when($this->filled($filter, 'service_order_kind'), function (Builder $query) use ($filter) {
                $kind = $filter['service_order_kind'];
                $query->where(function (Builder $scope) use ($kind) {
                    $scope->where('service_order_kind', $kind);
                    if ($kind === 'purchase') {
                        $scope->orWhereNull('service_order_kind');
                    }
                });
            })
            ->when($this->filled($filter, 'search'), function (Builder $query) use ($filter) {
                $search = trim((string) $filter['search']);

                $query->where(function (Builder $nestedQuery) use ($search) {
                    $nestedQuery
                        ->where('order_code', 'like', '%'.$search.'%')
                        ->orWhere('status', 'like', '%'.$search.'%')
                        ->orWhereHas('customer', function (Builder $customerQuery) use ($search) {
                            $customerQuery
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('email', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%')
                                ->orWhere('address', 'like', '%'.$search.'%');
                        })
                        ->orWhereHas('creator', function (Builder $creatorQuery) use ($search) {
                            $creatorQuery->where('name', 'like', '%'.$search.'%');
                        });
                });
            })
            ->when($this->filled($filter, 'customer_id'), fn (Builder $query) => $query->where(
                'customer_id',
                $filter['customer_id'],
            ))
            ->when($this->filled($filter, 'created_by'), fn (Builder $query) => $query->where(
                'created_by',
                $filter['created_by'],
            ))
            ->when($this->filled($filter, 'order_code'), function (Builder $query) use ($filter) {
                $query->where('order_code', 'like', '%'.trim((string) $filter['order_code']).'%');
            })
            ->when($this->filled($filter, 'status'), fn (Builder $query) => $query->where(
                'status',
                $filter['status'],
            ))
            ->when($this->filled($filter, 'created_from'), fn (Builder $query) => $query->where(
                'created_at',
                '>=',
                $filter['created_from'],
            ))
            ->when($this->filled($filter, 'created_to'), fn (Builder $query) => $query->where(
                'created_at',
                '<=',
                $filter['created_to'],
            ));
    }

    public function create($_, array $args)
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        if (! Auth::check()) {
            throw new \Exception('Unauthenticated. Please login to create an order.');
        }

        return DB::transaction(function () use ($args) {
            $input = $args['input'];

            $orderAttributes = [
                'order_code' => 'ORD-'.date('Ymd').'-'.strtoupper(substr(uniqid(), -6)),
                'customer_id' => $input['customer_id'],
                'total_amount' => 0,
                'product_total_cny' => 0,
                'product_total_vnd' => 0,
                'currency' => 'CNY',
                'note' => $input['note'] ?? null,
                'status' => 'pending',
                'created_by' => Auth::id(),
            ];
            if (Schema::hasColumn('orders', 'creation_source')) {
                $orderAttributes['creation_source'] = Order::SOURCE_ADMIN_PORTAL;
            }
            $order = Order::create($orderAttributes);
            app(\App\Services\Fees\PurchaseFeeService::class)->enrollPurchase($order);

            foreach ($input['items'] as $item) {
                $createdItem = $order->items()->create($this->normalizeOrderItemPayload($item));
                $this->pricingService->recalculateOrderItemAmounts($createdItem);
            }
            if (! empty($args['services_at_creation'])) {
                app(\App\Services\Fees\ValueAddedService::class)->enroll(
                    $order, ['services' => $args['services_at_creation']], null, (int) Auth::id(),
                );
            }

            $freshOrder = $this->pricingService->recalculateOrderTotals($order->fresh('items'));

            if (array_key_exists('packages', $input) && is_array($input['packages'])) {
                $this->syncOrderTrackings($freshOrder->fresh('items'), $input['packages']);
            }

            return $freshOrder->fresh()->load($this->orderRelations());
        });
    }

    public function update($_, array $args)
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $customerId=Order::whereKey($args['id'])->value('customer_id');
            \App\Models\Customer::lockForUpdate()->findOrFail($customerId);
            $order = Order::query()->lockForUpdate()->findOrFail($args['id']);
            $input = $args['input'];
            $recordEdit = isset($input['expected_revision']);
            if (isset($input['expected_revision'])) {
                app(\App\Services\Auth\PermissionService::class)->authorize(Auth::user(), 'orders.update');
                abort_unless(hash_equals($this->editRevision($order, true), $input['expected_revision']), 409, 'Đơn hàng đã thay đổi. Hãy tải lại trước khi lưu.');
                unset($input['expected_revision']);
            }
            $editBefore = $recordEdit ? $order->only(['customer_id', 'account_manager_id', 'note', 'status']) : [];
            $itemsBefore = $recordEdit ? $order->items()->lockForUpdate()->get()->toArray() : [];
            abort_unless((int)$order->customer_id===(int)$customerId,409,'Khách hàng của đơn đã thay đổi.');
            abort_if($order->status === 'cancelled' && (($input['status'] ?? $order->status) !== 'cancelled' || isset($input['items'])), 422, 'Đơn đã hủy; không thể khởi động lại xử lý mua.');

            $currentStatus = (string) $order->status;
            $nextStatus = $input['status'] ?? $currentStatus;
            $confirmationTarget = in_array($nextStatus, ['awaiting_deposit', 'purchasing'], true);
            $hashInput = $input; unset($hashInput['confirmation_key']);
            $canonical = function ($value) use (&$canonical) { if (! is_array($value)) return $value; if (! array_is_list($value)) ksort($value); return array_map($canonical, $value); };
            $confirmationHash = hash('sha256', json_encode($canonical($hashInput)));
            $receiptQuery = AuditLog::where('entity_type', 'Order')->where('entity_id', $order->id)->whereIn('action', ['order_deposit_setup', 'order_confirmed']);
            $receipt = ! empty($input['confirmation_key']) ? (clone $receiptQuery)->where('after_data->confirmation_key', $input['confirmation_key'])->first() : ($currentStatus === $nextStatus && $confirmationTarget ? (clone $receiptQuery)->latest('id')->first() : null);
            // A keyed confirmation is a strict retry. A legacy status update may
            // legitimately edit an already confirmed order, so only recognize
            // it as a retry when its complete request matches the receipt.
            if ($receipt && (! empty($input['confirmation_key']) || ($receipt->after_data['request_hash'] ?? '') === $confirmationHash)) {
                abort_unless($receipt->user_id === Auth::id() && ($receipt->after_data['request_hash'] ?? '') === $confirmationHash, 409, 'Xác nhận đã được thực hiện bởi người khác hoặc với nội dung khác.');
                return $order->fresh()->load($this->orderRelations());
            }
            abort_if(isset($input['confirmation_key']) && ($currentStatus !== 'pending' || ! $confirmationTarget), 409, 'Đơn không còn chờ xác nhận. Vui lòng tải lại.');
            $settingDeposit = $currentStatus === 'pending' && $confirmationTarget;
            $depositBefore = $order->only(['status', 'approved_by', 'approved_at', 'created_by', 'account_manager_id']);
            if ($settingDeposit) {
                abort_if(isset($input['confirmation_key']) && ! \Illuminate\Support\Str::isUuid($input['confirmation_key']), 422, 'Mã xác nhận không hợp lệ.');
                abort_if(isset($input['customer_id']) && (int) $input['customer_id'] !== (int) $order->customer_id, 422, 'Lưu thay đổi khách hàng trước khi xác nhận đơn.');
                abort_unless(Auth::user(), 401);
                $ownership = app(\App\Services\Orders\PurchaseOwnershipService::class);
                abort_unless($ownership->eligible(Auth::user()), 403, 'Cần quyền xử lý Mua hàng hoặc Super Admin.');
                $assignment = \App\Models\OrderPurchaseAssignment::lockForUpdate()->find($order->id);
                abort_if($assignment && $assignment->owner_id !== Auth::id(), 409, 'Đơn do người mua khác phụ trách.');
                abort_unless($assignment?->accepted_at, 422, 'Cần xác nhận và tiếp nhận đơn trước khi thiết lập đặt cọc.');
            }
            abort_if($currentStatus === 'pending' && $nextStatus !== 'pending' && ! $confirmationTarget, 422, 'Cần xác nhận và tiếp nhận đơn theo quy trình đặt cọc trước khi chuyển trạng thái.');
            $nextItems = null;

            if (array_key_exists('items', $input) && is_array($input['items'])) {
                $nextItems = $input['items'];
            }
            if ($nextItems !== null && collect($nextItems)->contains(fn ($row) => isset($row['id']) || array_key_exists('editor_json', $row))) {
                abort_unless(!empty($args['input']['expected_revision']), 422, 'Cần tải phiên bản đơn hàng trước khi sửa sản phẩm.');
            }

            if ($nextItems !== null && $order->exchange_rate_locked_at) {
                throw new HttpException(403, 'Đơn hàng đã chốt tỷ giá. Không thể sửa sản phẩm trong luồng hiện tại.');
            }

            if (! $this->canUpdateOrder($order, $input)) {
                throw new HttpException(403, 'Không thể cập nhật đơn hàng với trạng thái hoặc dữ liệu yêu cầu.');
            }

            if ($nextItems !== null && array_key_exists('packages', $input)) {
                throw new HttpException(422, 'Cannot sync trackings while replacing order items in the same request.');
            }

            $currentStatus = (string) $order->status;
            $nextStatus = $input['status'] ?? $order->status;

            if ($currentStatus === 'purchasing' && in_array($nextStatus, ['awaiting_tracking', 'waiting_cn_warehouse'], true) && Schema::hasTable('taobao_purchase_orders')) {
                throw new HttpException(422, 'Hãy dùng luồng Xác nhận đã đặt hàng Taobao để kiểm tra đủ số lượng trước khi chuyển trạng thái.');
            }

            if ($nextStatus === 'deposited' && (int) ($order->deposit_remaining_amount_vnd ?? 0) > 0) {
                throw new HttpException(422, 'Chua the xac nhan da dat coc khi so tien coc chua thanh toan du.');
            }

            if ($nextStatus === 'awaiting_deposit' && ($currentStatus !== 'awaiting_deposit' || (int) ($order->deposit_amount_vnd ?? 0) <= 0)) {
                $order = $this->createDepositRequest($order, $input);
            } elseif ($currentStatus === 'pending' && $nextStatus === 'purchasing') {
                $lockedOrder = $this->pricingService->lockExchangeRateForOrder($order, $input['purchase_fee_token'] ?? null);
                if (Schema::hasTable('order_deposit_policy_snapshots')) {
                    $this->depositPolicyService->assess($lockedOrder, [...$input, 'waive_deposit' => true]);
                }
                $order = $lockedOrder;
            }

            $order->update([
                'customer_id' => $input['customer_id'] ?? $order->customer_id,
                'status' => $nextStatus,
                'note' => $input['note'] ?? $order->note,
                'account_manager_id' => $input['account_manager_id'] ?? $order->account_manager_id,
            ]);

            if ((string) $nextStatus === 'awaiting_deposit') {
                // Keep the status/snapshot and its payment voucher in one transaction.
                // The service is idempotent, so the UI's legacy second mutation is safe.
                $this->paymentVoucherService->createDepositVoucher(
                    $order->id,
                    $input['deposit_percent'] ?? $order->deposit_percent,
                    false,
                );
                $this->depositPolicyService->markVoucherIssued($order);
            }

            if ($nextItems !== null) {
                $this->syncEditableItems($order, $nextItems);
            }

            $freshOrder = $order->fresh('items');
            if ($nextItems !== null) {
                $freshOrder = $this->pricingService->recalculateOrderTotals($freshOrder, $freshOrder->exchange_rate);
            }

            if (! $order->exchange_rate_locked_at && $this->shouldLockExchangeRate($currentStatus, (string) $nextStatus)) {
                $freshOrder = $this->pricingService->lockExchangeRateForOrder($order, $input['purchase_fee_token'] ?? null);
            }

            if (array_key_exists('packages', $input) && is_array($input['packages'])) {
                $this->syncOrderTrackings($freshOrder->fresh('items'), $input['packages']);
            }

            if ($settingDeposit) {
                AuditLog::create(['user_id' => Auth::id(), 'action' => 'order_deposit_setup', 'entity_type' => 'Order', 'entity_id' => $order->id,
                    'before_data' => $depositBefore, 'after_data' => [...$freshOrder->only(['order_code', 'status', 'approved_by', 'approved_at']),
                        'confirmation_key' => $input['confirmation_key'] ?? 'legacy-confirm:'.$order->id.':'.Auth::id(), 'request_hash' => $confirmationHash], 'created_at' => now()]);
            }
            if (! $settingDeposit && $recordEdit) {
                AuditLog::create(['user_id' => Auth::id(), 'action' => 'order_updated', 'entity_type' => 'Order', 'entity_id' => $order->id,
                    'before_data' => [...$editBefore, 'items' => $itemsBefore],
                    'after_data' => [...$freshOrder->only(['customer_id', 'account_manager_id', 'note', 'status']), 'items' => $freshOrder->items()->get()->toArray()],
                    'ip' => request()?->ip(), 'created_at' => now()]);
            }
            return $freshOrder->fresh()->load($this->orderRelations());
        });
    }

    public function confirmDepositPayment($_, array $args): Order
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return $this->paymentVoucherService->confirmDepositPayment($args['order_id'], $args['input'] ?? [])
            ->load($this->orderRelations());
    }

    public function delete($_, array $args): Order
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $order = Order::query()
                ->with($this->orderRelations())
                ->findOrFail($args['id']);

            $deletedOrder = $order->replicate();
            $deletedOrder->setAttribute('id', $order->id);
            $deletedOrder->setRelation('items', $order->items);
            $deletedOrder->setRelation('customer', $order->customer);
            $deletedOrder->setRelation('creator', $order->creator);
            $deletedOrder->setRelation('cnPackages', $order->cnPackages);
            $deletedOrder->setRelation('orderTrackings', $order->orderTrackings);

            $order->items()->delete();
            $order->delete();

            return $deletedOrder;
        });
    }

    public function mockReceiveAtGuangzhouWarehouse($_, array $args): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $package = CnPackage::query()
                ->with(['warehouse', 'order.items', 'order.customer', 'order.creator', 'orderTracking.trackingItems.orderItem'])
                ->findOrFail($args['package_id']);

            $order = $package->order;

            if (! $order) {
                throw new HttpException(422, 'Package is not linked to any order.');
            }

            if (! $this->isOrderEditable($order)) {
                throw new HttpException(403, 'Order is not editable in its current status.');
            }

            $tracking = $package->orderTracking;

            if (! $tracking || $tracking->trackingItems->isEmpty()) {
                throw new HttpException(422, 'Order tracking must contain at least one order item.');
            }

            $package->update([
                'tracking_number' => $package->tracking_number ?: $tracking->tracking_number,
                'declared_value' => $tracking->declared_value ?? $this->calculateDeclaredValue($tracking->trackingItems),
                'carrier' => $package->carrier ?: ($tracking->carrier ?: 'VN Express'),
                'status' => 'matched',
                'received_at' => $package->received_at ?? now(),
                'note' => 'Mock warehouse receive for development testing',
            ]);

            $tracking->update(['status' => 'received']);

            return [
                'order' => $order->fresh()->load($this->orderRelations()),
                'package' => $package->fresh()->load(['warehouse', 'order.customer', 'order.creator', 'orderTracking.trackingItems.orderItem']),
            ];
        });
    }

    public function createPackagesByShop($_, array $args): Order
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($args) {
            $order = Order::query()
                ->with(['items', 'customer', 'creator', 'orderTrackings.trackingItems'])
                ->findOrFail($args['order_id']);

            if (! $this->isOrderEditable($order)) {
                throw new HttpException(403, 'Order is not editable in its current status.');
            }

            $order->orderTrackings()->delete();

            $groupedItems = $order->items->groupBy(function (OrderItem $item) {
                return $this->resolvePackageGroupingKey($item);
            })->values();

            foreach ($groupedItems as $index => $items) {
                $trackingNumber = sprintf('PENDING-%s-%02d', $order->id, $index + 1);
                $declaredValue = $items->reduce(
                    fn (string $sum, OrderItem $item) => $this->pricingService->addCny($sum, $this->pricingService->multiplyCnyByQuantity((string) $item->price_cny, (int) $item->quantity)),
                    '0.00',
                );

                $tracking = OrderTracking::query()->create([
                    'order_id' => $order->id,
                    'tracking_number' => $trackingNumber,
                    'carrier' => 'VN Express',
                    'declared_value' => $declaredValue,
                    'note' => 'Auto generated pending tracking by shop for development testing',
                    'status' => 'pending',
                ]);

                foreach ($items as $item) {
                    OrderTrackingItem::query()->create([
                        'order_tracking_id' => $tracking->id,
                        'order_item_id' => $item->id,
                        'quantity' => max(1, (int) $item->quantity),
                    ]);
                }
            }

            return $order->fresh()->load($this->orderRelations());
        });
    }

    private function shouldLockExchangeRate(string $currentStatus, string $nextStatus): bool
    {
        $currentStatus = strtolower($currentStatus);
        $nextStatus = strtolower($nextStatus);

        return $currentStatus !== $nextStatus && in_array($nextStatus, ['purchasing', 'awaiting_tracking', 'waiting_cn_warehouse'], true);
    }

    private function isOrderEditable(Order $order): bool
    {
        return strtolower((string) $order->status) === 'pending';
    }

    private function createDepositRequest(Order $order, array $input): Order
    {
        $lockedOrder = $this->pricingService->lockExchangeRateForOrder($order, $input['purchase_fee_token'] ?? null);
        $baseAmountVnd = (int) ($lockedOrder->product_total_vnd ?? 0);
        if ($baseAmountVnd <= 0 || ! $lockedOrder->exchange_rate_locked_at) {
            throw new HttpException(422, 'Chua the tao yeu cau dat coc vi chua xac dinh duoc so tien VND.');
        }

        $percent = Schema::hasTable('order_deposit_policy_snapshots')
            ? (float) $this->depositPolicyService->assess($lockedOrder, $input)->final_percent
            : round((float) ($input['deposit_percent'] ?? 70), 2);
        if ($percent <= 0 || $percent > 100) {
            throw new HttpException(422, 'Tỷ lệ đặt cọc phải lớn hơn 0 và không vượt quá 100%.');
        }
        $depositAmount = (int) round($baseAmountVnd * $percent / 100);
        if ($depositAmount <= 0) {
            throw new HttpException(422, 'So tien dat coc phai lon hon 0.');
        }

        $lockedOrder->forceFill([
            'deposit_percent' => $percent,
            'deposit_amount_vnd' => $depositAmount,
            'deposit_paid_amount_vnd' => 0,
            'deposit_remaining_amount_vnd' => $depositAmount,
            'deposit_status' => 'waiting_payment',
            'deposit_transfer_content' => 'COC '.$lockedOrder->order_code,
            'deposit_requested_at' => now(),
        ])->save();

        return $lockedOrder->fresh('items');
    }

    public function depositPolicyPreview($_, array $args): array
    {
        $order = Order::query()
            ->with(['items', 'customer.vipTier'])
            ->findOrFail($args['order_id']);

        return $this->depositPolicyService->preview($order, $args['risk_level'] ?? null);
    }

    private function parseDateTime(mixed $value): ?Carbon
    {
        if (! $value) {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function canUpdateOrder(Order $order, array $input): bool
    {
        if ($this->isOrderEditable($order)) {
            return true;
        }

        if ($this->isStatusOnlyTransitionAllowed($order, $input)) {
            return true;
        }

        return $this->canManageOrderTrackings($order, $input);
    }

    private function isStatusOnlyTransitionAllowed(Order $order, array $input): bool
    {
        if (! array_key_exists('status', $input)) {
            return false;
        }

        $nonStatusFields = array_values(array_diff(array_keys($input), ['status']));
        $nextStatus = strtolower(trim((string) $input['status']));

        $confirmationFields = ['purchase_fee_token', 'confirmation_key', 'deposit_percent', 'risk_level', 'risk_reason', 'risk_evidence', 'waive_deposit', 'exception_reason'];
        if ($nonStatusFields !== [] && ! in_array($nextStatus, ['awaiting_deposit', 'purchasing'], true)) {
            return false;
        }
        if (array_diff($nonStatusFields, $confirmationFields) !== []) {
            return false;
        }

        $currentStatus = strtolower((string) $order->status);
        if ($currentStatus === $nextStatus) {
            return true;
        }

        $allowedTransitions = [
            'pending' => ['awaiting_deposit', 'purchasing', 'awaiting_tracking', 'waiting_cn_warehouse'],
            'awaiting_deposit' => ['deposited', 'purchasing', 'awaiting_tracking', 'waiting_cn_warehouse'],
            'deposited' => ['purchasing', 'awaiting_tracking', 'waiting_cn_warehouse'],
            'purchasing' => ['awaiting_tracking', 'waiting_cn_warehouse'],
            'awaiting_tracking' => ['waiting_cn_warehouse'],
            'waiting_cn_warehouse' => ['receiving'],
        ];

        return in_array($nextStatus, $allowedTransitions[$currentStatus] ?? [], true);
    }

    private function canManageOrderTrackings(Order $order, array $input): bool
    {
        $currentStatus = strtolower((string) $order->status);

        if (! in_array($currentStatus, ['awaiting_tracking', 'waiting_cn_warehouse'], true)) {
            return false;
        }

        if (! array_key_exists('packages', $input) || ! is_array($input['packages'])) {
            return false;
        }

        $nonTrackingFields = array_diff(array_keys($input), ['packages', 'status']);

        if ($nonTrackingFields !== []) {
            return false;
        }

        if (! array_key_exists('status', $input)) {
            return true;
        }

        return $this->isStatusOnlyTransitionAllowed($order, ['status' => $input['status']]);
    }

    private function editRevision(Order $order, bool $lock = false): string
    {
        $items = $order->items()->orderBy('id');
        $trackings = $order->orderTrackings()->orderBy('id');
        if ($lock) { $items->lockForUpdate(); $trackings->lockForUpdate(); }
        return hash('sha256', json_encode([$order->getAttributes(), $items->get()->map->getAttributes()->all(), $trackings->get()->map->getAttributes()->all()]));
    }

    private function itemLinked(OrderItem $item, bool $lock = false): bool
    {
        foreach (['trackingItems', 'packageItems', 'taobaoPurchaseItems'] as $relation) {
            $query = $item->$relation();
            if ($lock) $query->lockForUpdate();
            if ($query->first(['id'])) return true;
        }
        return false;
    }

    private function itemsFinanciallyLocked(Order $order): bool
    {
        return (bool) $order->exchange_rate_locked_at
            || ($order->purchase_fee_eligible && \App\Models\OrderServiceCharge::where('order_id', $order->id)->exists())
            || $order->paymentVouchers()->exists();
    }

    /** Read-only presentation of the existing update gates; no status transitions or snapshots. */
    public function editContext(Order $order, array $args): string
    {
        $permission = app(\App\Services\Auth\PermissionService::class);
        $canUpdate = $permission->allows(Auth::user(), 'orders.update');
        if (isset($args['items'])) abort_unless($canUpdate && $this->isOrderEditable($order) && !$this->itemsFinanciallyLocked($order), 409, 'Đơn không còn cho phép sửa sản phẩm. Hãy tải lại dữ liệu.');
        $items = $order->items()->get();
        $draft = isset($args['items']) ? collect($args['items'])->map(fn ($row) => new OrderItem($this->normalizeOrderItemPayload($row))) : $items;
        $total = '0.00'; $vnd = 0;
        $rate = $order->exchange_rate_locked_at ? $order->exchange_rate : $this->pricingService->getActiveExchangeRate()?->rate;
        foreach ($draft as $item) {
            abort_unless($item->quantity > 0 && is_finite((float)$item->price_cny) && $item->price_cny >= 0, 422, 'Giá hoặc số lượng không hợp lệ.');
            $line = $this->pricingService->multiplyCnyByQuantity((string)$item->price_cny, $item->quantity);
            $total = $this->pricingService->addCny($total, $line);
            if ($rate) $vnd += $this->pricingService->convertCnyToVnd($line, (string)$rate);
        }
        $fee = app(\App\Services\Fees\PurchaseFeeService::class);
        $quote = isset($args['items']) && !$this->itemsFinanciallyLocked($order) && $order->purchase_fee_eligible
            ? $fee->quote($rate && $draft->every(fn ($item) => $item->price_cny > 0) ? $vnd : null, true) : $fee->forOrder($order);
        $history = $permission->allows(Auth::user(), 'audit_logs.read')
            ? AuditLog::with('user')->where('entity_type', 'Order')->where('entity_id', $order->id)->latest('id')->limit(20)->get()->map(fn ($log) => ['id'=>$log->id, 'action'=>$log->action, 'name'=>$log->user?->name, 'at'=>$log->created_at?->toISOString()])->all() : [];
        return json_encode(['revision'=>$this->editRevision($order), 'core'=>$canUpdate && $this->isOrderEditable($order),
            'products'=>$canUpdate && $this->isOrderEditable($order) && !$this->itemsFinanciallyLocked($order),
            'tracking'=>$canUpdate && $this->canManageOrderTrackings($order, ['packages'=>[]]),
            'receiver_locked'=>(bool)$order->deliveryRequest()->exists(), 'shipping'=>app(\App\Services\Orders\CrossBorderShipping::class)->present($order), 'rate'=>$rate, 'rate_locked'=>(bool)$order->exchange_rate_locked_at,
            'total_cny'=>$total, 'total_vnd'=>$rate ? $vnd : null, 'fee'=>$quote, 'history'=>$history,
            'items'=>$items->map(fn ($item) => ['id'=>(string)$item->id, 'linked'=>$this->itemLinked($item),
                'editor'=>\App\Services\Orders\ShopSourceSnapshot::authenticated($item->getRawOriginal('note'))['order_edit'] ?? null])->all()], JSON_THROW_ON_ERROR);
    }

    private function syncEditableItems(Order $order, array $rows): void
    {
        abort_if($this->itemsFinanciallyLocked($order), 409, 'Đơn đã có chứng từ hoặc khóa tài chính; không thể sửa sản phẩm.');
        abort_if(count($rows) === 0 || count($rows) > 500, 422, 'Đơn phải có từ 1 đến 500 sản phẩm.');
        $existing = $order->items()->lockForUpdate()->get()->keyBy('id'); $seen = [];
        foreach ($rows as $row) {
            $id = isset($row['id']) ? (string)$row['id'] : null;
            abort_if($id !== null && (!isset($existing[$id]) || isset($seen[$id])), 422, 'Sản phẩm không thuộc đơn hoặc bị trùng ID.');
            abort_unless(trim($row['product_name'] ?? '') !== '' && is_int($row['quantity']) && $row['quantity'] > 0
                && $row['quantity'] <= 1000000 && is_finite((float)$row['price_cny']) && $row['price_cny'] > 0 && $row['price_cny'] < 1000000000, 422, 'Tên, giá xác nhận hoặc số lượng sản phẩm không hợp lệ.');
            foreach (['product_link','product_image'] as $urlKey) if (!empty($row[$urlKey])) {
                abort_unless(filter_var($row[$urlKey], FILTER_VALIDATE_URL) && in_array(strtolower(parse_url($row[$urlKey], PHP_URL_SCHEME)), ['http','https'], true), 422, 'URL sản phẩm hoặc ảnh không hợp lệ.');
            }
            $payload = $this->normalizeOrderItemPayload($row, $id !== null ? $existing[$id] : null);
            $this->validateSourceSelection($row, $rows);
            $item = $id !== null ? $existing[$id] : $order->items()->make();
            $item->fill($payload);
            abort_if($id !== null && $item->isDirty() && $this->itemLinked($existing[$id], true), 409, 'Sản phẩm đã liên kết mua hàng, mã vận đơn hoặc kiện hàng; không thể chỉnh sửa.');
            $item->save();
            $this->pricingService->recalculateOrderItemAmounts($item, $order->exchange_rate);
            if ($id !== null) $seen[$id] = true;
        }
        foreach ($existing as $id => $item) if (!isset($seen[$id])) {
            abort_if($this->itemLinked($item, true), 409, 'Sản phẩm đã có liên kết nghiệp vụ; không thể xóa.');
            $item->delete();
        }
    }

    public function validateSourceSelection(array $row, array $rows): void
    {
        if (!isset($row['editor_json'])) return;
        $editor = json_decode($row['editor_json'], true);
        abort_unless(is_array($editor), 422, 'Dữ liệu nguồn sản phẩm không hợp lệ.');
        $source = $editor['source'] ?? null;
        if (!$source) return;
        abort_unless(is_array($source), 422, 'Dữ liệu nguồn sản phẩm không hợp lệ.');
        $sku = collect($source['skus'] ?? [])->first(fn ($candidate) => !empty($candidate['sku_id']) && ($candidate['sku_id'] === ($editor['sku_id'] ?? null)));
        if ($source['has_variants'] ?? false) {
            abort_unless(($source['sku_extraction_complete'] ?? false) && $sku, 422, 'Cần chọn SKU hợp lệ từ dữ liệu nguồn đầy đủ.');
        }
        if ($sku) {
            parse_str((string)parse_url($row['product_link'] ?? '', PHP_URL_QUERY), $query);
            $urlSku = $query['skuId'] ?? $query['sku_id'] ?? null;
            if ($urlSku !== null) abort_unless($urlSku === $sku['sku_id'], 422, 'SKU trên link không khớp phân loại đã chọn.');
            abort_if(($sku['availability'] ?? null) === false || (isset($sku['stock']) && $row['quantity'] > $sku['stock']), 422, 'Số lượng vượt tồn kho SKU nguồn.');
            abort_if($row['quantity'] < ($sku['minimum_quantity'] ?? 1), 422, 'Số lượng chưa đạt mức đặt tối thiểu của SKU.');
            abort_unless(($editor['attributes'] ?? []) === ($sku['attributes'] ?? []), 422, 'Thuộc tính không khớp SKU đã chọn.');
        }
        $quantity = $row['quantity'];
        if (($source['moq_scope'] ?? null) === 'offer') {
            $quantity = collect($rows)->filter(fn ($other) => \App\Services\Orders\ShopSourceSnapshot::sameProduct($row['product_link'] ?? null, $other['product_link'] ?? null))->sum('quantity');
        }
        abort_if($quantity < ($source['minimum_quantity'] ?? 1), 422, 'Số lượng chưa đạt mức đặt tối thiểu của sản phẩm nguồn.');
    }

    private function normalizeOrderItemPayload(array $item, ?OrderItem $existing = null): array
    {
        unset($item['id']);
        if (array_key_exists('editor_json', $item)) {
            $editor = json_decode($item['editor_json'] ?? '', true);
            abort_unless(is_array($editor) && strlen($item['editor_json'] ?? '') <= 1000000, 422, 'Dữ liệu nguồn sản phẩm không hợp lệ hoặc vượt giới hạn.');
            \Illuminate\Support\Facades\Validator::make($editor, [
                'sku_id'=>'nullable|string|max:200', 'attributes'=>'sometimes|array|max:100',
                'attributes.*'=>'array', 'attributes.*.name'=>'required|string|max:500', 'attributes.*.value'=>'required|string|max:1000',
                'reference_price'=>'nullable|numeric|min:0', 'price_confirmed'=>'sometimes|boolean',
                'images'=>'sometimes|array|max:100', 'images.*'=>'url:http,https',
                'source'=>'sometimes|array', 'source.shop_source'=>'nullable|array', 'source.normalized_url'=>'nullable|url:http,https', 'source.source_url'=>'nullable|url:http,https',
                'source.has_variants'=>'sometimes|boolean', 'source.sku_extraction_complete'=>'sometimes|boolean',
                'source.minimum_quantity'=>'nullable|integer|min:1', 'source.skus'=>'sometimes|array|max:5000',
                'source.skus.*'=>'array', 'source.skus.*.sku_id'=>'nullable|string|max:200',
                'source.skus.*.stock'=>'nullable|integer|min:0', 'source.skus.*.availability'=>'nullable|boolean',
                'source.skus.*.minimum_quantity'=>'nullable|integer|min:1', 'source.skus.*.attributes'=>'sometimes|array|max:100',
            ])->validate();
            // Keep the SKU contract needed to reopen the editor, not extraction
            // diagnostics/detail-page HTML in the existing TEXT note column.
            if (isset($editor['source'])) {
                $editor['source'] = \Illuminate\Support\Arr::only($editor['source'], ['platform','product_id','normalized_url','source_url','title','main_image','price_cny','has_variants','sku_extraction_complete','skus','minimum_quantity','quantity_price_policy','quantity_price_tiers','moq_scope','shop_source','extracted_at']);
                $editor['source']['skus'] = array_map(fn ($sku) => \Illuminate\Support\Arr::only($sku, ['sku_id','label','attributes','price_cny','image','stock','availability','minimum_quantity','quantity_price_tiers']), $editor['source']['skus'] ?? []);
            }
            unset($editor['price_confirmed_by'], $editor['price_confirmed_at']);
            if (($editor['price_confirmed'] ?? false) === true) {
                $editor['price_confirmed_by'] = Auth::id();
                $editor['price_confirmed_at'] = now()->toISOString();
            }
            unset($item['editor_json']);
            $sourceUrl = $editor['source']['normalized_url'] ?? $editor['source']['source_url'] ?? null;
            if ($sourceUrl) abort_unless(\App\Services\Orders\ShopSourceSnapshot::sameProduct($sourceUrl, $item['product_link'] ?? null), 422, 'Dữ liệu nguồn không khớp sản phẩm hiện tại.');
            $sameProduct = $existing && (\App\Services\Orders\ShopSourceSnapshot::sameProduct($existing->product_link, $item['product_link'] ?? null) || $existing->product_link === ($item['product_link'] ?? null));
            $preserved = $sameProduct && empty($editor['source']) ? \App\Services\Orders\ShopSourceSnapshot::authenticated($existing->getRawOriginal('note')) : null;
            // The legacy seller field may contain a display name or a URL.
            // Only an explicitly supplied HTTP(S) URL is a URL identity claim;
            // keep it intact so the existing snapshot mismatch guard still runs.
            $sellerValue = trim((string) ($item['seller'] ?? ''));
            $sellerUrl = preg_match('~^https?:~i', $sellerValue) ? $sellerValue : null;
            $source = $preserved ?? \App\Services\Orders\ShopSourceSnapshot::fromInput(['product_url' => $item['product_link'] ?? '', 'shop_source' => $editor['source']['shop_source'] ?? [], 'seller_url'=>$sellerUrl, 'seller' => $item['seller'] ?? null, 'shop_name'=>$item['shop_name'] ?? null]);
            $source['order_edit'] = $editor;
            $item['note'] = \App\Services\Orders\ShopSourceSnapshot::append($item['note'] ?? null, $source);
            abort_if(strlen($item['note']) > 60000, 422, 'Dữ liệu SKU và ảnh vượt dung lượng lưu của dòng sản phẩm. Bản nháp chưa được lưu.');
        }
        $seller = $this->normalizeOptionalString($item['seller'] ?? null);
        $shopId = $this->normalizeOptionalString($item['shop_id'] ?? null);
        $shopName = $this->normalizeOptionalString($item['shop_name'] ?? null);

        return [
            ...$item,
            'seller' => $seller,
            'shop_id' => $shopId,
            'shop_name' => $shopName ?? $seller,
        ];
    }

    private function calculateDeclaredValue($trackingItems): string
    {
        return collect($trackingItems)->reduce(function (string $sum, OrderTrackingItem $trackingItem) {
            return $this->pricingService->addCny(
                $sum,
                $this->pricingService->multiplyCnyByQuantity((string) ($trackingItem->orderItem?->price_cny ?? 0), (int) ($trackingItem->quantity ?? 0)),
            );
        }, '0.00');
    }

    private function resolvePackageGroupingKey(OrderItem $item): string
    {
        $shopId = $this->normalizeOptionalString($item->shop_id);
        $shopName = $this->normalizeOptionalString($item->shop_name);
        $seller = $this->normalizeOptionalString($item->seller);

        if ($shopId !== null) {
            return 'shop-id:'.$shopId;
        }

        if ($shopName !== null) {
            return 'shop-name:'.mb_strtolower($shopName);
        }

        if ($seller !== null) {
            return 'seller:'.mb_strtolower($seller);
        }

        return 'unknown-seller';
    }

    /** Shared gates for the central workspace and the existing order workflow. */
    public function trackingCapabilities(OrderTracking $tracking): array
    {
        if ($tracking->order?->service_order_kind === 'consignment') {
            $reason = 'Điều chỉnh vận đơn tại luồng nghiệp vụ ký gửi.';
            return ['can_edit' => false, 'can_delete' => false, 'edit_reason' => $reason, 'delete_reason' => $reason];
        }
        $permissions = app(\App\Services\Auth\PermissionService::class);
        $reason = ! $permissions->allows(Auth::user(), 'orders.update') ? 'Bạn chưa có quyền sửa đơn hàng.'
            : (! $this->canUpdateOrder($tracking->order, ['packages' => []]) ? 'Trạng thái đơn hàng không cho phép quản lý vận đơn.' : null);
        $hasPackages = $tracking->relationLoaded('packages') ? $tracking->packages->isNotEmpty() : $tracking->packages()->exists();
        if (! $reason && $hasPackages) $reason = 'Vận đơn đã liên kết kiện hàng. Xử lý tại Kho Trung Quốc.';
        $deleteReason = $reason;
        $hasPurchases = $tracking->relationLoaded('taobaoPurchaseOrders') ? $tracking->taobaoPurchaseOrders->isNotEmpty() : $tracking->taobaoPurchaseOrders()->exists();
        if (! $deleteReason && $hasPurchases) $deleteReason = 'Vận đơn đã liên kết đơn mua; luồng hiện tại không cho phép xóa.';
        return ['can_edit' => $reason === null, 'can_delete' => $deleteReason === null, 'edit_reason' => $reason, 'delete_reason' => $deleteReason];
    }

    public function trackingRevision(OrderTracking $tracking): string
    {
        return hash('sha256', json_encode([$tracking->getAttributes(),
            $tracking->trackingItems()->orderBy('id')->get()->map->getAttributes()->all(),
            $tracking->taobaoPurchaseOrders()->orderBy('taobao_purchase_orders.id')->pluck('taobao_purchase_orders.id')->all(),
            $tracking->packages()->orderBy('id')->get(['id', 'received_at', 'updated_at'])->toArray()]));
    }

    /** Narrow adapter: never updates order status, pricing or unrelated tracking rows. */
    public function manageTracking($_, array $args): bool
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $permissions = app(\App\Services\Auth\PermissionService::class);
        $permissions->authorize(Auth::user(), 'orders.read');
        $permissions->authorize(Auth::user(), 'orders.update');
        return DB::transaction(function () use ($args) {
            $anchor = OrderTracking::findOrFail($args['id']);
            $order = Order::lockForUpdate()->findOrFail($anchor->order_id);
            $rows = $order->orderTrackings()->lockForUpdate()->orderBy('id')->get();
            $tracking = $rows->firstWhere('id', $anchor->id);
            abort_unless($tracking && hash_equals($this->trackingRevision($tracking), $args['revision']), 409, 'Vận đơn đã thay đổi. Hãy tải lại trước khi lưu.');
            // Warehouse writers lock the same tracking row before linking/receiving.
            $capability = $this->trackingCapabilities($tracking);
            $deleting = $args['delete'] ?? false;
            abort_unless($capability[$deleting ? 'can_delete' : 'can_edit'], 422, $capability[$deleting ? 'delete_reason' : 'edit_reason']);
            $input = $args['input'] ?? [];
            if (! $deleting) {
                validator($input, ['tracking_number' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/D'], 'carrier' => ['nullable', 'string', 'max:100'], 'note' => ['nullable', 'string', 'max:1000']])->validate();
            }
            $before = $tracking->toArray();
            $payloads = $rows->filter(fn ($row) => ! $deleting || $row->id !== $tracking->id)->map(function ($row) use ($tracking, $input) {
                $payload = $row->only(['id', 'tracking_number', 'carrier', 'dispatched_at', 'note']);
                return $row->id === $tracking->id ? array_replace($payload, $input) : $payload;
            })->values()->all();
            $this->syncOrderTrackings($order, $payloads, (string) $tracking->id);
            AuditLog::create(['user_id' => Auth::id(), 'action' => $deleting ? 'order_tracking_deleted' : 'order_tracking_updated', 'entity_type' => OrderTracking::class, 'entity_id' => (string) $tracking->id, 'before_data' => $before, 'after_data' => $deleting ? ['order_id' => $order->id] : $tracking->fresh()->toArray(), 'ip' => request()?->ip(), 'user_agent' => request()?->userAgent(), 'created_at' => now()]);
            return true;
        }, 3);
    }

    private function syncOrderTrackings(Order $order, array $trackingsInput, ?string $onlyTrackingId = null): void
    {
        app(\App\Services\Support\WalletCancellationWorkflow::class)->assertPurchaseAllowed($order);
        abort_if($order->service_order_kind === 'consignment', 422, 'Điều chỉnh vận đơn tại luồng nghiệp vụ ký gửi.');
        $orderItems = $order->items()->get()->keyBy(fn (OrderItem $item) => (string) $item->id);
        $existingTrackingsCollection = $order->orderTrackings()
            ->with(['trackingItems', 'packages' => fn ($packages) => $packages->lockForUpdate()])
            ->lockForUpdate()
            ->get();
        $existingTrackings = $existingTrackingsCollection
            ->keyBy(fn (OrderTracking $tracking) => (string) $tracking->id);
        $trackingPayloads = collect($trackingsInput)
            ->values()
            ->map(fn (array $trackingInput) => $this->normalizeTrackingPayload($trackingInput, $orderItems));

        $this->assertTrackingNumbersUniqueWithinOrder($trackingPayloads);
        app(\App\Services\Orders\DomesticTrackingPurchase::class)->validateBatch($order, $trackingPayloads, $existingTrackings);
        if ($trackingPayloads->contains('has_tracking_items', true)) {
            $effectiveAllocations = $trackingPayloads->map(function (array $payload) use ($existingTrackings, $orderItems) {
                $tracking = $existingTrackings->get($payload['id']);
                $hasWarehouseReceipt = $tracking?->packages->contains(fn (CnPackage $package) => $package->received_at !== null) ?? false;
                if ($tracking && (! $payload['has_tracking_items'] || $hasWarehouseReceipt)) {
                    $payload['package_items'] = $tracking->trackingItems->map(fn (OrderTrackingItem $item) => [
                        'order_item' => $orderItems->get((string) $item->order_item_id),
                        'quantity' => (int) $item->quantity,
                    ])->filter(fn (array $item) => $item['order_item'] !== null);
                }

                return $payload;
            });
            $this->assertTrackingQuantitiesWithinOrderLimits($effectiveAllocations, $orderItems);
        }

        $keepTrackingIds = [];

        foreach ($trackingPayloads as $payload) {
            if ($onlyTrackingId !== null && $payload['id'] !== $onlyTrackingId) {
                $keepTrackingIds[] = $payload['id'];
                continue;
            }
            if ($payload['taobao_purchase_order_ids'] !== null) {
                app(\App\Services\Orders\DomesticTrackingPurchase::class)->single($payload['taobao_purchase_order_ids']);
            }
            $selectedItems = $payload['package_items'];
            $tracking = null;

            if ($payload['id'] !== null) {
                $tracking = $existingTrackings->get($payload['id']);
            }

            if ($payload['id'] !== null && ! $tracking) {
                throw new HttpException(422, 'Tracking does not belong to this order.');
            }
            if ($tracking && $payload['taobao_purchase_order_ids'] !== null) {
                $beforeIds = $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $requestedIds = collect($payload['taobao_purchase_order_ids'])->sort()->values()->all();
                $expectedIds = $payload['expected_taobao_purchase_order_ids'];
                if (($expectedIds !== null && $beforeIds !== collect($expectedIds)->sort()->values()->all())
                    || ($expectedIds === null && $beforeIds !== $requestedIds)) {
                    throw new \App\Exceptions\CnPackageInputException('Liên kết vận đơn đã thay đổi hoặc thiếu phiên bản đối chiếu. Hãy mở lại cửa sổ vận đơn.');
                }
            }

            $keepWarehouseEvidence = $tracking?->packages->contains(fn (CnPackage $package) => $package->received_at !== null) ?? false;
            if ($keepWarehouseEvidence) {
                if (strtoupper(trim($tracking->tracking_number)) !== $payload['tracking_number']) {
                    throw new HttpException(422, 'Không thể đổi mã vận đơn đã được kho tiếp nhận.');
                }
                if ($payload['taobao_purchase_order_ids'] !== null) {
                    $before = $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                    $requested = collect($payload['taobao_purchase_order_ids'])->unique()->sort()->values()->all();
                    if ($before !== $requested) {
                        throw new HttpException(422, 'Dùng thao tác Xác minh đơn Taobao tại Kho Trung Quốc cho vận đơn đã tiếp nhận.');
                    }
                }
                $keepTrackingIds[] = (string) $tracking->id;
                $tracking->update([
                    'carrier' => $payload['carrier'] ?? $tracking->carrier,
                    'dispatched_at' => $payload['dispatched_at'],
                    'note' => $payload['note'],
                ]);

                continue;
            }

            $replaceTrackingItems = ! $tracking || $payload['has_tracking_items'];
            $declaredValue = $replaceTrackingItems
                ? $this->calculateDeclaredValueFromSelections($selectedItems)
                : $tracking->declared_value;

            $duplicateTracking = OrderTracking::query()
                ->where('tracking_number', $payload['tracking_number'])
                ->when(
                    $tracking,
                    fn (Builder $query) => $query->where('id', '!=', $tracking->id),
                )
                ->first();

            if ($duplicateTracking) {
                $message = (string) $duplicateTracking->order_id === (string) $order->id
                    ? sprintf('Tracking number "%s" already exists in this order.', $payload['tracking_number'])
                    : sprintf('Tracking number "%s" already exists in another order.', $payload['tracking_number']);

                throw new HttpException(422, $message);
            }

            $trackingAttributes = [
                'order_id' => $order->id,
                'tracking_number' => $payload['tracking_number'],
                'declared_value' => $declaredValue,
                'carrier' => $payload['carrier'] ?? 'VN Express',
                'dispatched_at' => $payload['dispatched_at'],
                'note' => $payload['note'],
                'status' => $tracking ? $tracking->status : 'pending',
            ];

            if ($tracking) {
                $tracking->update($trackingAttributes);
            } else {
                $tracking = OrderTracking::query()->create($trackingAttributes);
            }

            $keepTrackingIds[] = (string) $tracking->id;

            if ($replaceTrackingItems) {
                $tracking->trackingItems()->delete();
                foreach ($selectedItems as $selection) {
                    OrderTrackingItem::query()->create([
                        'order_tracking_id' => $tracking->id,
                        'order_item_id' => $selection['order_item']->id,
                        'quantity' => $selection['quantity'],
                    ]);
                }
            }

            if ($payload['taobao_purchase_order_ids'] === null && $payload['has_tracking_items']
                && $tracking->taobaoPurchaseOrders()->exists()) {
                app(\App\Services\Orders\DomesticTrackingPurchase::class)->validateLink(
                    $tracking, $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->all(), true,
                );
            }
            $this->reconcilePackagesWithTracking($tracking);

            if ($payload['taobao_purchase_order_ids'] !== null) {
                $purchaseIds = collect($payload['taobao_purchase_order_ids'])->unique()->values();
                app(\App\Services\Orders\DomesticTrackingPurchase::class)->validateLink($tracking, $purchaseIds->all(), true);
                $validCount = TaobaoPurchaseOrder::query()->where('order_id', $order->id)->whereIn('id', $purchaseIds)->count();
                if ($validCount !== $purchaseIds->count()) {
                    throw new HttpException(422, 'Đơn mua Taobao liên kết vận đơn không thuộc đơn VietTrung này.');
                }
                $beforePurchaseIds = $tracking->taobaoPurchaseOrders()->pluck('taobao_purchase_orders.id')->map(fn ($id) => (string) $id)->sort()->values()->all();
                $tracking->taobaoPurchaseOrders()->syncWithPivotValues($purchaseIds->all(), ['linked_by' => Auth::id()]);
                $afterPurchaseIds = $purchaseIds->map(fn ($id) => (string) $id)->sort()->values()->all();
                if ($beforePurchaseIds !== $afterPurchaseIds) {
                    AuditLog::create([
                        'user_id' => Auth::id(), 'action' => 'taobao_purchase_tracking_links_updated',
                        'entity_type' => OrderTracking::class, 'entity_id' => (string) $tracking->id,
                        'before_data' => ['taobao_purchase_order_ids' => $beforePurchaseIds],
                        'after_data' => ['taobao_purchase_order_ids' => $afterPurchaseIds],
                        'ip' => request()?->ip(), 'user_agent' => request()?->userAgent(), 'created_at' => now(),
                    ]);
                }
            }
        }

        $trackingsToDelete = $order->orderTrackings()
            ->whereNotIn('id', $keepTrackingIds === [] ? [-1] : $keepTrackingIds)
            ->get();

        foreach ($trackingsToDelete as $tracking) {
            if ($tracking->packages()->whereNotNull('received_at')->lockForUpdate()->first(['id'])) {
                throw new HttpException(422, sprintf('Không thể xóa mã vận đơn "%s" đã được kho tiếp nhận.', $tracking->tracking_number));
            }
            if (Schema::hasTable('taobao_purchase_order_trackings') && $tracking->taobaoPurchaseOrders()->exists()) {
                throw new HttpException(422, sprintf('Không thể xóa mã vận đơn "%s" vì đã liên kết với đơn mua Taobao.', $tracking->tracking_number));
            }
            CnPackage::query()
                ->where('order_tracking_id', $tracking->id)
                ->update([
                    'order_tracking_id' => null,
                    'order_id' => null,
                    'status' => 'unmatched',
                ]);

            $tracking->delete();
        }
    }

    private function normalizeTrackingPayload(array $trackingInput, $orderItems): array
    {
        $selectedItems = collect($trackingInput['tracking_items'] ?? $trackingInput['package_items'] ?? [])
            ->map(function (array $selection) use ($orderItems) {
                $orderItemId = (string) ($selection['order_item_id'] ?? '');
                $orderItem = $orderItems->get($orderItemId);

                if (! $orderItem) {
                    throw new HttpException(422, 'Selected tracking item does not belong to this order.');
                }

                $quantity = max(0, (int) ($selection['quantity'] ?? 0));

                if ($quantity <= 0) {
                    throw new HttpException(422, 'Tracking item quantity must be greater than 0.');
                }

                return [
                    'order_item' => $orderItem,
                    'quantity' => $quantity,
                ];
            })
            ->values();

        $trackingNumber = $this->normalizeOptionalString($trackingInput['tracking_number'] ?? null);

        if ($trackingNumber === null) {
            throw new HttpException(422, 'Tracking number is required.');
        }

        return [
            'id' => isset($trackingInput['id']) ? (string) $trackingInput['id'] : null,
            'tracking_number' => strtoupper($trackingNumber),
            'carrier' => $this->normalizeOptionalString($trackingInput['carrier'] ?? null),
            'dispatched_at' => $this->normalizeOptionalString($trackingInput['dispatched_at'] ?? null),
            'note' => $this->normalizeOptionalString($trackingInput['note'] ?? null),
            'package_items' => $selectedItems,
            'has_tracking_items' => isset($trackingInput['tracking_items']) || isset($trackingInput['package_items']),
            'expected_taobao_purchase_order_ids' => array_key_exists('expected_taobao_purchase_order_ids', $trackingInput)
                ? array_map('intval', $trackingInput['expected_taobao_purchase_order_ids'] ?? []) : null,
            // Omitted means preserve legacy links. An explicit array replaces only
            // the purchase links of this tracking; it never invokes purchase sync.
            'taobao_purchase_order_ids' => array_key_exists('taobao_purchase_order_ids', $trackingInput)
                ? array_map('intval', $trackingInput['taobao_purchase_order_ids'] ?? [])
                : null,
        ];
    }

    private function assertTrackingNumbersUniqueWithinOrder($trackingPayloads): void
    {
        $trackingNumbers = [];

        foreach ($trackingPayloads as $payload) {
            $trackingNumber = strtoupper((string) $payload['tracking_number']);

            if (isset($trackingNumbers[$trackingNumber])) {
                throw new HttpException(422, sprintf('Tracking number "%s" is duplicated in this order.', $payload['tracking_number']));
            }

            $trackingNumbers[$trackingNumber] = true;
        }
    }

    private function assertTrackingQuantitiesWithinOrderLimits($trackingPayloads, $orderItems): void
    {
        $totalsByOrderItemId = [];

        foreach ($trackingPayloads as $payload) {
            foreach ($payload['package_items'] as $selection) {
                $orderItemId = (string) $selection['order_item']->id;
                $totalsByOrderItemId[$orderItemId] = ($totalsByOrderItemId[$orderItemId] ?? 0) + $selection['quantity'];
            }
        }

        foreach ($totalsByOrderItemId as $orderItemId => $assignedQuantity) {
            /** @var OrderItem|null $orderItem */
            $orderItem = $orderItems->get($orderItemId);

            if (! $orderItem) {
                throw new HttpException(422, 'Selected tracking item does not belong to this order.');
            }

            if ($assignedQuantity > (int) $orderItem->quantity) {
                throw new HttpException(
                    422,
                    sprintf('Assigned tracking quantity exceeds available order quantity for item "%s".', $orderItem->product_name),
                );
            }
        }
    }

    private function calculateDeclaredValueFromSelections($selectedItems): string
    {
        return $selectedItems->reduce(function (string $sum, array $selection) {
            /** @var OrderItem $orderItem */
            $orderItem = $selection['order_item'];

            return $this->pricingService->addCny(
                $sum,
                $this->pricingService->multiplyCnyByQuantity((string) $orderItem->price_cny, (int) $selection['quantity']),
            );
        }, '0.00');
    }

    private function reconcilePackagesWithTracking(OrderTracking $tracking): void
    {
        $packages = CnPackage::query()
            ->where('tracking_number', $tracking->tracking_number)
            ->get();

        foreach ($packages as $package) {
            $package->update([
                'order_id' => $tracking->order_id,
                'order_tracking_id' => $tracking->id,
                'declared_value' => $tracking->declared_value,
                'carrier' => $package->carrier ?: ($tracking->carrier ?: 'VN Express'),
                'status' => 'matched',
            ]);
        }

        $hasPackages = $packages->isNotEmpty();
        $hasReceivedPackages = $packages->contains(fn (CnPackage $package) => $package->received_at !== null);

        $tracking->update([
            'status' => $hasReceivedPackages ? 'received' : ($hasPackages ? 'matched' : 'pending'),
        ]);
    }

    private function orderRelations(): array
    {
        return [
            'items',
            'customer',
            'creator',
            'approver',
            'purchaseAssignment.owner',
            'cnPackages.warehouse',
            'cnPackages.orderTracking',
            'orderTrackings.trackingItems.orderItem',
            'orderTrackings.packages',
            'depositVoucher.transactions',
            'deliveryRequest.address',
        ];
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized !== '' ? $normalized : null;
    }

    private function filled(array $values, string $key): bool
    {
        if (! array_key_exists($key, $values)) {
            return false;
        }

        $value = $values[$key];

        return $value !== null && trim((string) $value) !== '';
    }
}
