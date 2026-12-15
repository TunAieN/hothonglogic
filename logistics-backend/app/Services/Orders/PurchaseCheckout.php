<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\DeliveryRequest;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherPackage;
use App\Models\VnWarehouse;
use App\Services\Customers\CustomerAddressService;
use App\Services\Payments\PaymentCollectionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PurchaseCheckout
{
    /** A customer's checkout preference is not a dispatch instruction. */
    public function isUntouchedSelection(Order $order, DeliveryRequest $request): bool
    {
        $selection = $request->checkout_selection;
        return $request->status === DeliveryRequest::STATUS_DRAFT
            && (int) $request->customer_id === (int) $order->customer_id
            && ! $request->payment_voucher_id && ! $request->shipping_task_id && ! $request->created_by
            && is_array($selection) && (int) ($selection['version'] ?? 0) > 0
            && ! empty($selection['confirmed_at'])
            && (int) ($selection['confirmed_by_account_id'] ?? 0) > 0
            && (int) $selection['confirmed_by_account_id'] === (int) $order->submitted_by_customer_account_id
            && in_array($selection['collection_method'] ?? null, ['prepaid', 'cod', 'pickup'], true)
            && ($request->relationLoaded('shipments') ? $request->shipments->isEmpty() : ! $request->shipments()->withTrashed()->exists());
    }

    /** Caller holds customer/order locks and has already checked all other cancellation sources. */
    public function cancelUntouchedSelections(Order $order, int $accountId, string $reason): void
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        foreach ($order->deliveryRequests()->orderBy('id')->lockForUpdate()->get() as $request) {
            abort_unless($this->isUntouchedSelection($order, $request), 422, 'Phiếu giao nhận đã phát sinh xử lý. Cần CSKH kiểm tra.');
            $before = $request->only(['status', 'checkout_selection']);
            $request->update(['status' => DeliveryRequest::STATUS_CANCELLED]);
            AuditLog::create(['action' => 'customer_cancel_checkout_selection', 'entity_type' => 'DeliveryRequest', 'entity_id' => $request->id,
                'before_data' => $before, 'after_data' => ['status' => $request->status, 'reason' => $reason, 'customer_account_id' => $accountId], 'created_at' => now()]);
        }
    }

    public const ADDRESS_FIELDS = [
        'receiver_name', 'receiver_phone', 'country_code', 'country_name',
        'province_code', 'province_name', 'district_code', 'district_name',
        'ward_code', 'ward_name', 'address_line', 'full_address',
    ];

    public function __construct(
        private readonly CustomerAddressService $addresses,
        private readonly PaymentCollectionService $collection,
    ) {}

    public static function rules(): array
    {
        return [
            'delivery_method' => ['required_with:collection_method', 'in:delivery,pickup_at_warehouse'],
            'collection_method' => ['required_with:delivery_method', 'in:prepaid,cod,pickup'],
            'customer_address_id' => ['required_unless:delivery_method,pickup_at_warehouse', 'nullable', 'integer', 'min:1'],
            'vn_warehouse_id' => ['required_if:delivery_method,pickup_at_warehouse', 'nullable', 'integer', 'min:1'],
            'warehouse_confirmed' => ['accepted_if:delivery_method,pickup_at_warehouse'],
        ];
    }

    public function options(int $customerId): array
    {
        $ready = Schema::hasColumn('delivery_requests', 'checkout_selection') && Schema::hasColumn('vn_warehouses', 'status');
        $cod = $this->collection->checkoutCodAvailability($customerId, $ready);

        return [
            'ready' => $ready,
            'warehouses' => $ready ? $this->warehouses()->orderBy('name')->get(['id', 'name', 'address']) : [],
            'cod_available' => $cod['reason'] === null,
            'cod_unavailable_reason' => $cod['reason'],
            'cod_carrier_ready' => $cod['carrier_ready'],
            'vip_cod' => $cod['vip_cod'],
            'vip_cod_enforced' => $cod['vip_cod_enforced'],
            'vip_cod_reference_rate' => $cod['reason'] === null && $cod['vip_cod'] && Schema::hasTable('exchange_rates')
                ? app(OrderPricingService::class)->getActiveExchangeRate()?->rate : null,
            'pickup_collection_available' => $ready && $this->collection->enabled('pickup') && $this->collection->installed(),
        ];
    }

    public function save(Order $order, ?int $accountId, array $input, ?DeliveryRequest $request = null, ?int $staffId = null): DeliveryRequest
    {
        $explicit = isset($input['delivery_method']);
        $method = $input['delivery_method'] ?? DeliveryRequest::METHOD_DELIVERY;
        $collection = $input['collection_method'] ?? 'prepaid';
        $pickup = $method === DeliveryRequest::METHOD_PICKUP;
        $before = $request?->checkout_selection;
        if ($explicit) {
            abort_unless(Schema::hasColumn('delivery_requests', 'checkout_selection'), 503, 'Checkout đang chờ cập nhật cấu trúc dữ liệu.');
        }
        abort_unless(in_array($collection, $pickup ? ['prepaid', 'pickup'] : ['prepaid', 'cod'], true), 422, 'Phương thức thanh toán không phù hợp với hình thức nhận hàng.');
        if ($collection === 'cod') {
            $cod = $this->collection->checkoutCodAvailability((int) $order->customer_id);
            abort_if($cod['reason'] !== null, 422, $cod['reason']);
        }
        abort_if($collection === 'pickup' && (! $this->collection->enabled('pickup') || ! $this->collection->installed()), 422, 'Thanh toán tại kho chưa khả dụng.');
        $warehouse = $pickup ? $this->warehouses()->lockForUpdate()->find($input['vn_warehouse_id']) : null;
        abort_if($pickup && (! $warehouse || ! in_array($input['warehouse_confirmed'] ?? false, [true, 1, '1', 'yes', 'on', 'true'], true)), 422, 'Chọn kho đang hoạt động và xác nhận đã xem địa chỉ kho.');
        $address = $pickup ? null : $this->addresses->findOwnedForUpdate((int) $order->customer_id, (int) $input['customer_address_id']);
        $request ??= $order->deliveryRequests()->make(['customer_id' => $order->customer_id]);
        $request->fill([
            'delivery_method' => $method, 'delivery_note' => $address?->delivery_note,
            'status' => DeliveryRequest::STATUS_DRAFT,
        ]);
        if ($explicit) {
            $request->checkout_selection = [
                'collection_method' => $collection,
                'warehouse' => $warehouse?->only(['id', 'name', 'address']),
                'confirmed_by_account_id' => $accountId,
                ...($staffId ? ['confirmed_by_user_id' => $staffId, 'confirmation_source' => 'staff'] : []),
                'confirmed_at' => now()->toISOString(),
                'version' => ($before['version'] ?? 0) + 1,
                'eligibility' => $collection === 'cod' ? 'verify_at_voucher' : 'confirmed',
            ];
        }
        $request->save();
        $oldAddress = $request->address()->first();
        if ($address) {
            $snapshot = ['source_customer_address_id' => $address->id, ...$address->only(self::ADDRESS_FIELDS)];
            $request->address()->updateOrCreate([], $snapshot);
        } else {
            $request->address()->delete();
        }
        if ($before) {
            AuditLog::query()->create([
                'user_id' => null, 'action' => 'purchase_checkout_updated', 'entity_type' => 'DeliveryRequest',
                'entity_id' => $request->id, 'created_at' => now(),
                'before_data' => ['selection' => $before, 'address' => $oldAddress?->only(self::ADDRESS_FIELDS)],
                'after_data' => ['selection' => $request->checkout_selection, 'address' => $address?->only(self::ADDRESS_FIELDS)],
            ]);
        }

        return $request;
    }

    public function update(Order $order, int $accountId, array $input): void
    {
        DB::transaction(function () use ($order, $accountId, $input) {
            // Voucher issuance takes the same customer lock before looking up checkout data.
            DB::table('customers')->where('id', $order->customer_id)->lockForUpdate()->first();
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $request = $order->deliveryRequest()->first();
            abort_unless($this->editable($order, $request), 409, 'Đơn đã có phiếu hoặc không còn ở trạng thái có thể chỉnh sửa. Liên hệ hỗ trợ để kiểm tra.');
            abort_unless((int) $input['version'] === (int) $request->checkout_selection['version'], 409, 'Lựa chọn đã thay đổi. Vui lòng tải lại đơn.');
            $this->save($order, $accountId, $input, $request);
        }, 3);
    }

    public function editable(Order $order, ?DeliveryRequest $request): bool
    {
        return $request?->checkout_selection
            && ! in_array($order->status, ['cancelled', 'delivered', 'completed', 'refunded', 'returned'], true)
            && ! PaymentVoucherPackage::query()->where('order_id', $order->id)
                ->whereHas('voucher', fn ($voucher) => $voucher->where('status', '!=', PaymentVoucher::STATUS_CANCELLED))->exists();
    }

    public static function present(?DeliveryRequest $request): ?array
    {
        if (! $request?->checkout_selection) {
            return null;
        }

        return [
            ...$request->checkout_selection,
            'delivery_method' => $request->delivery_method,
            'address' => $request->address?->only(self::ADDRESS_FIELDS),
            'customer_address_id' => $request->address?->source_customer_address_id,
            'delivery_note' => $request->delivery_note,
        ];
    }

    public static function forPackages(Collection $packages): ?array
    {
        $packages->loadMissing('cnPackage.order.deliveryRequest.address');
        $options = $packages->map(fn ($package) => self::present($package->cnPackage?->order?->deliveryRequest));
        $choice = $options->first(fn ($option) => $option !== null);
        if (! $choice) {
            return null;
        }
        $signature = fn (?array $option) => $option ? [
            $option['delivery_method'], $option['collection_method'], $option['warehouse']['id'] ?? null,
            $option['address'], $option['delivery_note'],
        ] : null;
        abort_if($options->contains(fn ($option) => $signature($option) !== $signature($choice)), 422, 'Các kiện có lựa chọn giao nhận hoặc thanh toán khác nhau. Vui lòng tách phiếu.');
        if ($choice['warehouse']) {
            $warehouseId = (int) $choice['warehouse']['id'];
            $current = self::warehouses()->find($warehouseId);
            abort_if($packages->contains(fn ($package) => (int) $package->receipt?->vn_warehouse_id !== $warehouseId)
                || ! $current || $current->address !== $choice['warehouse']['address'],
                422, 'Kho thực tế hoặc địa chỉ kho đã thay đổi. Cần khách xác nhận lại trước khi lập phiếu.');
        }

        return $choice;
    }

    public static function revisions(Collection $packages): array
    {
        return $packages->map(fn ($package) => $package->cnPackage?->order)->filter()
            ->unique('id')->filter(fn ($order) => $order->deliveryRequest?->checkout_version !== null)
            ->map(fn ($order) => $order->id.':'.$order->deliveryRequest->checkout_version)->sort()->values()->all();
    }

    public static function warehouses()
    {
        return VnWarehouse::query()->where('status', 'active')->whereNotNull('address')->whereRaw("TRIM(address) <> ''");
    }
}
