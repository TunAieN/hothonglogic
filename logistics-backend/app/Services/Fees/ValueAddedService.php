<?php

namespace App\Services\Fees;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Services\Orders\ConsignmentAccess;
use App\Services\Orders\ConsignmentPilot;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ValueAddedService
{
    public const CODES = ['INSPECTION', 'WOOD_PACKING', 'SHOCK_PROTECTION'];

    private const MIXED_PACKAGE_NOTE = 'Kiện có sản phẩm ngoài phạm vi; cần khách đồng ý gia cố toàn kiện.';

    private const PREREQUISITES = ['WOOD_PACKING' => ['INSPECTION', 'SHOCK_PROTECTION'], 'SHOCK_PROTECTION' => ['INSPECTION']];

    public function __construct(private QuantityFeeCalculator $calculator) {}

    public static function inputRules(): array
    {
        return ['services' => 'sometimes|array|max:3', 'services.*.service_id' => 'required|integer|distinct',
            'services.*.rate_card_id' => 'required|integer', 'services.*.scope' => 'required|in:order,items',
            'services.*.item_ids' => 'present|array|max:100', 'services.*.item_ids.*' => 'integer|distinct',
            'services.*.item_positions' => 'sometimes|array|max:100',
            'services.*.item_positions.*' => 'integer|min:0|max:499',
            'services.*.consent_evidence' => 'required|string|min:5|max:2000'];
    }

    public function enroll(Order $order, array $input, ?int $accountId, ?int $actorId): void
    {
        $itemIds = null;
        foreach ($input['services'] ?? [] as $service) {
            abort_unless($order->wasRecentlyCreated && DB::transactionLevel() > 0, 409, 'Đăng ký dịch vụ khi tạo đơn cần cùng giao dịch với đơn mới.');
            $positions = array_map('intval', $service['item_positions'] ?? []);
            abort_unless($service['item_ids'] === [] && count(array_unique($positions)) === count($positions)
                && ($service['scope'] === 'items' ? $positions !== [] : $positions === []), 422, 'Phạm vi dịch vụ không khớp sản phẩm đã chọn.');
            if ($positions) {
                $itemIds ??= $order->items()->orderBy('id')->pluck('id')->all();
                foreach ($positions as $position) {
                    abort_unless(isset($itemIds[$position]), 422, 'Phạm vi dịch vụ chứa dòng sản phẩm không có trong đơn.');
                    $service['item_ids'][] = $itemIds[$position];
                }
            }
            $this->storeRequest($order->id, $service, $accountId, $actorId, creatingOrder: true);
        }
    }

    public function catalogue(): array
    {
        return DB::table('fee_services')->whereIn('code', self::CODES)->where('is_active', true)->get()->map(function ($service) {
            $cards = FeeRateCard::where('service_id', $service->id)->where('status', 'published')->whereNotNull('quantity_rules')
                ->where('name', 'not like', ConsignmentPilot::RATE_PREFIX.'%')
                ->where('effective_from', '<=', now())->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))->get();
            if ($cards->count() !== 1) {
                return null;
            }
            $card = $cards->first();
            $rules = json_decode($card->getRawOriginal('quantity_rules'), true, flags: JSON_THROW_ON_ERROR);
            $this->calculator->validate($rules);

            return ['service_id' => $service->id, 'code' => $service->code, 'name' => $service->name, 'description' => $service->description,
                'rate_card_id' => $card->id, 'version' => $card->version, 'rules' => $rules];
        })->filter()->values()->all();
    }

    public function customerOptions(Order $order): ?array
    {
        if (! config('consignment.enabled') || ! BusinessWriteGuard::enabled()) {
            return null;
        }
        try {
            $this->assertMutable($order);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            return null;
        }
        $registered = OrderServiceRequest::where('order_id', $order->id)->where('status', '!=', 'cancelled')->pluck('service_id')->all();
        $available = array_values(array_filter($this->catalogue(), fn ($service) => ! in_array($service['service_id'], $registered, true)));

        return $available ? ['services' => $available, 'items' => $order->items()->where('quantity', '>', 0)->orderBy('id')->get(['id', 'product_name', 'quantity'])] : null;
    }

    public function propose(int $orderId, int $actorId, array $input): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        ConsignmentAccess::staff($actorId, 'orders.read');
        ConsignmentAccess::staff($actorId, 'cn_packages.update');
        $data = Validator::make($input, ['service_id' => 'required|integer|min:1', 'rate_card_id' => 'required|integer|min:1',
            'reason' => 'required|string|min:10|max:500'])->validate();

        return DB::transaction(function () use ($orderId, $actorId, $data) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $packages = $order->cnPackages()->get();
            abort_unless($packages->contains(fn ($package) => $package->received_at !== null), 409, 'Chỉ đề xuất sau khi kho đã tiếp nhận hàng.');
            foreach ($packages as $package) {
                ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
            }
            $options = $this->customerOptions($order);
            $card = collect($options['services'] ?? [])->first(fn ($service) =>
                $service['service_id'] === (int) $data['service_id'] && $service['rate_card_id'] === (int) $data['rate_card_id']);
            abort_unless($card, 409, 'Dịch vụ không còn khả dụng theo phạm vi và bảng giá này.');
            $this->assertServiceSequence($orderId, $card['code'], $packages->modelKeys());
            $url = $order->service_order_kind === 'consignment' ? '/tai-khoan/ky-gui?order='.$orderId : '/tai-khoan/don-mua-ho/'.$orderId;
            $notice = app(\App\Services\Payments\CustomerNotificationService::class)->create([
                'customer_id' => $order->customer_id, 'order_id' => $orderId, 'sent_by' => $actorId,
                'type' => 'vas_proposed', 'title' => 'Kho đề xuất '.$card['name'],
                'body' => 'Kho đề xuất dịch vụ cho toàn đơn theo bảng giá phiên bản '.$card['version'].'. '
                    .$data['reason'].' Xem chi tiết đơn và đăng ký nếu đồng ý.',
                'action_url' => $url, 'idempotency_key' => 'vas-proposal:'.$orderId.':'.$card['rate_card_id'],
                'metadata' => ['service_id' => $card['service_id'], 'rate_card_id' => $card['rate_card_id'], 'scope' => 'order'],
            ]);
            if ($notice->wasRecentlyCreated) {
                $this->audit($orderId, $actorId, 'vas_proposed', [...$notice->metadata, 'notification_id' => $notice->id]);
            }

            return ['notification_id' => $notice->id, 'created' => $notice->wasRecentlyCreated];
        }, 3);
    }

    public function request(int $orderId, array $input, ?int $accountId, ?int $actorId): OrderServiceRequest
    {
        return $this->storeRequest($orderId, $input, $accountId, $actorId);
    }

    private function storeRequest(int $orderId, array $input, ?int $accountId, ?int $actorId, bool $creatingOrder = false): OrderServiceRequest
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make($input, ['service_id' => 'required|integer', 'rate_card_id' => 'required|integer',
            'scope' => 'required|in:order,items', 'item_ids' => 'present|array|max:100', 'item_ids.*' => 'integer|distinct',
            'consent_evidence' => 'required|string|min:5|max:2000'])->validate();

        return DB::transaction(function () use ($orderId, $data, $accountId, $actorId, $creatingOrder) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            abort_if($creatingOrder && $actorId && (int) $order->created_by !== $actorId, 403);
            $this->assertActor($order, $accountId, $actorId, $creatingOrder ? 'orders.create' : 'orders.update');
            $this->assertMutable($order);
            if (! $order->financial_policy_version) {
                abort_unless(\App\Services\Finance\FinancialSchema::installed(), 503, 'Dịch vụ gia tăng cần cấu trúc phân bổ tài chính.');
                $order->forceFill(['financial_policy_version' => 1])->save();
            }
            abort_if(! $accountId && $order->cnPackages()->whereNotNull('received_at')->exists(), 409, 'Hàng đã về kho; khách cần trực tiếp đồng ý bổ sung dịch vụ.');
            $catalogue = ConsignmentPilot::order($order) && $creatingOrder && $accountId
                && ConsignmentPilot::customer(\App\Models\CustomerAccount::find($accountId))
                ? ConsignmentPilot::rates()
                : $this->catalogue();
            $card = collect($catalogue)->first(fn ($c) => $c['service_id'] === (int) $data['service_id'] && $c['rate_card_id'] === (int) $data['rate_card_id']);
            abort_unless($card, 409, 'Phiên bản giá đã thay đổi; xem lại bảng giá và xác nhận.');
            $itemIds = array_map('intval', $data['item_ids']);
            sort($itemIds);
            abort_if(($data['scope'] === 'order' && $itemIds !== []) || ($data['scope'] === 'items' && ($itemIds === [] || $order->items()->whereIn('id', $itemIds)->where('quantity', '>', 0)->count() !== count($itemIds))), 422, 'Phạm vi sản phẩm không hợp lệ.');
            $prior = OrderServiceRequest::where('order_id', $orderId)->where('service_id', $data['service_id'])->where('status', '!=', 'cancelled')->first();
            if ($prior) {
                abort_unless($prior->status === 'requested' && $prior->scope === $data['scope'] && $prior->item_ids === $itemIds
                    && (int) $prior->rate_card_id === (int) $data['rate_card_id'], 409, 'Yêu cầu dịch vụ đã tồn tại với phạm vi khác; cần xử lý thay đổi có lịch sử.');

                return $prior;
            }
            $packages = $order->cnPackages()->whereNotNull('received_at')->get();
            $affectedIds = $data['scope'] === 'order' ? $packages->modelKeys()
                : $order->cnPackages()->whereNotNull('received_at')
                    ->whereHas('packageItems', fn ($items) => $items->whereIn('order_item_id', $itemIds))->pluck('id')->all();
            $this->assertServiceSequence($orderId, $card['code'], $affectedIds);
            $request = OrderServiceRequest::create(['order_id' => $orderId, 'service_id' => $data['service_id'], 'rate_card_id' => $data['rate_card_id'],
                'scope' => $data['scope'], 'item_ids' => $itemIds, 'price_snapshot' => $card, 'status' => 'requested',
                'requested_by_account_id' => $accountId, 'requested_by' => $actorId, 'consent_evidence' => $data['consent_evidence'], 'accepted_at' => now()]);
            $this->audit($orderId, $actorId, 'vas_requested', ['request_id' => $request->id, 'account_id' => $accountId, 'price' => $card, 'item_ids' => $itemIds]);
            foreach ($packages as $package) $this->mapPackage($package);

            return $request;
        }, 3);
    }

    private function assertServiceSequence(int $orderId, string $code, array $packageIds): void
    {
        if (! $packageIds) {
            return;
        }
        $work = OrderServiceRequest::where('order_id', $orderId)->where('status', 'requested')->with(['tasks' => fn ($tasks) => $tasks
            ->whereIn('cn_package_id', $packageIds)->whereIn('status', ['in_progress', 'completed'])])->get();
        foreach ($work as $existing) {
            abort_if(in_array($code, self::PREREQUISITES[$existing->price_snapshot['code']] ?? [], true)
                && $existing->tasks->isNotEmpty(), 409, 'Kiện đã đi qua công đoạn này. Liên hệ hỗ trợ để đánh giá dịch vụ bổ sung.');
            abort_if($code !== 'INSPECTION' && $existing->tasks->contains(fn ($task) =>
                $task->status === 'completed' && ($task->calculation_snapshot['price']['rules']['measurement_basis'] ?? null) === 'final'),
                409, 'Kiện đã chốt phí theo cân cuối. Liên hệ hỗ trợ để đối soát trước khi gia cố thêm.');
        }
    }

    public function cancel(int $requestId, ?int $accountId, ?int $actorId, string $reason): void
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $orderId = OrderServiceRequest::findOrFail($requestId)->order_id;
        DB::transaction(function () use ($orderId, $requestId, $accountId, $actorId, $reason) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $this->assertActor($order, $accountId, $actorId);
            $this->assertMutable($order);
            $request = OrderServiceRequest::lockForUpdate()->findOrFail($requestId);
            if ($request->status === 'cancelled') {
                return;
            }
            abort_if(mb_strlen(trim($reason)) < 5, 422, 'Cần lý do hủy dịch vụ.');
            abort_if($request->tasks()->whereIn('status', ['in_progress', 'completed', 'incident'])->exists(), 409, 'Dịch vụ đã thực hiện/đang xử lý; liên hệ hỗ trợ.');
            abort_if($order->cnPackages()->whereNotNull('received_at')->exists(), 409, 'Đã nhập kho; cần phương án hỗ trợ được duyệt và khách đồng ý thay đổi dịch vụ.');
            $request->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $request->tasks()->update(['status' => 'cancelled', 'note' => $reason, 'updated_at' => now()]);
            $this->audit($orderId, $actorId, 'vas_cancelled', ['request_id' => $requestId, 'account_id' => $accountId, 'reason' => $reason]);
        }, 3);
    }

    /** Call under the order lock on receiving/retry; unique request/package prevents duplicate physical tasks. */
    public function mapPackage(CnPackage $package): void
    {
        abort_unless(DB::transactionLevel() > 0, 409, 'Ánh xạ dịch vụ cần giao dịch khóa đơn.');
        foreach (OrderServiceRequest::where('order_id', $package->order_id)->where('status', 'requested')->orderBy('id')->get() as $request) {
            if ($request->scope === 'items' && ! $package->packageItems()->whereIn('order_item_id', $request->item_ids)->exists()) {
                continue;
            }
            $task = OrderServiceTask::firstOrCreate(
                ['request_id' => $request->id, 'cn_package_id' => $package->id],
                ['status' => 'waiting'],
            );
            $scope = $this->mixedPackageScope($task, $request, $package);
            if ($scope && ($task->calculation_snapshot['parcel_consent']['hash'] ?? null) !== $scope['hash']) {
                abort_if($task->status === 'in_progress', 409, 'Đã ghi nhận công việc; cần hỗ trợ đối soát trước khi đổi nội dung kiện.');
                if ($task->status === 'waiting') {
                    $task->update(['status' => 'incident', 'note' => self::MIXED_PACKAGE_NOTE]);
                }
            } elseif (! $scope && $task->status === 'incident' && $task->note === self::MIXED_PACKAGE_NOTE) {
                $task->update(['status' => 'waiting', 'note' => null]);
            }
        }
    }

    private function mixedPackageScope(OrderServiceTask $task, OrderServiceRequest $request, CnPackage $package): ?array
    {
        if ($request->scope !== 'items' || $request->price_snapshot['code'] === 'INSPECTION'
            || ! $package->received_at || (int) $package->order_id !== (int) $request->order_id) {
            return null;
        }
        $items = $package->packageItems()->with('orderItem:id,order_id,product_name')->orderBy('order_item_id')->get();
        abort_if($items->contains(fn ($item) => (int) $item->orderItem?->order_id !== (int) $request->order_id), 409, 'Cần đối soát sản phẩm và kiện trước khi thực hiện dịch vụ.');
        $rows = $items->map(fn ($item) => [
            'id' => (int) $item->order_item_id,
            'name' => $item->orderItem->product_name,
            'quantity' => (int) $item->quantity,
            'selected' => in_array((int) $item->order_item_id, $request->item_ids, true),
        ]);
        if ($rows->where('selected', true)->isEmpty() || $rows->where('selected', false)->isEmpty()) {
            return null;
        }
        $price = $request->price_snapshot;
        $snapshot = ['order_id' => (int) $request->order_id, 'request_id' => $request->id, 'task_id' => $task->id,
            'package_id' => $package->id, 'tracking' => $package->tracking_number, 'items' => $rows->all(), 'price' => $price];

        return $snapshot + ['hash' => \App\Services\Finance\FinancialCommandService::hash($snapshot)];
    }

    public function parcelConsentOffer(OrderServiceTask $task, OrderServiceRequest $request): ?array
    {
        if ($request->status !== 'requested' || $task->status !== 'incident' || ($task->calculation_snapshot['work_confirmed_at'] ?? null)) {
            return null;
        }
        $package = CnPackage::findOrFail($task->cn_package_id);

        return $this->mixedPackageScope($task, $request, $package);
    }

    public function hasRecordedWork(int $orderId): bool
    {
        return OrderServiceRequest::where('order_id', $orderId)->whereHas('tasks', fn ($tasks) => $tasks
            ->where(fn ($work) => $work->whereIn('status', ['in_progress', 'completed'])
                ->orWhereNotNull('actual_quantity')->orWhere('confirmed_cost_vnd', '>', 0)))->exists();
    }

    public function acceptParcelScope(int $taskId, int $accountId, string $hash): OrderServiceTask
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $requestId = OrderServiceTask::findOrFail($taskId)->request_id;
        $orderId = OrderServiceRequest::findOrFail($requestId)->order_id;

        return DB::transaction(function () use ($orderId, $requestId, $taskId, $accountId, $hash) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $this->assertActor($order, $accountId, null);
            $request = OrderServiceRequest::lockForUpdate()->findOrFail($requestId);
            $task = OrderServiceTask::lockForUpdate()->findOrFail($taskId);
            $package = CnPackage::lockForUpdate()->findOrFail($task->cn_package_id);
            $snapshot = $task->calculation_snapshot ?? [];
            $scope = $this->mixedPackageScope($task, $request, $package);
            abort_unless($request->status === 'requested' && $scope && hash_equals($scope['hash'], $hash), 409, 'Phạm vi kiện hoặc bảng giá đã thay đổi. Hãy tải lại chi tiết dịch vụ.');
            if (($snapshot['parcel_consent']['hash'] ?? null) === $hash && $task->status !== 'incident') {
                return $task;
            }
            $this->assertMutable($order);
            abort_unless($task->status === 'incident' && empty($snapshot['work_confirmed_at']), 409, 'Công việc đã thay đổi trạng thái; liên hệ hỗ trợ để đối soát.');
            $proof = $scope + ['account_id' => $accountId, 'accepted_at' => now()->toIso8601String()];
            $task->update(['status' => 'waiting', 'note' => null, 'calculation_snapshot' => [...$snapshot, 'parcel_consent' => $proof]]);
            $this->audit($orderId, null, 'vas_parcel_scope_accepted', $proof);

            return $task;
        }, 3);
    }

    public function complete(int $taskId, int $actorId, array $input): OrderServiceTask
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make($input, ['quantity' => 'required|integer|min:0|max:100000', 'evidence' => 'required|array|min:1|max:20',
            'evidence.*' => 'required|string|max:2000', 'note' => 'required|string|max:2000', 'confirmed_cost_vnd' => 'nullable|integer|min:0|max:9999999999999'])->validate();
        $requestId = OrderServiceTask::findOrFail($taskId)->request_id;
        $orderId = OrderServiceRequest::findOrFail($requestId)->order_id;

        return DB::transaction(function () use ($taskId, $requestId, $orderId, $actorId, $data) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $this->assertMutable($order);
            $request = OrderServiceRequest::lockForUpdate()->findOrFail($requestId);
            $task = OrderServiceTask::lockForUpdate()->findOrFail($taskId);
            $package = CnPackage::lockForUpdate()->findOrFail($task->cn_package_id);
            ConsignmentAccess::staff($actorId, 'cn_packages.update', (int) $package->warehouse_id);
            abort_unless((int) $package->order_id === (int) $orderId && $package->received_at, 422, 'Kiện chưa được tiếp nhận đúng đơn.');
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $work = $task->calculation_snapshot ?? [];
            $workHash = \App\Services\Finance\FinancialCommandService::hash([...$data, 'confirmed_cost_vnd' => $data['confirmed_cost_vnd'] ?? null]);
            if ($work['work_confirmed_at'] ?? null) {
                abort_unless(hash_equals((string) $work['work_hash'], $workHash), 409, 'Kết quả công việc đã xác nhận; không sửa bằng chứng hoặc giá vốn trực tiếp.');
            }
            if ($task->status === 'completed') {
                abort_unless(($task->calculation_snapshot['request_hash'] ?? null) === $hash || ($work['work_confirmed_at'] ?? null), 409, 'Dịch vụ đã hoàn thành với kết quả khác.');

                app(ServiceChargeBilling::class)->record($task, $request);
                return $task;
            }
            abort_unless($request->status === 'requested' && in_array($task->status, ['waiting', 'in_progress'], true), 409, 'Dịch vụ không ở trạng thái thực hiện được.');
            if ($request->scope === 'items') {
                abort_unless($package->packageItems()->whereIn('order_item_id', $request->item_ids)->exists(), 409, 'Kiện không còn sản phẩm thuộc phạm vi dịch vụ.');
            }
            $scope = $this->mixedPackageScope($task, $request, $package);
            abort_if($scope && ($work['parcel_consent']['hash'] ?? null) !== $scope['hash'], 409, 'Cần khách xác nhận gia cố toàn kiện theo nội dung hiện tại.');
            $proof = array_intersect_key($work, ['parcel_consent' => true]);
            $code = $request->price_snapshot['code'];
            $prerequisites = self::PREREQUISITES[$code] ?? [];
            $earlierRequests = OrderServiceRequest::where('order_id', $orderId)->where('status', 'requested')->get()
                ->filter(fn ($r) => in_array($r->price_snapshot['code'], $prerequisites, true));
            foreach ($earlierRequests as $earlier) {
                $earlierTask = $earlier->tasks()->where('cn_package_id', $package->id)->first();
                abort_if($earlierTask && ! in_array($earlierTask->status, ['completed', 'cancelled'], true)
                    && ! ($earlierTask->status === 'in_progress' && ($earlierTask->calculation_snapshot['work_confirmed_at'] ?? null)), 422, 'Cần hoàn thành kiểm đếm/chống sốc theo thứ tự trước khi gia cố tiếp.');
            }
            abort_unless($package->received_at && (int) $package->order_id === (int) $orderId, 422, 'Kiện chưa được tiếp nhận đúng đơn.');
            $rules = $request->price_snapshot['rules'];
            $stage = match ($rules['measurement_basis']) {
                'initial' => 'initial', 'before_service' => 'before_service', 'final' => 'final',
            };
            $measurement = CnPackageMeasurement::where('cn_package_id', $package->id)->where('stage', $stage)
                ->when($stage === 'before_service', fn ($q) => $q->where('service_task_id', $taskId))->orderBy('id', $stage === 'initial' ? 'asc' : 'desc')->first();
            $quantities = ['package' => '1'];
            $offsets = [];
            if ($request->price_snapshot['code'] === 'INSPECTION') {
                $eligible = $package->packageItems()->when($request->scope === 'items', fn ($q) => $q->whereIn('order_item_id', $request->item_ids))->sum('quantity');
                abort_unless($data['quantity'] > 0 && $data['quantity'] === (int) $eligible, 422, 'Hoàn tất kiểm đếm cần đủ số lượng thực nhận thuộc phạm vi yêu cầu của kiện.');
                $quantities['item'] = (string) $data['quantity'];
                $offsets['item'] = (string) $request->tasks()->where('status', 'completed')->sum('actual_quantity');
            }
            $needsMeasurement = collect($rules['components'])->contains(fn ($c) => in_array($c['basis_unit'], ['actual_kg', 'm3', 'volumetric_kg', 'chargeable_kg'], true));
            $usableFinal = isset($work['work_confirmed_at']) && $measurement && (int) $measurement->id > (int) ($work['measurement_floor_id'] ?? PHP_INT_MAX);
            if ($needsMeasurement && $stage === 'final' && ! $usableFinal) {
                if ($work['work_confirmed_at'] ?? null) return $task;
                $task->update(['status' => 'in_progress', 'actual_quantity' => $code === 'INSPECTION' ? $data['quantity'] : 1,
                    'evidence' => $data['evidence'], 'note' => $data['note'], 'confirmed_cost_vnd' => $data['confirmed_cost_vnd'] ?? null,
                    'performed_by' => $actorId, 'calculation_snapshot' => $proof + ['work_confirmed_at' => now()->toIso8601String(),
                        'work_hash' => $workHash, 'work_request_hash' => $hash, 'work_quantity_input' => $data['quantity'],
                        'measurement_floor_id' => (int) CnPackageMeasurement::where('cn_package_id', $package->id)->max('id')]]);
                $this->audit($orderId, $actorId, 'vas_work_recorded', ['task_id' => $taskId, 'work_hash' => $workHash, 'awaiting_final_measurement' => true]);
                return $task;
            }
            abort_if($needsMeasurement && ! $measurement, 422, 'Chưa có cân đo đúng giai đoạn của bảng giá đã chấp thuận.');
            if ($measurement) {
                $quantities += $this->calculator->measurements(['weight_kg' => $measurement->weight_kg, 'length_cm' => $measurement->length_cm,
                    'width_cm' => $measurement->width_cm, 'height_cm' => $measurement->height_cm], $rules['volumetric_divisor']);
            }
            if ($code === 'INSPECTION') {
                $scopeQuantity = (int) $order->items()->when($request->scope === 'items', fn ($q) => $q->whereIn('id', $request->item_ids))->sum('quantity');
                $previousQuantity = (int) ($offsets['item'] ?? 0);
                $quote = app(InspectionPricing::class)->calculate($rules, $quantities, $previousQuantity, $scopeQuantity);
            } else {
                $quote = $this->calculator->calculate($rules, $quantities, $offsets);
            }
            $task->update(['status' => 'completed', 'actual_quantity' => $request->price_snapshot['code'] === 'INSPECTION' ? $data['quantity'] : 1,
                'amount_vnd' => $quote['amount_vnd'], 'confirmed_cost_vnd' => $data['confirmed_cost_vnd'] ?? null,
                'calculation_snapshot' => $quote + $proof + ['price' => $request->price_snapshot, 'measurement_id' => $measurement?->id,
                    'request_hash' => $work['work_request_hash'] ?? $hash]
                    + (isset($work['work_confirmed_at']) ? collect($work)->only(['work_confirmed_at', 'work_hash', 'work_quantity_input', 'measurement_floor_id'])->all() + ['priced_by' => $actorId] : []),
                'evidence' => $data['evidence'], 'note' => $data['note'], 'performed_by' => isset($work['work_confirmed_at']) ? $task->performed_by : $actorId, 'completed_at' => now()]);
            $this->audit($orderId, $actorId, 'vas_completed', ['task_id' => $taskId, 'amount_vnd' => $task->amount_vnd, 'snapshot' => $task->calculation_snapshot]);
            app(ServiceChargeBilling::class)->record($task, $request);
            app(\App\Services\Orders\ConsignmentNotifications::class)->send($order, 'service-completed:'.$task->id,
                'Đã hoàn tất '.$request->price_snapshot['name'], 'Kho đã hoàn tất dịch vụ cho kiện #'.$package->id.'. Xem hình ảnh và kết quả trong chi tiết đơn.',
                ['task_id' => $task->id, 'amount_vnd' => $task->amount_vnd]);

            return $task;
        }, 3);
    }

    /** Caller holds order/package locks. Final-basis physical work is frozen before pricing. */
    public function assertFinalMeasurementAllowed(int $packageId, array $values): void
    {
        $tasks = OrderServiceTask::where('cn_package_id', $packageId)->where('status', '!=', 'cancelled')->get();
        $requests = OrderServiceRequest::whereIn('id', $tasks->pluck('request_id'))->get()->keyBy('id');
        foreach ($tasks as $task) {
            $finalBasis = ($requests[$task->request_id]->price_snapshot['rules']['measurement_basis'] ?? null) === 'final';
            if ($task->status !== 'completed') {
                abort_unless($finalBasis && $task->status === 'in_progress' && ($task->calculation_snapshot['work_confirmed_at'] ?? null),
                    422, 'Cần hoàn thành/hủy hợp lệ dịch vụ hoặc ghi nhận công việc chờ tính phí theo cân cuối.');
            } elseif ($finalBasis && ($task->calculation_snapshot['measurement_id'] ?? null)) {
                $pricedMeasurement = CnPackageMeasurement::findOrFail($task->calculation_snapshot['measurement_id']);
                foreach (['weight_kg', 'length_cm', 'width_cm', 'height_cm'] as $field) {
                    abort_unless(\Brick\Math\BigDecimal::of($pricedMeasurement->$field)->isEqualTo(\Brick\Math\BigDecimal::of($values[$field])),
                        409, 'Thông số cuối đã dùng tính phí dịch vụ; cần phương án điều chỉnh có duyệt trước khi thay đổi.');
                }
            }
        }
    }

    public function finalizeAfterMeasurement(CnPackageMeasurement $measurement, int $actorId): void
    {
        abort_unless(DB::transactionLevel() > 0 && $measurement->stage === 'final', 409, 'Chốt phí theo cân cuối cần transaction và số đo cuối thực tế.');
        $tasks = OrderServiceTask::where('cn_package_id', $measurement->cn_package_id)->where('status', 'in_progress')->get()
            ->filter(fn ($task) => $task->calculation_snapshot['work_confirmed_at'] ?? null);
        $requests = OrderServiceRequest::whereIn('id', $tasks->pluck('request_id'))->get()->keyBy('id');
        foreach ($tasks->sortBy(fn ($task) => array_search($requests[$task->request_id]->price_snapshot['code'], ['INSPECTION', 'SHOCK_PROTECTION', 'WOOD_PACKING'], true)) as $task) {
            $this->complete($task->id, $actorId, ['quantity' => $task->calculation_snapshot['work_quantity_input'],
                'evidence' => $task->evidence, 'note' => $task->note, 'confirmed_cost_vnd' => $task->confirmed_cost_vnd]);
        }
    }

    private function assertActor(Order $order, ?int $accountId, ?int $staffId, string $permission = 'orders.update'): void
    {
        abort_unless($accountId || $staffId, 403);
        if ($staffId) {
            ConsignmentAccess::staff($staffId, $permission);
        }
        if ($accountId) {
            abort_unless(DB::table('customer_accounts')->where('id', $accountId)->where('customer_id', $order->customer_id)->exists(), 404);
        }
    }

    private function assertMutable(Order $order): void
    {
        \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $order->id);
        abort_if(in_array($order->status, ['cancelled', 'shipped', 'delivered', 'completed'], true)
            || DB::table('cn_batch_packages')->whereIn('cn_package_id', $order->cnPackages()->select('id'))->exists(), 409, 'Đơn đã đóng hoặc kiện đã được gom lô; xử lý qua hỗ trợ.');
    }

    private function audit(int $orderId, ?int $actorId, string $action, array $data): void
    {
        AuditLog::create(['user_id' => $actorId, 'action' => $action, 'entity_type' => 'Order', 'entity_id' => $orderId, 'after_data' => $data, 'created_at' => now()]);
    }
}
