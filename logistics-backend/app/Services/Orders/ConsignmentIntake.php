<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Services\Fees\ValueAddedService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class ConsignmentIntake
{
    public function create(int $customerId, ?int $accountId, array $input, ?int $staffId = null, bool $pilot = false, array $images = []): Order
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make([...$input, 'images' => $images], [
            'idempotency_key' => 'required|uuid', 'cn_warehouse_id' => 'required|integer|min:1',
            'cross_border_service_id' => 'required|integer|min:1', 'cross_border_route_id' => 'required|integer|min:1',
            'terms_version' => 'required|string|max:80', 'accept_terms' => 'required|accepted',
            'consent_evidence' => 'required|string|max:2000', 'note' => 'nullable|string|max:2000',
            'storage_fee_consent_hash' => 'sometimes|required|string|size:64',
            'reuse_archived_tracking' => 'sometimes|boolean',
            'customer_address_id' => 'sometimes|required|integer|min:1',
            'items' => 'required|array|list|min:1|max:100', 'items.*.product_name' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
            'items.*.product_link' => 'nullable|url:http,https|max:4000', 'items.*.product_image' => 'nullable|url:http,https|max:4000',
            'items.*.seller' => 'nullable|string|max:255', 'items.*.size' => 'nullable|string|max:255', 'items.*.color' => 'nullable|string|max:255',
            'items.*.category' => 'nullable|string|max:100', 'items.*.sku' => 'nullable|string|max:100',
            'items.*.trackings' => 'required|array|list|min:1|max:100',
            'items.*.trackings.*.code' => 'required|string|max:100|regex:/^[^\s\p{C}]+$/u',
            'items.*.trackings.*.quantity' => 'required|integer|min:1|max:100000',
            'images' => 'array|max:100', 'images.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=6000,max_height=6000',
            'items.*.unit_cny' => ConsignmentDeclaredMoney::CNY_RULE,
            'items.*.unit_vnd' => ConsignmentDeclaredMoney::VND_RULE,
            ...ValueAddedService::inputRules(),
        ], [
            'items.*.trackings.required' => 'Nhập mã vận đơn nội địa Trung Quốc cho sản phẩm.',
            'items.*.trackings.*.code.required' => 'Nhập mã vận đơn nội địa Trung Quốc.',
            'items.*.trackings.*.code.regex' => 'Mã vận đơn không được chứa khoảng trắng hoặc ký tự điều khiển.',
        ])->validate();
        unset($data['images']);
        $allocation = [];
        foreach ($data['items'] as $position => &$row) {
            $seen = [];
            $sum = 0;
            foreach ($row['trackings'] as &$entry) {
                $entry['code'] = strtoupper($entry['code']);
                if (isset($seen[$entry['code']])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(["items.$position.trackings" => 'Mã vận đơn bị trùng trong cùng sản phẩm.']);
                }
                $seen[$entry['code']] = true;
                $sum += (int) $entry['quantity'];
                $allocation[$entry['code']][$position] = (int) $entry['quantity'];
            }
            unset($entry);
            if ($sum !== (int) $row['quantity']) {
                throw \Illuminate\Validation\ValidationException::withMessages(["items.$position.trackings" => 'Tổng số lượng phân bổ vận đơn phải khớp số lượng sản phẩm.']);
            }
        }
        unset($row);
        if (count($allocation) > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Mỗi đơn hỗ trợ tối đa 100 mã vận đơn.']);
        }
        $imageHashes = [];
        $bytes = 0;
        foreach ($images as $position => $image) {
            if (! isset($data['items'][$position]) || filled($data['items'][$position]['product_image'] ?? null)) {
                throw \Illuminate\Validation\ValidationException::withMessages(["images.$position" => 'Mỗi sản phẩm chỉ có một ảnh chính.']);
            }
            $bytes += $image->getSize();
            $imageHashes[$position] = hash_file('sha256', $image->getPathname());
        }
        if ($bytes > 6 * 1024 * 1024) {
            throw \Illuminate\Validation\ValidationException::withMessages(['images' => 'Tổng dung lượng ảnh mỗi đơn tối đa 6 MB.']);
        }
        ksort($imageHashes);
        abort_unless($accountId || $staffId, 403, 'Thiếu người đăng ký.');
        if ($pilot) {
            abort_unless(! $staffId && $accountId && $customerId === config('consignment.pilot.customer_id')
                && ConsignmentPilot::customer(CustomerAccount::find($accountId)), 403);
        }
        if ($staffId) {
            ConsignmentAccess::staff($staffId, 'orders.create');
        }
        $hash = hash('sha256', json_encode([$data, $imageHashes], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $stored = [];
        try {
            return DB::transaction(function () use ($data, $customerId, $accountId, $staffId, $hash, $pilot, $images, $allocation, &$stored) {
                $customer = Customer::lockForUpdate()->findOrFail($customerId);
                abort_unless($customer->status === 'active', 422, 'Khách hàng không hoạt động.');
                if ($accountId) {
                    abort_unless(DB::table('customer_accounts')->where('id', $accountId)->where('customer_id', $customerId)->exists(), 403);
                }
                $prior = OrderConsignmentDetail::where('idempotency_key', $data['idempotency_key'])->first();
                if ($prior) {
                    $order = Order::findOrFail($prior->order_id);
                    abort_unless((int) $order->customer_id === $customerId && $prior->request_hash === $hash
                        && (int) $prior->accepted_by_account_id === (int) $accountId && (int) $prior->created_by === (int) $staffId, 409, 'Mã yêu cầu đã được dùng với nội dung hoặc người đăng ký khác.');

                    return $order;
                }
                $deliveryAddress = null;
                if (isset($data['customer_address_id'])) {
                    $destination = app(\App\Services\Customers\CustomerAddressService::class)
                        ->findOwnedForUpdate($customerId, (int) $data['customer_address_id']);
                    $deliveryAddress = ['source_customer_address_id' => $destination->id, ...$destination->only(PurchaseCheckout::ADDRESS_FIELDS)];
                    $required = ['receiver_name', 'receiver_phone', 'province_code', 'province_name', 'district_code', 'district_name', 'ward_code', 'ward_name', 'address_line', 'full_address'];
                    abort_unless($destination->country_code === 'VN' && collect($required)->every(fn ($field) => filled($deliveryAddress[$field] ?? null))
                        && preg_match('/^\+?[0-9][0-9.-]{7,19}$/', $destination->receiver_phone), 422, 'Địa chỉ nhận hàng tại Việt Nam chưa đầy đủ hoặc không hợp lệ.');
                }
                $storage = app(ConsignmentStorage::class);
                $storagePolicies = $pilot ? [] : $storage->policySnapshot();
                $storageHash = $storage->consentHash($storagePolicies);
                $agreedStorage = $data['storage_fee_consent_hash'] ?? null;
                abort_if($agreedStorage !== null && ($storageHash === null || ! hash_equals($storageHash, $agreedStorage)),
                    409, 'Chính sách phí lưu kho đã đổi. Tải lại và xác nhận phiên bản hiện hành.');
                if ($agreedStorage === null) {
                    foreach ($storagePolicies as &$policy) $policy['fee_policy'] = null;
                    unset($policy);
                }
                $warehouse = CnWarehouse::where('status', 'active')->when(! $pilot, fn ($q) => $q->where('consignment_enabled', true))
                    ->lockForUpdate()->findOrFail($data['cn_warehouse_id']);
                $offering = app(CrossBorderShipping::class)->offerings()->with('route')->where('service_id', $data['cross_border_service_id'])
                    ->where('route_id', $data['cross_border_route_id'])->whereHas('route', fn ($q) => $q->where('cn_warehouse_id', $warehouse->id))->first();
                abort_unless($offering, 422, 'Tuyến/phương thức không phù hợp kho ký gửi.');
                $configuredAddress = ConsignmentWarehouseAddress::configured($warehouse);
                $localDemo = ConsignmentWarehouseAddress::isLocalDemo($configuredAddress);
                abort_if($localDemo && ((! $pilot && ! ConsignmentWarehouseAddress::localDemoStandardIntake())
                    || ! $warehouse->consignment_enabled), 422,
                    'Kho minh họa không khả dụng cho phiên khai báo này.');
                if ($pilot) {
                    ConsignmentPilot::assertChoice((int) $warehouse->id, (int) $offering->route_id, (int) $offering->service_id, (int) $offering->route->vn_warehouse_id);
                    abort_unless(collect(app(CrossBorderShipping::class)->customerOptions())->contains(fn ($option) =>
                        (int) $option['route_id'] === (int) $offering->route_id && (int) $option['id'] === (int) $offering->service_id),
                        422, 'Phương thức thử chưa có bảng cước hợp lệ.');
                    $address = ['finance_hold' => true, 'finance_hold_reason' => ConsignmentPilot::HOLD_REASON,
                        'instructions' => ConsignmentPilot::MESSAGE];
                } else {
                    $address = $configuredAddress;
                    abort_unless(filled($customer->code) && filled($address['recipient'] ?? null)
                        && filled($address['phone'] ?? null) && filled($address['address_zh'] ?? null), 422, 'Kho chưa có địa chỉ tiếp nhận đầy đủ.');
                    $address['recipient'] = 'VT-'.$customer->code;
                }
                $order = Order::create(['order_code' => 'KG-'.Str::upper((string) Str::ulid()), 'customer_id' => $customerId,
                    'creation_source' => $accountId ? Order::SOURCE_CUSTOMER_PORTAL : Order::SOURCE_ADMIN_PORTAL,
                    'submitted_by_customer_account_id' => $accountId, 'submitted_at' => now(), 'created_by' => $staffId,
                    'status' => 'waiting_cn_warehouse', 'note' => $data['note'] ?? null]);
                $order->forceFill(['service_order_kind' => 'consignment', 'purchase_fee_eligible' => false, 'financial_policy_version' => 2])->save();
                $itemIds = [];
                foreach ($data['items'] as $position => $row) {
                    // Main requires a price on each item. Declared value is stored separately.
                    $item = $order->items()->create(collect($row)->only(['product_name', 'quantity', 'product_link', 'product_image', 'seller', 'size', 'color'])->all()
                        + ['price_cny' => 0, 'subtotal_cny' => 0, 'unit_price_vnd' => 0, 'subtotal_vnd' => 0]);
                    $itemIds[$position] = $item->id;
                    $attributes = collect($row)->only(['category', 'sku'])->filter(fn ($value) => filled($value))->all();
                    $attributes['declared_unit_vnd'] = ConsignmentDeclaredMoney::multiply((string) $row['unit_vnd'], 1);
                    if (isset($images[$position])) {
                        $path = $images[$position]->store('consignment-product-images', 'local');
                        abort_unless($path, 503, 'Chưa thể lưu ảnh sản phẩm. Vui lòng thử lại.');
                        $stored[] = $path;
                        $attributes['image_path'] = $path;
                    }
                    DB::table('consignment_item_declarations')->insert(['order_id' => $order->id, 'order_item_id' => $item->id,
                        'declared_value' => ConsignmentDeclaredMoney::multiply((string) $row['unit_cny'], (int) $row['quantity']), 'declared_currency' => 'CNY',
                        'attributes' => $attributes ? json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
                        'created_at' => now(), 'updated_at' => now()]);
                }
                OrderConsignmentDetail::create(['order_id' => $order->id, 'cn_warehouse_id' => $warehouse->id,
                    'vn_warehouse_id' => $offering->route->vn_warehouse_id, 'route_id' => $offering->route_id, 'transport_service_id' => $offering->service_id,
                    'customer_code' => $customer->code, 'warehouse_snapshot' => array_replace($address, [
                        'payment_policy' => 'settlement_only_v1',
                        'storage_policies' => $storagePolicies, 'storage_fee_consent_hash' => $agreedStorage,
                        ...($deliveryAddress ? ['vn_delivery_address' => $deliveryAddress] : []),
                    ]), 'terms_version' => $data['terms_version'],
                    'accepted_at' => now(), 'accepted_by_account_id' => $accountId, 'created_by' => $staffId, 'consent_evidence' => $data['consent_evidence'],
                    'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash]);
                $trackings = [];
                foreach ($allocation as $code => $positions) {
                    $items = [];
                    foreach ($positions as $position => $quantity) {
                        $items[] = ['order_item_id' => $itemIds[$position], 'quantity' => $quantity];
                    }
                    $trackings[] = ['tracking_number' => (string) $code, 'items' => $items];
                }
                app(ConsignmentTracking::class)->register($order, $trackings, $accountId, $staffId, false,
                    reuseArchived: $pilot && ! empty($data['reuse_archived_tracking']));
                app(CrossBorderShipping::class)->requestSelection($order, $accountId, $data, $staffId);
                app(ValueAddedService::class)->enroll($order, $data, $accountId, $staffId);
                AuditLog::create(['user_id' => $staffId, 'action' => 'consignment_created', 'entity_type' => 'Order', 'entity_id' => $order->id,
                    'after_data' => ['customer_account_id' => $accountId, 'request_hash' => $hash, 'terms_version' => $data['terms_version'],
                        'status' => $order->status, 'finance_hold' => $pilot], 'created_at' => now()]);
                if (! $pilot) {
                    app(ConsignmentNotifications::class)->send($order, 'created', 'Đã tạo đơn ký gửi '.$order->order_code, 'Đơn khai báo đã được tiếp nhận. Ghi mã khách hàng khi gửi hàng về kho Trung Quốc.');
                }

                return $order->fresh('items');
            }, $images ? 1 : 3);
        } catch (\Throwable $error) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            throw $error;
        }
    }
}
