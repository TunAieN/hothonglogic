<?php

namespace App\Services\Shipping;

use App\Models\AuditLog;
use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Models\ShippingTask;
use App\Models\VnPackage;
use App\Support\BusinessWriteGuard;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnTaskStagingLabel
{
    public function __construct(
        private readonly GhnStagingSandbox $sandbox,
        private readonly DispatchEligibilityService $eligibility,
        private readonly GhnService $ghn,
        private readonly Filesystem $files,
        private readonly GhnClient $client,
        private readonly ShippingTaskGhnPreviewService $preview,
        private readonly GhnInsuranceValueService $insurance,
    ) {}

    public static function available(): bool
    {
        return config('services.ghn.staging_task_label_enabled') === true
            && app()->environment(['local', 'testing', 'development'])
            && config('services.ghn.mode') === 'test'
            && config('services.ghn.staging_credentials_confirmed') === true
            && rtrim((string) config('services.ghn.test_base_url'), '/') === GhnClient::STAGING_URL;
    }

    private static function addressFields(DeliveryRequest $request): ?array
    {
        return $request->address?->only([
            'receiver_name', 'receiver_phone', 'province_code', 'province_name', 'district_code',
            'district_name', 'ward_code', 'ward_name', 'address_line', 'full_address',
        ]);
    }

    public function view(ShippingTask $task): array
    {
        $record = $this->taskRecord($task);
        if (! isset($record['order_code'], $record['client_order_code']) && ! isset($record['snapshot'])) {
            unset($record['quoted_fee_vnd'], $record['district_id'], $record['ward_code']);
        }

        return $this->publicFields($record) + ['enabled' => self::available()
            && $task->carrier_code === 'ghn' && $task->delivery_method === 'door_delivery'
            && (isset($record['order_code']) || in_array($task->status, [ShippingTask::STATUS_CREATED, ShippingTask::STATUS_PREPARING], true))];
    }

    public function manage(ShippingTask $task, string $action, bool $confirmed, int $actor, ?int $serviceId = null, ?float $expectedFee = null, bool $companyPaysDifference = false): array
    {
        return DB::transaction(function () use ($task, $action, $confirmed, $actor, $serviceId, $expectedFee, $companyPaysDifference) {
            $task = ShippingTask::query()->lockForUpdate()->findOrFail($task->id);
            if (in_array($action, ['quote', 'create'], true)) {
                abort_unless(in_array($task->status, ['created', 'preparing'], true), 409, 'Nhiệm vụ không còn chờ xuất.');
            }

            return $this->manageLocked($task, $action, $confirmed, $actor, $serviceId, $expectedFee, $companyPaysDifference);
        });
    }

    public function hasCarrierReservation(ShippingTask $task): bool
    {
        $record = $this->taskRecord($task);

        return isset($record['order_code']) || (isset($record['attempted_at']) && ! ($record['rejected'] ?? false));
    }

    public function assertNoCancellationInProgress(ShippingTask $task): void
    {
        $record = $this->taskRecord($task);
        abort_if(isset($record['cancellation_requested_at']) || ($record['carrier_status'] ?? null) === 'cancel',
            409, 'Vận đơn đang chờ đối soát hủy. Kiểm tra lại trước khi bàn giao.');
    }

    public function assertHandoverAllowed(ShippingTask $task): void
    {
        if (! $this->hasCarrierReservation($task)) {
            return;
        }
        $record = $this->taskRecord($task);
        abort_unless(self::available() && ! empty($record['order_code']) && ($record['snapshot'] ?? false)
            && (int) ($record['shop_id'] ?? 0) === (int) config('services.ghn.shop_id'),
            409, 'Đối chiếu đúng vận đơn GHN trước khi xác nhận bàn giao.');
        $detail = $this->withDetail($record, $this->client->stagingOrder($record['order_code']), includeFee: false);
        abort_if($detail['partial_return_pending'] || ! in_array($detail['carrier_status'],
            ['ready_to_pick', 'picking', 'picked', 'storing', 'transporting', 'sorting', 'delivering'], true),
            409, 'Trạng thái GHN không cho phép xác nhận bàn giao. Hãy đồng bộ vận đơn.');
    }

    public function assertReleaseAllowed(ShippingTask $task, bool $physicalReturn, bool $allowCarrierCancellation = true): ?string
    {
        $record = $this->taskRecord($task);
        if (empty($record['order_code'])) {
            abort_if(isset($record['attempted_at']) && ! ($record['rejected'] ?? false), 409, 'Cần đối chiếu lần gửi vận đơn GHN trước khi giải phóng kiện.');

            return null;
        }
        abort_unless(self::available() && ($record['snapshot'] ?? false)
            && (int) $record['shop_id'] === (int) config('services.ghn.shop_id'), 409, 'Cần đối chiếu vận đơn GHN của nhiệm vụ trước khi giải phóng kiện.');
        $code = $record['order_code'];
        $path = $this->path($task);
        $lookup = function () use ($record, $code, $path) {
            $raw = $this->client->stagingOrder($code);
            $detail = $this->withDetail($record, $raw, includeFee: false);
            if ($detail['partial_return_pending']) {
                $this->files->ensureDirectoryExists(dirname($path), 0700);
                $this->save($path, $detail);
                throw new HttpException(409, 'GHN báo hoàn một phần. Cần đối soát từng kiện trước khi giải phóng.');
            }

            return $detail + ['status' => $detail['carrier_status']];
        };
        $detail = $allowCarrierCancellation && ! $physicalReturn
            ? $this->client->confirmTaskStagingCancellation($code, $lookup, function () use ($path, $record) {
                $this->files->ensureDirectoryExists(dirname($path), 0700);
                $this->save($path, $record + ['cancellation_requested_at' => now()->toISOString()]);
            }) : $lookup();
        if (! $detail['partial_return_pending']) {
            abort_unless($detail['carrier_status'] === ($physicalReturn ? 'returned' : 'cancel'), 409,
                'GHN chưa xác nhận vận đơn đã hủy trước bàn giao hoặc đã hoàn hàng.');
        }
        $this->files->ensureDirectoryExists(dirname($path), 0700);
        unset($detail['status']);
        $this->save($path, $detail);

        return $code;
    }

    private function manageLocked(ShippingTask $task, string $action, bool $confirmed, int $actor, ?int $serviceId, ?float $expectedFee, bool $companyPaysDifference): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        abort_unless($this->available(), 403, 'Chưa bật tạo vận đơn GHN Staging cho nhiệm vụ.');
        abort_if(GhnStagingDispatch::query()->where('shipping_task_id', $task->id)->exists(), 409, 'Nhiệm vụ đã có hồ sơ GHN Staging.');

        $path = $this->path($task);
        $this->files->ensureDirectoryExists(dirname($path), 0700);
        $lock = fopen($path.'.lock', 'c');
        abort_if($lock === false, 503, 'Chưa mở được hồ sơ nhãn GHN Staging.');
        try {
            abort_unless(flock($lock, LOCK_EX), 503, 'Chưa khóa được hồ sơ nhãn GHN Staging.');
            $record = $this->taskRecord($task);
            if ($action === 'print') {
                abort_unless(isset($record['order_code']), 409, 'Nhiệm vụ chưa có mã vận đơn GHN.');
                if (isset($record['snapshot'])) {
                    abort_unless($record['shop_id'] === (int) config('services.ghn.shop_id'), 409, 'Mã vận đơn thuộc Shop GHN khác.');
                } else {
                    abort_unless((int) config('services.ghn.shop_id') === (int) config('services.ghn.staging_probe_shop_id'),
                        409, 'Mã vận đơn thuộc Shop GHN cũ.');
                }

                return $this->view($task) + ['print_url' => $this->client->stagingPrintUrl($record['order_code'])];
            }
            if ($action === 'sync') {
                abort_unless(isset($record['order_code']), 409, 'Nhiệm vụ chưa có mã vận đơn Staging.');
                if (isset($record['snapshot'])) {
                    $previous = $record;
                    abort_unless((int) ($record['shop_id'] ?? 0) === (int) config('services.ghn.shop_id'),
                        409, 'Vận đơn thuộc Shop GHN khác.');
                    $raw = $this->client->stagingOrder($record['order_code']);
                    $record = $this->withDetail($record, $raw);
                    $lastTime = $previous['timeline'][0]['time'] ?? null;
                    $time = $raw['updated_date'] ?? null;
                    if ($lastTime && $time && strtotime($time) < strtotime($lastTime)) {
                        return $this->view($task);
                    }
                    if (! $record['partial_return_pending']) {
                        app(ShippingTaskService::class)->applyVerifiedLabelStatus($task, $record['order_code'], $record['carrier_status']);
                    }
                } else {
                    $carrier = $this->sandbox->lookup($record['order_code']);
                    abort_unless($carrier['client_order_code'] === $record['client_order_code']
                        && (int) $carrier['cod_vnd'] === $record['cod_vnd'], 409, 'Dữ liệu GHN không khớp nhãn cũ của nhiệm vụ.');
                    $record = $this->withCarrier($record, $carrier);
                }
            } elseif ($action === 'quote' || $action === 'create') {
                if (isset($record['order_code'])) {
                    return $this->view($task);
                }
                abort_if(isset($record['attempted_at']) && ! isset($record['snapshot']), 409,
                    'Nhiệm vụ từng gửi nhãn GHN bằng luồng cũ. Cần đối chiếu mã cũ trước khi tạo.');
                abort_if($action === 'create' && ! $confirmed, 422, 'Bạn cần xác nhận gửi vận đơn tới GHN Staging.');
                if (isset($record['attempted_at'])) {
                    $remote = $this->findRemote($record['client_order_code']);
                    if ($remote) {
                        $this->save($path, $this->withDetail($record, $remote));

                        return $this->view($task);
                    }
                    abort_unless($record['rejected'] ?? false, 409,
                        'GHN chưa xác nhận kết quả lần gửi trước. Hệ thống chỉ tra cứu yêu cầu cũ để tránh tạo trùng.');
                }
                [$payload, $quote] = $this->payload($task, $serviceId ?? ($record['service_id'] ?? null));
                $previousFee = $expectedFee ?? (($record['snapshot'] ?? false) ? ($record['quoted_fee_vnd'] ?? null) : null);
                $ref = 'VT-STG-TASK-'.strtoupper(substr(hash('sha256', $task->id.'|'.$task->task_code), 0, 24));
                $record = array_replace($record, [
                    'snapshot' => true, 'client_order_code' => $ref, 'shop_id' => (int) config('services.ghn.shop_id'),
                    'mode' => 'staging', 'delivery_request_ids' => $quote['delivery_request_ids'],
                    'quoted_fee_vnd' => (int) $quote['current_fee'], 'service_id' => $quote['service']['service_id'],
                    'fee_difference_vnd' => $quote['fee_difference_vnd'],
                    'cod_vnd' => $payload['cod_amount'], 'district_id' => $payload['to_district_id'], 'ward_code' => $payload['to_ward_code'],
                    'expected_delivery_at' => $quote['estimated_delivery_at'],
                ] + $quote['dimensions']);
                if ($action === 'create') {
                    abort_if($previousFee === null || (int) $previousFee !== $record['quoted_fee_vnd'], 409,
                        'Cần xác nhận báo giá GHN hiện tại trước khi gửi. Mở nhiệm vụ và báo giá lại.');
                    $record['company_pays_ghn_difference'] = $companyPaysDifference;
                    abort_if($record['fee_difference_vnd'] > 0 && ! $companyPaysDifference, 422,
                        'Cần xác nhận doanh nghiệp chịu chênh lệch cước, hoặc điều chỉnh phiếu và duyệt lại trước khi gửi.');
                    $remote = $this->findRemote($ref);
                    if ($remote) {
                        $this->save($path, $this->withDetail($record, $remote));

                        return $this->view($task);
                    }
                    $record['attempted_at'] = now()->toISOString();
                    $record['attempted_by'] = $actor;
                    $record['rejected'] = false;
                    $this->save($path, $record);
                    try {
                        $created = $this->client->createTaskStagingOrder($payload + ['client_order_code' => $ref]);
                    } catch (HttpException $error) {
                        $record['rejected'] = in_array($error->getStatusCode(), [403, 422], true);
                        $this->save($path, $record);
                        throw $error;
                    }
                    $code = (string) ($created['order_code'] ?? '');
                    abort_unless(preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code), 502, 'GHN chưa trả mã vận đơn hợp lệ.');
                    $record['order_code'] = $code;
                    $record['created_at'] = now()->toISOString();
                    $record['create_fee_vnd'] = filter_var($created['total_fee'] ?? null, FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0, 'default' => null],
                    ]);
                    $this->save($path, $record);
                    try {
                        $record = $this->withDetail($record, $this->client->stagingOrder($code));
                    } catch (HttpException $error) {
                        if ($error->getStatusCode() === 409) {
                            $record['pending_order_code'] = $code;
                            unset($record['order_code']);
                            $this->save($path, $record);
                            throw $error;
                        }
                        // Tracking can be synced later if the detail endpoint is unavailable.
                    }
                }
            } else {
                abort(422, 'Thao tác nhãn GHN Staging không hợp lệ.');
            }
            $record['updated_by'] = $actor;
            $record['updated_at'] = now()->toISOString();
            $this->save($path, $record);

            return $this->view($task);
        } finally {
            fclose($lock);
        }
    }

    public static function feeDecision(Collection $packages, float $fee, bool $companyPaysDifference): array
    {
        $difference = self::feeDifference($packages, $fee);
        abort_if($difference > 0 && ! $companyPaysDifference, 422,
            'Cần xác nhận doanh nghiệp chịu chênh lệch cước, hoặc điều chỉnh phiếu và duyệt lại trước khi gửi.');

        return ['ghn_fee_difference_vnd' => $difference, 'company_pays_ghn_difference' => $companyPaysDifference];
    }

    private static function feeDifference(Collection $packages, float $fee): int
    {
        return (int) round($fee - $packages->pluck('paymentVoucher')->filter()->unique('id')->flatMap->items
            ->where('item_type', 'domestic_shipping')->sum('amount'));
    }

    private function payload(ShippingTask $task, ?int $serviceId): array
    {
        $task->refresh()->load('exportSlip.items', 'warehouse');
        abort_unless($task->carrier_code === 'ghn' && $task->delivery_method === 'door_delivery'
            && in_array($task->status, [ShippingTask::STATUS_CREATED, ShippingTask::STATUS_PREPARING], true),
            422, 'Chỉ tạo vận đơn GHN cho nhiệm vụ giao tận nơi chưa bàn giao.');
        $ids = $task->exportSlip?->items->pluck('vn_package_id') ?? collect();
        $packages = VnPackage::query()->with(['receipt.warehouse', 'cnBatch.vnBatchReceipt.warehouse',
            'cnPackage.order.submittedByCustomerAccount', 'paymentVoucher.items', 'paymentVoucher.warehouse', 'paymentVoucher.deliveryRequest.address'])->whereIn('id', $ids)->get();
        abort_if($packages->isEmpty() || $packages->count() !== $ids->count()
            || $packages->contains(fn (VnPackage $package) => ! $package->paymentVoucher
                || (int) $package->cnPackage?->order?->customer_id !== (int) $package->paymentVoucher->customer_id
                || ! $package->received_at || $package->inspection_status !== VnPackage::STATUS_INSPECTED
                || ! in_array($package->error_resolution_status, [null, 'resolved'], true)),
            422, 'Kiện trên nhiệm vụ không còn đủ điều kiện.');
        $vouchers = $packages->pluck('paymentVoucher')->unique('id')->values();
        $requests = $vouchers->pluck('deliveryRequest');
        abort_if($requests->contains(fn ($request) => ! $request?->address
            || (int) $request->shipping_task_id !== (int) $task->id
            || $request->status !== DeliveryRequest::STATUS_PROCESSING
            || $request->delivery_method !== DeliveryRequest::METHOD_DELIVERY
            || strtolower((string) $request->preferred_carrier) !== 'ghn'), 422, 'Thiếu snapshot giao tận nơi bằng GHN đã chốt cho nhiệm vụ.');
        abort_if($vouchers->pluck('customer_id')->unique()->count() !== 1 || $requests->contains(
            fn (DeliveryRequest $request) => self::addressFields($request) !== self::addressFields($requests->first())
                || $request->delivery_note !== $requests->first()->delivery_note),
            422, 'Các kiện có khách hàng, địa chỉ hoặc ghi chú giao hàng khác nhau.');
        $blocker = GhnStagingRecipientPolicy::blockingReason($packages);
        abort_if($blocker !== null, 403, $blocker ?? '');
        abort_if($requests->contains(fn (DeliveryRequest $request) => $request->shipments()->exists()), 409,
            'Yêu cầu đã có vận đơn nghiệp vụ. Cần đối chiếu trước khi tạo thêm mã GHN.');

        $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->first();
        $voucher = $vouchers->first();
        $amount = 0;
        if ($this->eligibility->isCod($case)) {
            abort_unless($vouchers->count() === 1 && (int) $case->payment_voucher_id === (int) $voucher->id
                && VnPackage::query()->where('payment_voucher_id', $voucher->id)->count() === $packages->count(),
                422, 'Cần đủ kiện của đúng một phiếu COD trước khi gửi GHN.');
            $amount = $this->eligibility->assertCodAmount($case, $voucher, requireCarrier: false, lock: false);
        } else {
            abort_if($vouchers->contains(fn (PaymentVoucher $voucher) => $voucher->status !== PaymentVoucher::STATUS_PAID
                || (float) $voucher->remaining_amount > 0), 422, 'Phiếu chưa tất toán hoặc chưa được duyệt COD.');
        }
        abort_unless($amount === (int) $task->cod_amount && $amount <= $this->sandbox->codLimit(taskLabel: true),
            422, 'Số COD không khớp nhiệm vụ hoặc vượt hạn mức GHN Staging.');

        return $this->preparePayload($packages, $amount, (int) $task->vn_warehouse_id, $serviceId, (string) $task->staging_cargo_description);
    }

    public function preparePayload(Collection $packages, int $amount, int $warehouseId, ?int $serviceId, string $content): array
    {
        $blocker = GhnStagingRecipientPolicy::blockingReason($packages);
        abort_if($blocker !== null, 403, $blocker ?? '');
        $requests = $packages->pluck('paymentVoucher.deliveryRequest')->unique('id')->values();
        abort_if($requests->contains(fn (DeliveryRequest $request) => $request->shipments()->exists()
            || self::addressFields($request) !== self::addressFields($requests->first())
            || $request->delivery_note !== $requests->first()->delivery_note), 422,
            'Các kiện khác địa chỉ, ghi chú giao hàng hoặc đã có vận đơn.');
        abort_if($amount > $this->sandbox->codLimit(taskLabel: true), 422, 'COD vượt trần GHN Staging.');
        $warehouse = $this->preview->resolveWarehouse($packages);
        abort_unless((int) $warehouse->id === $warehouseId, 422, 'Kho của kiện không khớp kho xuất.');
        $sender = $this->preview->verifyPickup($warehouse);
        $address = $requests->first()->address;
        abort_unless(trim((string) $address->receiver_name) !== '' && trim((string) $address->address_line) !== ''
            && preg_match('/^(?:0|\+84)[35789][0-9]{8}$/D', trim((string) $address->receiver_phone)),
            422, 'Snapshot thiếu tên, địa chỉ chi tiết hoặc số điện thoại Việt Nam hợp lệ.');
        abort_unless((int) $address->province_code > 0 && (int) $address->district_code > 0 && trim((string) $address->ward_code) !== '',
            422, 'Snapshot chưa có đủ mã tỉnh, quận và phường theo cấu trúc địa chỉ GHN đang dùng.');
        $destination = $this->ghn->validateDestination((int) $address->province_code, (int) $address->district_code, (string) $address->ward_code);
        $dimensions = $this->ghn->aggregatePackages($packages);
        abort_if($dimensions['weight'] > 50000 || max($dimensions['length'], $dimensions['width'], $dimensions['height']) > 200,
            422, 'Khối lượng hoặc kích thước vượt giới hạn GHN.');
        $content = trim($content);
        $insurance = $this->insurance->forPackages($packages);
        $quote = $this->ghn->preview([
            'to_district_id' => (int) $address->district_code, 'to_ward_code' => (string) $address->ward_code,
            'service_id' => $serviceId, 'insurance_value' => $insurance, 'cod_value' => $amount,
        ], $packages);
        $quote['delivery_request_ids'] = $requests->pluck('id')->all();
        $quote['fee_difference_vnd'] = self::feeDifference($packages, (float) $quote['current_fee']);
        $payload = $dimensions + $sender + [
            'is_new_to_address' => false,
            'to_name' => $address->receiver_name, 'to_phone' => trim((string) $address->receiver_phone),
            'to_address' => $address->full_address ?: $address->address_line,
            'to_province_name' => $destination['province']['name'], 'to_district_name' => $destination['district']['name'],
            'to_ward_name' => $destination['ward']['name'], 'to_district_id' => (int) $address->district_code,
            'to_ward_code' => (string) $address->ward_code,
            'service_type_id' => $quote['service']['service_type_id'],
            'cod_amount' => $amount, 'payment_type_id' => 1, 'insurance_value' => $insurance,
            'content' => $content !== '' ? $content : 'Kiện hàng',
            'required_note' => 'KHONGCHOXEMHANG',
            'note' => (string) $requests->first()->delivery_note,
        ];
        if ($payload['service_type_id'] === 5) {
            $payload['items'] = $packages->map(fn (VnPackage $package) => $this->ghn->aggregatePackages(collect([$package]))
                + ['quantity' => 1, 'name' => $payload['content']])->all();
        }

        return [$payload, $quote];
    }

    public function findRemote(string $ref): ?array
    {
        try {
            return $this->client->stagingOrder($ref, byClientCode: true);
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 404) {
                throw $error;
            }

            return null;
        }
    }

    public function withDetail(array $record, array $detail, bool $includeFee = true): array
    {
        $code = (string) ($detail['order_code'] ?? '');
        abort_unless(preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code) && $code === ($record['order_code'] ?? $code)
            && $code === ($record['pending_order_code'] ?? $code)
            && (int) ($detail['shop_id'] ?? 0) === $record['shop_id']
            && GhnClient::matchesStoredClientReference($detail, $record['client_order_code'])
            && (int) ($detail['cod_amount'] ?? -1) === $record['cod_vnd']
            && (int) ($detail['payment_type_id'] ?? 0) === 1, 409, 'Kết quả GHN không khớp mã tham chiếu, Shop, COD hoặc bên chịu cước.');

        $timeline = $record['timeline'] ?? [];
        $event = ['status' => (string) ($detail['status'] ?? ''), 'time' => $detail['updated_date'] ?? null];
        if ($event['status'] !== '' && ! in_array($event, $timeline, true)) {
            array_unshift($timeline, $event);
        }
        if ($includeFee) {
            try {
                $record['soc_fee_vnd'] = $this->client->stagingOrderFee($code);
            } catch (HttpException) {
                // SOC is independent of the create response fee and may arrive later.
            }
        }

        return array_replace($record, [
            'order_code' => $code, 'carrier_status' => $detail['status'] ?? null,
            'partial_return_pending' => ($record['partial_return_pending'] ?? false) || GhnClient::indicatesPartialReturn($detail),
            'created_at' => $detail['created_date'] ?? ($record['created_at'] ?? null),
            'expected_delivery_at' => $detail['leadtime'] ?? ($record['expected_delivery_at'] ?? null),
            'chargeable_weight_g' => isset($detail['calculate_weight']) ? (int) $detail['calculate_weight'] : null,
            'timeline' => array_slice($timeline, 0, 50),
        ]);
    }

    private function withCarrier(array $record, array $carrier): array
    {
        return array_replace($record, array_intersect_key($carrier, array_flip([
            'order_code', 'client_order_code', 'carrier_status', 'created_at', 'expected_delivery_at',
            'create_fee_vnd', 'soc_fee_vnd', 'timeline',
        ])));
    }

    public function publicFields(array $record): array
    {
        return array_intersect_key($record, array_flip([
            'order_code', 'carrier_status', 'created_at', 'expected_delivery_at', 'quoted_fee_vnd', 'cod_vnd',
            'create_fee_vnd', 'soc_fee_vnd', 'fee_difference_vnd', 'district_id', 'ward_code', 'weight', 'length', 'width', 'height', 'timeline', 'chargeable_weight_g',
        ])) + ['timeline' => [], 'attempted' => isset($record['attempted_at'])];
    }

    private function path(ShippingTask $task): string
    {
        return storage_path('app/private/ghn-task-labels/'.hash('sha256', $task->id.'|'.$task->task_code).'.json');
    }

    private function taskRecord(ShippingTask $task): array
    {
        return $this->read($this->path($task)) ?: (AuditLog::query()
            ->where('entity_type', 'ShippingTask')->where('entity_id', $task->id)
            ->where('action', 'create_shipping_task')->first()?->after_data['ghn_label'] ?? []);
    }

    private function read(string $path): array
    {
        return $this->files->exists($path) ? json_decode($this->files->get($path), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private function save(string $path, array $record): void
    {
        $this->files->replace($path, json_encode($record, JSON_THROW_ON_ERROR), 0600);
    }
}
