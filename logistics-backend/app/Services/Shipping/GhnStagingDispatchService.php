<?php

namespace App\Services\Shipping;

use App\Models\AuditLog;
use App\Models\CustomerPaymentIntent;
use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Models\ShipmentTrackingEvent;
use App\Models\ShippingTask;
use App\Models\VnPackage;
use App\Support\BusinessWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnStagingDispatchService
{
    private const SIMULATION = [
        'ready' => ['prepared'],
        'prepared' => ['handed_over'],
        'handed_over' => ['in_transit'],
        'in_transit' => ['out_for_delivery'],
        'out_for_delivery' => ['delivered', 'delivery_failed', 'refused'],
        'delivery_failed' => ['out_for_delivery', 'returning'],
        'refused' => ['returning'],
        'returning' => ['returned'],
        'returned' => ['received_back'],
        'received_back' => ['prepared'],
        'delivered' => ['cod_collected'],
        'cod_collected' => ['settlement_pending'],
        'settlement_pending' => ['settled'],
        'settled' => ['completed'],
    ];

    public function __construct(
        private readonly GhnClient $client,
        private readonly GhnService $ghn,
        private readonly GhnInsuranceValueService $insurance,
        private readonly ShipmentService $shipments,
        private readonly DispatchEligibilityService $eligibility,
    ) {}

    public function submit(int $taskId): array
    {
        $this->guard();
        $existing = GhnStagingDispatch::query()->where('shipping_task_id', $taskId)->first();
        if ($existing?->state === 'created') {
            return $this->view($taskId);
        }
        $shop = $this->client->verifyStagingShop();
        [$dispatch, $lookupFirst] = DB::transaction(fn () => $this->reserve($taskId, $shop), 3);
        if ($dispatch->state === 'created') {
            return $this->view($taskId);
        }

        $possiblySent = $lookupFirst;
        try {
            $detail = null;
            if ($lookupFirst) {
                try {
                    $detail = $this->client->stagingOrder($dispatch->client_order_code, byClientCode: true);
                } catch (HttpException $failure) {
                    if ($failure->getStatusCode() !== 404) {
                        throw $failure;
                    }
                }
            }
            $creationFee = null;
            if ($detail === null) {
                $payload = $dispatch->payload;
                $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $taskId)->firstOrFail();
                $this->eligibility->assertCodAmount($case, PaymentVoucher::query()->findOrFail($dispatch->payment_voucher_id));
                $options = $this->client->availableServices($payload['to_district_id']);
                if (! collect($options)->contains(fn ($option) => (int) ($option['service_type_id'] ?? 0) === $payload['service_type_id'])) {
                    throw new HttpException(422, 'GHN Staging không cung cấp dịch vụ phù hợp trên tuyến này.');
                }
                $possiblySent = true;
                $created = $this->client->createOrder($dispatch->payload);
                $code = $this->orderCode($created);
                $detail = $this->client->stagingOrder($code);
                if ($this->orderCode($detail) !== $code) {
                    throw new HttpException(502, 'Mã vận đơn GHN Staging không khớp khi tra cứu.');
                }
                $candidate = filter_var($created['total_fee'] ?? null, FILTER_VALIDATE_INT);
                $creationFee = $candidate !== false && $candidate >= 0 ? $candidate : null;
            }
            try {
                $socFee = $this->client->stagingOrderFee($this->orderCode($detail));
            } catch (HttpException $failure) {
                if ($creationFee === null) {
                    throw $failure;
                }
                $socFee = null;
            }
            $this->finish($dispatch, $detail, $creationFee, $socFee);
        } catch (\Throwable $failure) {
            GhnStagingDispatch::query()->whereKey($dispatch->id)->where('state', 'sending')->update([
                'state' => $possiblySent ? 'uncertain' : 'retryable',
                'failure' => $failure instanceof HttpException ? 'ghn_'.$failure->getStatusCode() : 'persistence_failed',
            ]);
            throw $failure instanceof HttpException ? $failure
                : new HttpException(502, 'Chưa xác nhận được vận đơn GHN Staging. Hãy đối chiếu theo mã yêu cầu trước khi thử lại.');
        }

        return $this->view($taskId);
    }

    private function reserve(int $taskId, array $shop): array
    {
        $task = ShippingTask::query()->with(['exportSlip.items', 'warehouse'])->lockForUpdate()->findOrFail($taskId);
        $existing = GhnStagingDispatch::query()->where('shipping_task_id', $taskId)->lockForUpdate()->first();
        if ($existing?->state === 'created') {
            return [$existing, false];
        }
        if ($existing && ((int) $existing->shop_id !== (int) $shop['_id'] || $existing->state === 'released'
            || ($existing->state === 'sending' && $existing->attempted_at?->gt(now()->subMinutes(2))))) {
            throw new HttpException(409, 'Yêu cầu GHN đang xử lý, đã đóng hoặc cấu hình Shop đã thay đổi.');
        }
        $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $taskId)->lockForUpdate()->first();
        if (! $this->eligibility->isCod($case) || ! in_array($task->status, [ShippingTask::STATUS_CREATED, ShippingTask::STATUS_PREPARING], true)) {
            throw new HttpException(422, 'Nhiệm vụ không có hồ sơ COD đủ điều kiện gửi GHN Staging.');
        }
        $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($case->payment_voucher_id);
        if ($existing && $existing->state !== 'retryable') {
            // An earlier request might already exist at GHN, even if approval expired afterward.
            $existing->update(['state' => 'sending', 'attempted_at' => now(), 'failure' => null]);

            return [$existing, true];
        }
        $amount = $this->eligibility->assertCodAmount($case, $voucher);
        if (GhnStagingDispatch::paymentHeld($voucher->id, lock: true) || CustomerPaymentIntent::query()->where('payment_voucher_id', $voucher->id)
            ->where('provider', 'sepay')->where('status', 'pending')->where('expires_at', '>', now())->lockForUpdate()->first(['id'])) {
            throw new HttpException(409, 'Phiếu đang có yêu cầu thu COD hoặc mã thanh toán SePay còn hiệu lực.');
        }
        $request = $voucher->deliveryRequest()->with('address')->lockForUpdate()->first();
        $ids = $task->exportSlip?->items->pluck('vn_package_id') ?? collect();
        $packages = VnPackage::query()->with(['receipt.warehouse', 'cnBatch.vnBatchReceipt.warehouse', 'cnPackage.order'])
            ->whereIn('id', $ids)->lockForUpdate()->get();
        if (! $request || (int) $request->shipping_task_id !== $taskId || $request->status !== DeliveryRequest::STATUS_PROCESSING
            || $request->delivery_method !== DeliveryRequest::METHOD_DELIVERY || strtolower((string) $request->preferred_carrier) !== 'ghn'
            || $packages->isEmpty() || $packages->count() !== VnPackage::query()->where('payment_voucher_id', $voucher->id)->count()
            || $packages->contains(fn (VnPackage $package) => (int) $package->payment_voucher_id !== (int) $voucher->id
                || ! $package->received_at || $package->inspection_status !== VnPackage::STATUS_INSPECTED
                || ! in_array($package->error_resolution_status, [null, 'resolved'], true)
                || ($case->vip_cod_snapshot && (int) $package->cnPackage?->order?->customer_id !== (int) $voucher->customer_id)
                || (int) ($package->receipt?->warehouse?->id ?? $package->cnBatch?->vnBatchReceipt?->warehouse?->id ?? $voucher->vn_warehouse_id) !== (int) $task->vn_warehouse_id)) {
            throw new HttpException(422, 'Phiếu, kho xuất hoặc danh sách kiện COD không còn hợp lệ.');
        }
        $address = $request->address;
        if (! $address || ! GhnStagingEnvironment::addressesMatch($task->warehouse?->address, $shop['address'])
            || (int) $address->district_code <= 0 || trim((string) $address->ward_code) === ''
            || collect([$address->receiver_name, $address->receiver_phone, $address->address_line, $address->ward_name, $address->district_name, $address->province_name])
                ->contains(fn ($value) => trim((string) $value) === '')) {
            throw new HttpException(422, 'Địa chỉ kho không khớp Shop lấy hàng hoặc địa chỉ nhận chưa đủ thông tin GHN.');
        }
        $dimensions = $this->ghn->aggregatePackages($packages);
        if ($dimensions['weight'] > 50000 || max($dimensions['length'], $dimensions['width'], $dimensions['height']) > 200) {
            throw new HttpException(422, 'Khối lượng hoặc kích thước vượt giới hạn tạo vận đơn GHN.');
        }
        $clientCode = $existing?->client_order_code ?? 'VT-STG-'.Str::upper((string) Str::ulid());
        $content = trim((string) $task->staging_cargo_description);
        if ($content === '') {
            throw new HttpException(422, 'Cần mô tả hàng hóa thực tế trước khi gửi GHN.');
        }
        $payload = [
            ...$dimensions, 'client_order_code' => $clientCode, 'cod_amount' => $amount,
            'to_name' => $address->receiver_name, 'to_phone' => $address->receiver_phone,
            'to_address' => $address->address_line, 'to_ward_name' => $address->ward_name,
            'to_district_name' => $address->district_name, 'to_province_name' => $address->province_name,
            'to_district_id' => (int) $address->district_code, 'to_ward_code' => $address->ward_code,
            'content' => mb_substr($content, 0, 2000), 'required_note' => 'KHONGCHOXEMHANG', 'payment_type_id' => 1,
            'insurance_value' => $this->insurance->forPackages($packages),
            'service_type_id' => GhnService::stagingServiceType($dimensions['weight'], $packages->count()),
        ];
        if ($payload['service_type_id'] === 5) {
            $payload['items'] = $packages->map(fn (VnPackage $package) => [
                ...$this->ghn->aggregatePackages(collect([$package])), 'quantity' => 1,
                'name' => mb_substr($content, 0, 512), 'code' => $package->tracking_number_snapshot,
            ])->values()->all();
        }
        if ($existing) {
            $existing->update(['state' => 'sending', 'attempted_at' => now(), 'failure' => null, 'payload' => $payload]);

            return [$existing, false];
        }
        $shipment = $this->shipments->createPending($request, [
            ...$dimensions, 'carrier_code' => 'GHN', 'cod_amount' => $amount,
        ]);
        $dispatch = GhnStagingDispatch::query()->create([
            'shipping_task_id' => $taskId, 'shipment_id' => $shipment->id, 'payment_voucher_id' => $voucher->id,
            'shop_id' => $shop['_id'], 'client_order_code' => $clientCode, 'cod_vnd' => $amount,
            'state' => 'sending', 'attempted_at' => now(), 'payload' => $payload,
        ]);
        $this->audit($dispatch, 'reserved');

        return [$dispatch, false];
    }

    private function finish(GhnStagingDispatch $dispatch, array $detail, ?int $creationFee, ?int $socFee): void
    {
        $code = $this->orderCode($detail);
        $partialReturn = GhnClient::indicatesPartialReturn($detail);
        $this->assertCarrierOrder($dispatch, $detail, $partialReturn);
        DB::transaction(function () use ($dispatch, $code, $creationFee, $socFee, $detail) {
            $locked = GhnStagingDispatch::query()->lockForUpdate()->findOrFail($dispatch->id);
            if ($locked->state === 'created') {
                return;
            }
            $locked->update(['state' => 'created', 'order_code' => $code, 'failure' => null, 'carrier_cod_state' => 'pending']);
            $locked->shipment()->update([
                'carrier_order_id' => $code, 'tracking_number' => $code, 'status' => 'created',
                'shipping_fee' => $socFee ?? $creationFee,
                'raw_response' => json_encode([
                    'environment' => 'staging', 'order_code' => $code, 'cod_amount' => $locked->cod_vnd, 'payment_type_id' => 1,
                    'shipping_task_id' => $locked->shipping_task_id,
                    'create_fee_vnd' => $creationFee, 'soc_fee_vnd' => $socFee,
                    ...$this->carrierWeights($detail),
                ], JSON_THROW_ON_ERROR),
            ]);
            $this->audit($locked, 'created');
        }, 3);
        if ($partialReturn || (! empty($detail['status']) && ! empty($detail['updated_date']))) {
            $this->recordCarrierLookup($dispatch->fresh(), $detail, $partialReturn);
            if (! $partialReturn) {
                $this->applyCarrierCodEvidence($dispatch, $detail);
            }
        }
    }

    public function synchronize(int $taskId): array
    {
        $this->guard();
        $dispatch = GhnStagingDispatch::query()->where('shipping_task_id', $taskId)->where('state', 'created')->firstOrFail();
        $detail = $this->client->stagingOrder($dispatch->order_code);
        $partialReturn = GhnClient::indicatesPartialReturn($detail);
        $this->assertCarrierOrder($dispatch, $detail, $partialReturn);
        $this->recordCarrierLookup($dispatch, $detail, $partialReturn);
        if (! $dispatch->partialReturnPending()) {
            $this->updateCarrierDetails($dispatch, $detail);
            $this->applyCarrierCodEvidence($dispatch, $detail);
        }

        return $this->view($taskId);
    }

    private function recordCarrierLookup(GhnStagingDispatch $dispatch, array $detail, bool $partialReturn): void
    {
        $time = (string) ($detail['updated_date'] ?? '');
        if ($partialReturn && ! $this->evidenceDate($time)) {
            $time = now()->toISOString();
        }
        $this->recordCarrierEvent($dispatch, 'lookup', (string) ($detail['status'] ?? ($partialReturn ? 'partial_return' : '')), $time, $partialReturn);
    }

    private function assertCarrierOrder(GhnStagingDispatch $dispatch, array $detail, bool $partialReturn = false): void
    {
        if (($dispatch->order_code && $this->orderCode($detail) !== $dispatch->order_code)
            || ! GhnClient::matchesStoredClientReference($detail, $dispatch->client_order_code)
            || (int) ($detail['shop_id'] ?? 0) !== (int) $dispatch->shop_id
            || (! $partialReturn && (filter_var($detail['cod_amount'] ?? null, FILTER_VALIDATE_INT) !== $dispatch->cod_vnd
                || filter_var($detail['payment_type_id'] ?? null, FILTER_VALIDATE_INT) !== 1))) {
            throw new HttpException(502, 'Dữ liệu GHN Staging không khớp Shop, mã vận đơn, số tiền COD hoặc bên chịu phí vận chuyển.');
        }
    }

    private function carrierWeights(array $detail): array
    {
        $weights = [];
        foreach (['weight' => 'actual_weight_g', 'calculate_weight' => 'chargeable_weight_g'] as $source => $key) {
            $grams = filter_var($detail[$source] ?? null, FILTER_VALIDATE_INT);
            if ($grams !== false && $grams > 0) {
                $weights[$key] = $grams;
            }
        }

        return $weights;
    }

    private function updateCarrierDetails(GhnStagingDispatch $dispatch, array $detail): void
    {
        $metadata = $this->carrierWeights($detail);
        try {
            $metadata['soc_fee_vnd'] = $this->client->stagingOrderFee($dispatch->order_code);
        } catch (HttpException) {
            // Tracking is still valid when the carrier's separate fee endpoint is unavailable.
        }
        if ($metadata === []) {
            return;
        }
        $occurred = $this->evidenceDate($detail['updated_date'] ?? null);
        DB::transaction(function () use ($dispatch, $metadata, $occurred) {
            $row = GhnStagingDispatch::query()->lockForUpdate()->findOrFail($dispatch->id);
            if ($row->state !== 'created' || ! $occurred || $row->carrier_updated_at?->gt($occurred) || $row->partialReturnPending()) {
                return;
            }
            $shipment = $row->shipment()->lockForUpdate()->firstOrFail();
            $shipment->update([
                'raw_response' => array_replace($shipment->raw_response ?? [], $metadata),
                'shipping_fee' => $metadata['soc_fee_vnd'] ?? $shipment->shipping_fee,
            ]);
        }, 3);
    }

    private function applyCarrierCodEvidence(GhnStagingDispatch $dispatch, array $detail): void
    {
        $collected = $this->evidenceDate($detail['cod_collect_date'] ?? null);
        if (($detail['status'] ?? null) !== 'delivered' || ($detail['is_cod_collected'] ?? false) !== true || ! $collected) {
            return;
        }
        $transferred = $this->evidenceDate($detail['cod_transfer_date'] ?? null);
        if (($detail['is_cod_transferred'] ?? false) !== true || ! $transferred || $transferred->lt($collected)) {
            $transferred = null;
        }
        DB::transaction(function () use ($dispatch, $collected, $transferred) {
            $row = GhnStagingDispatch::query()->lockForUpdate()->findOrFail($dispatch->id);
            if ($row->state !== 'created' || $row->carrier_status !== 'delivered' || $row->partialReturnPending()) {
                return;
            }
            if (Schema::hasColumn('ghn_staging_dispatches', 'cod_collected_at')) {
                $row->cod_collected_at ??= $collected;
                if ($transferred && $transferred->gte($row->cod_collected_at)) {
                    $row->cod_transferred_at ??= $transferred;
                } else {
                    $transferred = null;
                }
                $row->save();
            }
            if ($row->carrier_cod_state === 'transferred') {
                return;
            }
            if ($row->carrier_cod_state !== 'collected') {
                $row->update(['carrier_cod_state' => 'collected']);
                $this->audit($row, 'carrier_cod_collected', ['amount_vnd' => $row->cod_vnd, 'occurred_at' => $collected->toISOString()]);
            }
            if ($transferred) {
                $row->update(['carrier_cod_state' => 'transferred']);
                $this->audit($row, 'carrier_cod_transferred', ['amount_vnd' => $row->cod_vnd, 'occurred_at' => $transferred->toISOString()]);
            }
        }, 3);
    }

    private function evidenceDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        try {
            $date = CarbonImmutable::parse($value)->utc();

            return $date->gt(now()->addMinutes(5)) ? null : $date;
        } catch (\Exception) {
            return null;
        }
    }

    public function acceptWebhook(array $data): void
    {
        $partialReturn = $data['Type'] === 'update_partial_return' || GhnClient::indicatesPartialReturn($data);
        $dispatch = GhnStagingDispatch::query()->where('shop_id', $data['ShopID'])
            ->where('client_order_code', $data['ClientOrderCode'])->first();
        if ($dispatch && in_array($dispatch->state, ['sending', 'uncertain'], true)) {
            throw new HttpException(503, 'Chờ xác minh mã vận đơn trước khi nhận sự kiện.');
        }
        if (! $dispatch || $dispatch->order_code !== $data['OrderCode']
            || ($dispatch->state !== 'created' && ! ($partialReturn && $dispatch->state === 'released'))) {
            return;
        }
        $this->recordCarrierEvent($dispatch, $data['Type'], $data['Status'], $data['Time'], $partialReturn);
        if ($data['Type'] === 'cod' && $dispatch->carrier_cod_state !== 'transferred'
            && ! $dispatch->partialReturnPending()
            && (int) ($data['CODAmount'] ?? 0) === $dispatch->cod_vnd
            && $this->evidenceDate($data['CODTransferDate'] ?? null)) {
            $this->synchronize((int) $dispatch->shipping_task_id);
        }
    }

    private function recordCarrierEvent(GhnStagingDispatch $dispatch, string $type, string $status, string $time, bool $partialReturn): void
    {
        if (! preg_match('/^[a-z_]{2,40}$/D', $status)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $time)) {
            throw new HttpException(422, 'Thiếu thời gian hoặc trạng thái hợp lệ từ GHN Staging.');
        }
        try {
            $occurred = CarbonImmutable::parse($time)->utc();
        } catch (\Exception) {
            throw new HttpException(422, 'Thời gian sự kiện GHN Staging không hợp lệ.');
        }
        if ($occurred->gt(now()->addMinutes(5))) {
            throw new HttpException(422, 'Thời gian sự kiện GHN Staging nằm trong tương lai.');
        }
        DB::transaction(function () use ($dispatch, $type, $status, $occurred, $partialReturn) {
            $task = ShippingTask::query()->with('exportSlip.items')->lockForUpdate()->findOrFail($dispatch->shipping_task_id);
            $locked = GhnStagingDispatch::query()->lockForUpdate()->findOrFail($dispatch->id);
            if ($locked->state !== 'created' && ! ($partialReturn && $locked->state === 'released')) {
                return;
            }
            $key = hash('sha256', implode('|', [$locked->shop_id, $locked->order_code, $type, $occurred->format('Y-m-d\TH:i:s.u\Z')])
                .($partialReturn ? '|partial_return' : ''));
            $mapped = match ($status) {
                'picked', 'storing', 'transporting', 'sorting', 'delivering' => ['in_transit', 'in_transit', 'shipped', 'in_delivery'],
                'delivered' => ['completed', 'delivered', 'delivered', 'delivered'],
                'delivery_fail' => ['delivery_failed', 'delivery_failed', 'delivery_failed', 'delivery_failed'],
                'waiting_to_return', 'return', 'return_transporting', 'return_sorting', 'returning', 'return_fail' => ['returning', 'returning', 'returning', 'returning'],
                'returned' => ['returned', 'returned', 'returned', 'returned'],
                default => null,
            };
            $event = ShipmentTrackingEvent::query()->firstOrCreate(['event_key' => $key], [
                'shipment_id' => $locked->shipment_id, 'carrier_status' => $status,
                'internal_status' => $partialReturn ? GhnStagingDispatch::PARTIAL_RETURN_REVIEW : ($mapped[0] ?? $type),
                'source' => $type === 'lookup' ? 'ghn_staging_lookup' : 'ghn_staging_webhook', 'occurred_at' => $occurred,
            ]);
            if ($partialReturn && $event->wasRecentlyCreated) {
                $this->audit($locked, GhnStagingDispatch::PARTIAL_RETURN_REVIEW, ['tracking_event_id' => $event->id]);
            }
            if (! in_array($type, ['lookup', 'switch_status', 'create'], true)
                || $partialReturn || $locked->partialReturnPending()
                || ($locked->carrier_updated_at && ! $occurred->gt($locked->carrier_updated_at))
                || in_array($locked->carrier_status, ['delivered', 'returned', 'cancel'], true)) {
                return;
            }
            $locked->update(['carrier_status' => $status, 'carrier_updated_at' => $occurred->format('Y-m-d H:i:s.u')]);
            if ($mapped) {
                [$taskStatus, $slipStatus, $requestStatus, $packageStatus] = $mapped;
                $from = $task->status;
                $task->update(['status' => $taskStatus]);
                $locked->shipment()->update(['status' => $slipStatus]);
                $task->exportSlip?->update(['status' => $slipStatus]);
                $task->deliveryRequests()->update(['status' => $requestStatus]);
                VnPackage::query()->whereIn('id', $task->exportSlip?->items->pluck('vn_package_id') ?? [])->update([
                    'delivery_status' => $packageStatus,
                    ...($status === 'returned' ? ['inspection_status' => VnPackage::STATUS_PENDING] : []),
                ]);
                $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id);
                $case->whereNull('handed_over_at')->update(['handed_over_at' => $occurred]);
                if ($status === 'delivered') {
                    PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->update(['delivered_at' => $occurred]);
                    app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($task->exportSlip?->items->pluck('vn_package_id')->all() ?? []);
                } elseif ($status === 'delivery_fail') {
                    PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->update(['failed_at' => $occurred]);
                }
                $action = match ($status) {
                    'delivery_fail' => 'failure',
                    'delivered' => 'delivered',
                    default => $from === 'delivery_failed' && $taskStatus === 'in_transit' ? 'retry' : null,
                };
                if ($action) {
                    $this->auditTask($task, $action, $from, $occurred);
                }
            }
        }, 3);
    }

    public function cancelBeforeHandover(ShippingTask $task, GhnStagingDispatch $dispatch, array $cancellation): void
    {
        $this->guard();
        $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->lockForUpdate()->firstOrFail();
        abort_if($case->handed_over_at || $dispatch->partialReturnPending()
            || in_array($dispatch->carrier_cod_state, ['collected', 'transferred'], true), 409,
            'Vận đơn phải được xử lý qua luồng giao hàng, hoàn kho hoặc đối soát.');
        $detail = $this->client->confirmTaskStagingCancellation($dispatch->order_code, function () use ($dispatch) {
            $detail = $this->client->stagingOrder($dispatch->order_code);
            $partialReturn = GhnClient::indicatesPartialReturn($detail);
            $this->assertCarrierOrder($dispatch, $detail, $partialReturn);
            abort_unless(($detail['is_cod_collected'] ?? null) === false && ($detail['is_cod_transferred'] ?? null) === false,
                409, 'Cần xác minh vận đơn chưa thu hoặc chuyển tiền COD.');

            return $detail;
        });
        $this->releaseConfirmedShipment($dispatch, $detail, $cancellation);
    }

    public function receiveReturned(int $taskId, string $evidence): array
    {
        $this->guard();
        $evidence = trim($evidence);
        if ($evidence === '') {
            throw new HttpException(422, 'Cần bằng chứng đã nhận và kiểm lại các kiện hoàn.');
        }
        $row = GhnStagingDispatch::query()->where('shipping_task_id', $taskId)->whereIn('state', ['created', 'released'])->firstOrFail();
        if ($row->state === 'released') {
            return $this->view($taskId);
        }
        abort_if($row->partialReturnPending(), 409, 'GHN báo hoàn một phần. Cần đối soát từng kiện trước khi giải phóng.');
        $detail = $this->client->stagingOrder($row->order_code);
        if (GhnClient::indicatesPartialReturn($detail)) {
            $this->assertCarrierOrder($row, $detail, partialReturn: true);
            $this->recordCarrierLookup($row, $detail, true);
            throw new HttpException(409, 'GHN báo hoàn một phần. Cần đối soát từng kiện trước khi giải phóng.');
        }
        if ($this->orderCode($detail) !== $row->order_code || ! GhnClient::matchesStoredClientReference($detail, $row->client_order_code)
            || (int) ($detail['shop_id'] ?? 0) !== (int) $row->shop_id || ($detail['status'] ?? null) !== 'returned'
            || ($detail['is_cod_collected'] ?? null) !== false || ($detail['is_cod_transferred'] ?? null) !== false) {
            throw new HttpException(409, 'GHN chưa xác nhận vận đơn đã hoàn mà chưa thu COD. Vận đơn hủy được xử lý qua thao tác hủy nhiệm vụ.');
        }
        $this->releaseConfirmedShipment($row, $detail, ['evidence' => $evidence]);

        return $this->view($taskId);
    }

    private function releaseConfirmedShipment(GhnStagingDispatch $row, array $detail, array $audit): void
    {
        DB::transaction(function () use ($row, $detail, $audit) {
            $task = ShippingTask::query()->with('exportSlip.items')->lockForUpdate()->findOrFail($row->shipping_task_id);
            $locked = GhnStagingDispatch::query()->lockForUpdate()->findOrFail($row->id);
            if ($locked->state === 'released') {
                return;
            }
            abort_if($locked->partialReturnPending(), 409, 'GHN báo hoàn một phần. Cần đối soát từng kiện trước khi giải phóng.');
            if ($locked->state !== 'created' || in_array($locked->carrier_cod_state, ['collected', 'transferred'], true)) {
                throw new HttpException(409, 'Vận đơn đã xử lý hoặc có tiền thu hộ cần đối chiếu.');
            }
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($row->payment_voucher_id);
            $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->lockForUpdate()->firstOrFail();
            $ids = $task->exportSlip?->items->pluck('vn_package_id') ?? collect();
            $packages = VnPackage::query()->whereIn('id', $ids)->lockForUpdate()->get();
            if ($packages->isEmpty() || $task->status === 'completed'
                || ($detail['status'] === 'cancel' && ($case->handed_over_at || ! in_array($task->status, ['created', 'preparing'], true)))
                || $packages->contains(fn ($package) => (int) $package->payment_voucher_id !== (int) $voucher->id
                || $package->delivery_status === 'delivered'
                || ! $package->received_at || ! in_array($package->error_resolution_status, [null, 'resolved'], true))) {
                throw new HttpException(422, 'Có kiện thiếu dữ liệu hoặc ngoại lệ kho chưa xử lý.');
            }
            $paid = $voucher->status === PaymentVoucher::STATUS_PAID;
            $from = $task->status;
            $this->eligibility->archiveExportReservation($task);
            $task->update(['status' => $detail['status'] === 'cancel' ? 'cancelled' : 'returned']);
            $task->exportSlip?->update(['status' => $detail['status'] === 'cancel' ? 'cancelled' : 'returned']);
            $locked->shipment()->update(['status' => $detail['status'] === 'cancel' ? 'cancelled' : 'returned']);
            $task->deliveryRequests()->update(['status' => $paid ? DeliveryRequest::STATUS_READY_TO_SHIP : DeliveryRequest::STATUS_AWAITING_PAYMENT, 'shipping_task_id' => null]);
            VnPackage::query()->whereIn('id', $ids)->update([
                'inspection_status' => VnPackage::STATUS_INSPECTED, 'delivery_status' => $paid ? 'ready_for_delivery' : 'waiting_payment',
            ]);
            if ($detail['status'] === 'cancel') {
                $this->eligibility->detachCancelledDispatch($task, $case);
            } else {
                $case->forceFill(['shipping_task_id' => null, 'handed_over_at' => null, 'returned_at' => now(),
                    ...($case->vip_cod_snapshot ? ['status' => 'requested', 'vip_cod_released_at' => now(), 'approved_vnd' => null,
                        'decision_reason' => 'Đã tiếp nhận hàng hoàn. Cần xét duyệt lại COD.'] : [])])->save();
            }
            $locked->update(['state' => 'released', 'carrier_status' => $detail['status']]);
            $action = $detail['status'] === 'cancel' ? 'cancel' : 'receive_return';
            $this->audit($locked, $action === 'cancel' ? 'cancelled' : 'return_received', $audit + ['package_ids' => $ids->all()]);
            $this->auditTask($task, $action, $from, now(), $audit);
        }, 3);
    }

    public function simulate(int $taskId, string $step, ?int $receivedVnd, ?int $deductionVnd): array
    {
        $this->guard();
        if (config('services.ghn.demo_simulation_enabled') !== true) {
            throw new HttpException(403, 'Chưa bật mô phỏng GHN.');
        }
        DB::transaction(function () use ($taskId, $step, $receivedVnd, $deductionVnd) {
            $row = GhnStagingDispatch::query()->with('shipment')->where('shipping_task_id', $taskId)
                ->where('state', 'created')->lockForUpdate()->firstOrFail();
            if ($row->demo_state === $step) {
                return;
            }
            if (! in_array($step, self::SIMULATION[$row->demo_state] ?? [], true)) {
                throw new HttpException(409, 'Bước mô phỏng không hợp lệ.');
            }
            $settlement = $row->demo_settlement;
            if ($step === 'settled') {
                $fee = (int) $row->shipment->shipping_fee;
                if ($receivedVnd === null || $deductionVnd === null || min($receivedVnd, $deductionVnd) < 0
                    || $receivedVnd + $deductionVnd + $fee !== $row->cod_vnd) {
                    throw new HttpException(422, 'Số tiền đối soát thử nghiệm không khớp COD sau khi trừ cước và phí.');
                }
                $settlement = [
                    'expected_cod_vnd' => $row->cod_vnd, 'collected_cod_vnd' => $row->cod_vnd, 'shipping_fee_vnd' => $fee,
                    'deduction_vnd' => $deductionVnd, 'expected_net_vnd' => $row->cod_vnd - $fee - $deductionVnd,
                    'received_vnd' => $receivedVnd, 'variance_vnd' => 0,
                ];
            }
            $row->update(['demo_state' => $step, 'demo_settlement' => $settlement]);
            ShipmentTrackingEvent::query()->create([
                'shipment_id' => $row->shipment_id, 'internal_status' => $step, 'source' => 'simulated',
                'description' => 'SIMULATED', 'occurred_at' => now(),
            ]);
            $this->audit($row, 'simulated_'.$step);
        }, 3);

        return $this->view($taskId);
    }

    public function view(int $taskId): array
    {
        $enabled = GhnStagingEnvironment::enabled() && Schema::hasTable('ghn_staging_dispatches');
        $row = $enabled ? GhnStagingDispatch::query()->with('shipment')->where('shipping_task_id', $taskId)->first() : null;
        $case = $enabled && Schema::hasTable('payment_collection_authorizations')
            ? PaymentCollectionAuthorization::query()->where('shipping_task_id', $taskId)->first() : null;
        $demo = $enabled && config('services.ghn.demo_simulation_enabled') === true;

        return [
            'enabled' => $enabled && (bool) ($row || $this->eligibility->isCod($case)),
            'state' => $row?->state, 'shop_id' => $row?->shop_id, 'order_code' => $row?->order_code,
            'client_order_code' => $row?->client_order_code, 'carrier_status' => $row?->carrier_status,
            'carrier_cod_state' => $row?->carrier_cod_state,
            'partial_return_pending' => $row?->partialReturnPending() ?? false,
            'reconciliation_state' => $row?->reconciliationState(),
            'cod_vnd' => $row?->cod_vnd ?? $case?->approved_vnd, 'shipping_fee_vnd' => $row?->shipment?->shipping_fee,
            'create_fee_vnd' => $row?->shipment?->raw_response['create_fee_vnd'] ?? null,
            'soc_fee_vnd' => $row?->shipment?->raw_response['soc_fee_vnd'] ?? null,
            'actual_weight_g' => $row?->shipment?->raw_response['actual_weight_g'] ?? $row?->shipment?->weight,
            'chargeable_weight_g' => $row?->shipment?->raw_response['chargeable_weight_g'] ?? null,
            'payment_type_id' => $row?->shipment?->raw_response['payment_type_id'] ?? null,
            'demo_state' => $demo ? $row?->demo_state : null,
            'demo_next' => $demo && $row?->state === 'created' ? (self::SIMULATION[$row->demo_state] ?? []) : [],
            'demo_received_vnd' => $demo ? ($row?->demo_settlement['received_vnd'] ?? null) : null,
            'demo_settlement' => $demo ? $row?->demo_settlement : null,
            'events' => $row ? $row->shipment->trackingEvents()->whereNotNull('source')->latest('occurred_at')->latest('id')->limit(50)
                ->get()->map(fn (ShipmentTrackingEvent $event) => [
                    'id' => $event->id, 'source' => $event->source, 'status' => $event->carrier_status ?? $event->internal_status,
                    'internal_status' => $event->internal_status,
                    'time' => $event->occurred_at?->toIso8601String(),
                ])->all() : [],
        ];
    }

    private function guard(): void
    {
        GhnStagingEnvironment::authorize();
        BusinessWriteGuard::assertEnabled(__METHOD__);
        if (! GhnStagingEnvironment::enabled() || ! Schema::hasTable('ghn_staging_dispatches')) {
            throw new HttpException(403, 'Cần cơ sở dữ liệu kiểm thử được phê duyệt và migration GHN Staging.');
        }
    }

    private function orderCode(array $detail): string
    {
        $code = (string) ($detail['order_code'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{1,50}$/D', $code)) {
            throw new HttpException(502, 'GHN Staging không trả về mã vận đơn hợp lệ.');
        }

        return $code;
    }

    private function audit(GhnStagingDispatch $row, string $action, array $details = []): void
    {
        AuditLog::query()->create([
            'user_id' => Auth::id(), 'action' => 'ghn_staging_'.$action, 'entity_type' => 'GhnStagingDispatch',
            'entity_id' => $row->id, 'after_data' => ['task_id' => $row->shipping_task_id, 'state' => $row->state] + $details,
            'created_at' => now(),
        ]);
    }

    private function auditTask(ShippingTask $task, string $action, string $from, \DateTimeInterface $occurred, array $audit = []): void
    {
        AuditLog::query()->create([
            'user_id' => Auth::id(), 'action' => 'shipping_packages_'.$action, 'entity_type' => 'ShippingTask',
            'entity_id' => $task->id, 'after_data' => ['from' => $from, 'to' => $task->status, 'source' => 'ghn_staging',
                'package_ids' => $task->exportSlip?->items->pluck('vn_package_id')->all() ?? []] + $audit,
            'created_at' => $occurred,
        ]);
    }
}
