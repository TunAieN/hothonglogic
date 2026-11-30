<?php

namespace App\Services\Shipping;

use App\Models\DeliveryAddress;
use App\Models\DeliveryRequest;
use App\Models\PaymentVoucher;
use App\Models\VnPackage;
use App\Models\VnWarehouse;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ShippingTaskGhnPreviewService
{
    public function __construct(
        private readonly GhnService $ghn,
        private readonly GhnInsuranceValueService $insuranceValueService,
        private readonly DispatchEligibilityService $dispatchEligibility,
        private readonly GhnClient $client,
    ) {}

    public function preview(array $input): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $input['order_ids'] ?? []))));
        if ($orderIds === []) {
            throw new HttpException(422, 'Vui lòng chọn ít nhất một đơn hàng.');
        }

        $packages = $this->eligiblePackages($orderIds);
        $coveredOrderIds = $packages->map(fn (VnPackage $package) => (int) $package->cnPackage?->order_id)->unique()->values()->all();
        if (count($coveredOrderIds) !== count($orderIds)) {
            throw new HttpException(422, 'Một hoặc nhiều đơn hàng không còn đủ điều kiện xuất hàng.');
        }

        $warehouse = $this->resolveWarehouse($packages);
        $allocation = $this->dispatchEligibility->allocation($packages, lock: false);
        [$request, $address] = $this->resolveDeliveryAddress($packages, $allocation !== null);
        $stagingLabels = GhnTaskStagingLabel::available();
        if ($stagingLabels) {
            $this->verifyPickup($warehouse);
            $this->ghn->validateDestination((int) $address->province_code, (int) $address->district_code, (string) $address->ward_code);
        } elseif ($this->dispatchEligibility->isCod($allocation) && GhnStagingEnvironment::enabled()) {
            $shop = $this->client->verifyStagingShop();
            abort_unless(GhnStagingEnvironment::addressesMatch($warehouse->address, $shop['address']), 422,
                'Địa chỉ kho xuất không khớp điểm lấy hàng của Shop GHN Staging.');
        }
        $vouchers = $packages->pluck('paymentVoucher')->filter()->unique('id')->values();
        $collectedFee = (float) $vouchers
            ->flatMap->items
            ->where('item_type', 'domestic_shipping')
            ->sum('amount');
        $settledValue = (float) $vouchers
            ->filter(fn (PaymentVoucher $voucher) => $voucher->status === PaymentVoucher::STATUS_PAID && (float) $voucher->remaining_amount <= 0)
            ->sum('subtotal');
        $insuranceValue = $this->insuranceValueService->forPackages($packages);

        $ghn = $this->ghn->preview([
            'to_district_id' => (int) $address->district_code,
            'to_ward_code' => (string) $address->ward_code,
            'service_id' => isset($input['service_id']) ? (int) $input['service_id'] : null,
            'insurance_value' => $insuranceValue,
            'check_only' => (bool) ($input['check_only'] ?? false),
            'cod_value' => $this->dispatchEligibility->isCod($allocation) ? (int) $allocation->approved_vnd : 0,
        ], $packages);
        $difference = round((float) $ghn['current_fee'] - $collectedFee, 0);
        $blockingReasons = [];
        if (! $stagingLabels) {
            $blockingReasons[] = 'Chưa bật tạo vận đơn GHN Staging cho nhiệm vụ.';
        } else {
            $packages->loadMissing('cnPackage.order.submittedByCustomerAccount');
            $blocker = GhnStagingRecipientPolicy::blockingReason($packages);
            if ($blocker !== null) {
                $blockingReasons[] = $blocker;
            }
        }
        if ($allocation && ! $this->dispatchEligibility->isCod($allocation)) {
            $blockingReasons[] = 'Phiếu công nợ trả sau chưa đủ điều kiện gửi bằng luồng vận đơn GHN này.';
        }
        if ($this->dispatchEligibility->isCod($allocation) && (int) $allocation->approved_vnd > app(GhnStagingSandbox::class)->codLimit(taskLabel: true)) {
            $blockingReasons[] = 'COD đã duyệt vượt hạn mức gửi của GHN Staging.';
        }

        return [
            'mode' => $ghn['mode'],
            'validation_status' => 'valid',
            'can_create_ghn_order' => $blockingReasons === [],
            'ghn_blocking_reasons' => $blockingReasons,
            'carrier_code' => 'ghn',
            'carrier_name' => 'Giao Hàng Nhanh (GHN)',
            'services' => $ghn['services'],
            'service_id' => $ghn['service']['service_id'],
            'service_type_id' => $ghn['service']['service_type_id'],
            'service_name' => $ghn['service']['service_name'],
            'warehouse' => [
                'id' => (string) $warehouse->id,
                'name' => $warehouse->name,
                'address' => $warehouse->address,
            ],
            'delivery_request_id' => (string) $request->id,
            'address' => $this->addressRow($address),
            'package_count' => $packages->count(),
            'total_weight' => round((float) $packages->sum('actual_weight'), 3),
            'length' => (float) $ghn['dimensions']['length'],
            'width' => (float) $ghn['dimensions']['width'],
            'height' => (float) $ghn['dimensions']['height'],
            'settled_value' => $settledValue,
            'collected_fee' => $collectedFee,
            'current_fee' => (float) $ghn['current_fee'],
            'fee_difference' => $difference,
            'fee_status' => $difference > 0 ? 'increased' : ($difference < 0 ? 'decreased' : 'matched'),
            'cod_amount' => $this->dispatchEligibility->isCod($allocation) ? (float) $allocation->approved_vnd : 0.0,
            'estimated_delivery_at' => $ghn['estimated_delivery_at'] === null ? null : Carbon::parse($ghn['estimated_delivery_at']),
        ];
    }

    public function context(array $orderIds): array
    {
        $eligible = $orderIds === [] ? collect() : $this->eligiblePackages($orderIds);
        $covered = $eligible->pluck('cnPackage.order_id')->unique()->all();
        $missing = array_diff($orderIds, $covered);
        $packages = $missing === [] ? $eligible : $eligible->concat($this->packageQuery($missing)
            ->whereNotNull('received_at')->whereDoesntHave('exportItem')->get());
        $warehouse = null;
        $warehouseError = null;
        if ($packages->isNotEmpty()) {
            try {
                $warehouse = $this->resolveWarehouse($packages);
            } catch (HttpException $error) {
                $warehouseError = $error->getMessage();
            }
        }
        $payments = $packages->pluck('paymentVoucher')->filter()->unique('id')->values()
            ->map(function (PaymentVoucher $voucher) {
                $request = $voucher->deliveryRequest;
                $case = $voucher->relationLoaded('collectionAuthorization') ? $voucher->collectionAuthorization : null;
                $cod = $this->dispatchEligibility->isCod($case) || $request?->checkout_method === 'cod';
                $remaining = (float) $voucher->remaining_amount;
                $settled = $voucher->status === PaymentVoucher::STATUS_PAID && $remaining <= 0;
                $status = $settled ? 'prepaid_complete' : ($cod ? 'cod_pending' : 'unverified');
                $approved = $settled ? 0 : null;
                $reason = null;
                if (! $settled && $cod && $case?->status === 'approved') {
                    try {
                        $approved = $this->dispatchEligibility->assertCodAmount($case, $voucher, requireCarrier: false, lock: false);
                        $status = 'cod_approved';
                    } catch (HttpException $error) {
                        $status = 'invalid';
                        $reason = $error->getMessage();
                    }
                } elseif ($cod && ! $settled) {
                    $reason = $case?->decision_reason ?: 'Phiếu chưa có phê duyệt COD hợp lệ.';
                } elseif (! $settled && $case?->method === 'postpaid' && $case->status === 'approved') {
                    $status = 'postpaid_approved';
                    $approved = 0;
                }

                return [
                    'voucher_code' => $voucher->voucher_code, 'voucher_status' => $voucher->status,
                    'method' => $cod ? 'cod' : ($case?->method ?? ($settled ? 'prepaid' : null)),
                    'status' => $status, 'remaining_vnd' => $remaining, 'approved_cod_vnd' => $approved,
                    'paid_vnd' => (float) $voucher->paid_amount,
                    'held_cod_vnd' => $status === 'cod_approved' ? $approved : null,
                    'reason' => $reason, 'delivery_method' => $request?->delivery_method,
                    'address' => $request?->address ? $this->addressRow($request->address) : null,
                    'domestic_fee_vnd' => (float) $voucher->items->where('item_type', 'domestic_shipping')->sum('amount'),
                ];
            })->all();

        return [
            'warehouse' => $warehouse, 'warehouse_error' => $warehouseError,
            'shop_id' => config('services.ghn.mode') === 'test' ? config('services.ghn.shop_id') : null,
            'payments' => $payments,
            'packages' => $packages->map(fn (VnPackage $package) => [
                'id' => $package->id, 'tracking_number' => $package->tracking_number_snapshot,
                'weight' => (float) $package->actual_weight, 'length' => (float) $package->actual_length,
                'width' => (float) $package->actual_width, 'height' => (float) $package->actual_height,
            ])->all(),
            'package_count' => $packages->count(),
            'total_weight' => (float) $packages->sum('actual_weight'),
        ];
    }

    private function addressRow(DeliveryAddress $address): array
    {
        return [
            'receiver_name' => (string) $address->receiver_name, 'receiver_phone' => (string) $address->receiver_phone,
            'district_code' => (string) $address->district_code, 'ward_code' => (string) $address->ward_code,
            'address_line' => (string) $address->address_line,
        ] + $address->only(['province_code', 'province_name', 'district_name', 'ward_name', 'full_address']);
    }

    public function eligiblePackages(array $orderIds): Collection
    {
        $query = $this->packageQuery($orderIds);
        $this->dispatchEligibility->constrain($query, settledVoucherRequired: true, allowLegacyWithoutVoucher: false);

        return $query->get();
    }

    private function packageQuery(array $orderIds): Builder
    {
        return VnPackage::query()
            ->with([
                'cnPackage.order',
                'receipt.warehouse',
                'cnBatch.vnBatchReceipt.warehouse',
                'paymentVoucher.warehouse',
                'paymentVoucher.items',
                'paymentVoucher.deliveryRequest.address',
            ])
            ->when(Schema::hasTable('payment_collection_authorizations'), fn (Builder $query) => $query->with('paymentVoucher.collectionAuthorization'))
            ->whereHas('cnPackage', fn (Builder $query) => $query->whereIn('order_id', $orderIds));
    }

    public function resolveWarehouse(Collection $packages): VnWarehouse
    {
        $warehouses = $packages->map(fn (VnPackage $package) => $package->receipt?->warehouse
            ?? ($package->vn_batch_receipt_id ? null : $package->cnBatch?->vnBatchReceipt?->warehouse));
        if ($warehouses->isEmpty() || $warehouses->contains(null)) {
            $missing = $packages->filter(fn ($package, $key) => $warehouses[$key] === null)
                ->map(fn (VnPackage $package) => ($package->tracking_number_snapshot ?: '#'.$package->id)
                    .($package->vn_batch_receipt_id ? ' (phiếu nhập VN #'.$package->vn_batch_receipt_id.')' : ''))->take(4)->implode(', ');
            throw new HttpException(422, 'Chưa xác định kho xuất từ phiếu nhập Việt Nam'.($missing ? ' của kiện '.$missing : '').'.');
        }
        $warehouses = $warehouses->unique('id');
        if ($warehouses->count() > 1) {
            throw new HttpException(422, 'Các kiện thuộc nhiều kho Việt Nam khác nhau. Vui lòng tạo nhiệm vụ riêng cho từng kho.');
        }

        return $warehouses->first();
    }

    public function verifyPickup(VnWarehouse $warehouse): array
    {
        $pickup = app(GhnStagingWarehousePickup::class)->verify($warehouse, $this->client->verifyStagingShop());
        $catalogue = $this->ghn->validateDestination((int) $pickup['province_id'], (int) $pickup['district_id'], (string) $pickup['ward_code']);

        return [
            'is_new_from_address' => false,
            'from_address' => $warehouse->address,
            'from_phone' => (string) $pickup['phone'],
            'from_province_name' => $catalogue['province']['name'],
            'from_district_name' => $catalogue['district']['name'],
            'from_ward_name' => $catalogue['ward']['name'],
        ];
    }

    private function resolveDeliveryAddress(Collection $packages, bool $postpaid): array
    {
        $requests = $packages
            ->map(fn (VnPackage $package) => $package->paymentVoucher?->deliveryRequest)
            ->filter()
            ->unique('id')
            ->values();
        if ($requests->isEmpty() || $requests->count() !== $packages->pluck('payment_voucher_id')->filter()->unique()->count()) {
            throw new HttpException(422, 'Không tìm thấy yêu cầu giao hàng đã xác nhận của phiếu thanh toán.');
        }
        $expectedStatus = $postpaid ? DeliveryRequest::STATUS_AWAITING_PAYMENT : DeliveryRequest::STATUS_READY_TO_SHIP;
        abort_if($requests->contains('delivery_method', DeliveryRequest::METHOD_PICKUP), 422,
            'Khách nhận tại kho Việt Nam. Phiếu này không cần vận đơn GHN.');
        if ($requests->contains(fn (DeliveryRequest $request) => $request->status !== $expectedStatus
            || $request->delivery_method !== DeliveryRequest::METHOD_DELIVERY || ! $request->address)) {
            throw new HttpException(422, 'Đơn hàng không có snapshot địa chỉ giao tận nơi hợp lệ.');
        }

        $fingerprints = $requests->map(fn (DeliveryRequest $request) => implode('|', [
            $request->address->receiver_name,
            $request->address->receiver_phone,
            $request->address->district_code,
            $request->address->ward_code,
            $request->address->address_line,
        ]))->unique();
        if ($fingerprints->count() > 1) {
            throw new HttpException(422, 'Các đơn hàng có địa chỉ giao khác nhau. Vui lòng tạo nhiệm vụ riêng cho từng địa chỉ.');
        }

        $request = $requests->first();
        $address = $request->address;
        if (collect(['receiver_name', 'receiver_phone', 'district_code', 'ward_code', 'address_line'])
            ->contains(fn (string $field) => trim((string) $address->{$field}) === '')
            || (int) $address->district_code <= 0) {
            throw new HttpException(422, 'Địa chỉ giao hàng chưa có mã GHN hợp lệ.');
        }

        return [$request, $address, $requests];
    }
}
