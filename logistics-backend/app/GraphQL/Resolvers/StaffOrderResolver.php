<?php

namespace App\GraphQL\Resolvers;

use App\Models\{AuditLog, Customer, Order, User};
use App\Services\Orders\{PurchaseCheckout, CrossBorderShipping};
use App\Services\Customers\CustomerAddressService;
use App\Services\Auth\PermissionService;
use Illuminate\Support\Facades\{Auth, DB, Validator};
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;

/** Staff intake adapter. Checkout, pricing and downstream snapshots stay shared. */
class StaffOrderResolver
{
    private function actor(): int
    {
        app(PermissionService::class)->authorize(Auth::user(), 'orders.create');
        return (int) Auth::id();
    }

    private function decode(string $json): array
    {
        abort_if(strlen($json) > 2000000, 422, 'Bản nháp vượt dung lượng cho phép.');
        $data = json_decode($json, true);
        abort_unless(is_array($data), 422, 'Bản nháp không hợp lệ.');
        return $data;
    }

    public function options($_, array $args): string
    {
        $this->actor();
        $customer = Customer::with('vipTier')->findOrFail($args['customer_id']);
        abort_unless($customer->status === 'active', 422, 'Khách hàng không còn hoạt động.');
        $request = new Request(['items' => $this->decode($args['items_json'])]);
        $quote = app(\App\Http\Controllers\PurchaseFeeController::class)->publicQuote($request);
        $shipping = app(CrossBorderShipping::class);
        return json_encode([
            'customer' => $customer->only(['id','code','name','phone']) + ['vip_name' => $customer->vipTier?->name],
            'addresses' => app(CustomerAddressService::class)->list($customer->id),
            ...app(PurchaseCheckout::class)->options($customer->id),
            'cross_border_enabled' => $shipping->enabled(), 'services' => $shipping->customerOptions(),
            'quote' => $quote,
            'value_added_services' => \Illuminate\Support\Facades\Schema::hasColumn('fee_rate_cards', 'quantity_rules') ? \App\Services\Orders\ValueAddedCatalogue::published() : [],
        ], JSON_THROW_ON_ERROR);
    }

    private function code(string $draft): string { return 'STAFF-'.strtoupper(substr(hash('sha256', $draft), 0, 24)); }

    public function receipt($_, array $args): string
    {
        $actor = $this->actor();
        $order = Order::where('order_code', $this->code($args['draft_id']))->first();
        if (!$order) return json_encode(['used' => false]);
        abort_unless((int)$order->created_by === $actor, 403, 'Đơn tạm thuộc nhân viên khác.');
        $receipt = AuditLog::where('entity_type', 'Order')->where('entity_id', $order->id)->where('action', 'staff_order_created')->firstOrFail();
        return json_encode(['used' => true, 'order_id' => (string)$order->id, 'order_code' => $order->order_code, ...$receipt->after_data], JSON_THROW_ON_ERROR);
    }

    public function create($_, array $args): string
    {
        try {
            return $this->performCreate($args);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new \App\Exceptions\StaffOrderException('Thông tin tạo đơn chưa hợp lệ. Kiểm tra các trường được báo lỗi.', 422, 'STAFF_ORDER_INVALID_INPUT', validation: $e->errors());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            throw new \App\Exceptions\StaffOrderException('Khách hàng hoặc nhân viên được chọn không còn khả dụng. Vui lòng chọn lại.', 422, 'STAFF_ORDER_SELECTION_CHANGED');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if (in_array($e->getStatusCode(), [401,403,409,422], true)) {
                throw new \App\Exceptions\StaffOrderException($e->getMessage(), $e->getStatusCode(), $e->getStatusCode() === 409 ? 'STAFF_ORDER_CONFLICT' : 'STAFF_ORDER_REJECTED');
            }
            return $this->internalFailure($e, $args);
        } catch (\Throwable $e) {
            return $this->internalFailure($e, $args);
        }
    }

    private function internalFailure(\Throwable $exception, array $args): never
    {
        $reference = 'STAFF-'.strtoupper(bin2hex(random_bytes(6)));
        $input = json_decode($args['input_json'] ?? '', true);
        $draft = is_array($input) && is_string($input['draft_id'] ?? null) && preg_match('/^[a-zA-Z0-9-]{10,100}$/D', $input['draft_id']) ? $input['draft_id'] : null;
        // Keep the complete exception in the private server log, never the request,
        // headers, token, arbitrary payload or SQL/trace in the GraphQL response.
        \Illuminate\Support\Facades\Log::error('staff_order.create_failed', ['reference'=>$reference, 'draft_id'=>$draft, 'actor_id'=>Auth::id(), 'exception'=>$exception]);
        throw new \App\Exceptions\StaffOrderException('Chưa thể tạo đơn do lỗi hệ thống. Bản nháp và giỏ hàng được giữ nguyên. Mã hỗ trợ: '.$reference, 500, 'STAFF_ORDER_INTERNAL', $reference);
    }

    private function performCreate(array $args): string
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        $actor = $this->actor();
        $input = $this->decode($args['input_json']);
        Validator::make($input, [
            'draft_id'=>'required|string|min:10|max:100|regex:/^[a-zA-Z0-9-]+$/',
            'cart_id'=>'nullable|uuid', 'customer_id'=>'required|integer|min:1',
            'account_manager_id'=>'nullable|integer|min:1', 'note'=>'nullable|string|max:2000',
            ...PurchaseCheckout::rules(), 'delivery_method'=>'required|in:delivery,pickup_at_warehouse',
            'collection_method'=>'required|in:prepaid,cod,pickup',
            'cross_border_service_id'=>'nullable|integer|min:1', 'cross_border_route_id'=>'nullable|integer|min:1',
            ...\App\Services\Fees\ValueAddedService::inputRules(),
            'items'=>'required|array|min:1|max:500', 'items.*.product_name'=>'required|string|max:500',
            'items.*.product_link'=>'required|url:http,https', 'items.*.product_image'=>'nullable|url:http,https',
            'items.*.price_cny'=>'required|numeric|gt:0|max:99999999.99', 'items.*.quantity'=>'required|integer|min:1|max:100000',
            'items.*.note'=>'nullable|string|max:2000', 'items.*.editor_json'=>'nullable|string|max:1000000',
            'items.*.source_item_id'=>'nullable|string|max:100',
        ], [
            'required'=>'Vui lòng nhập :attribute.', 'required_with'=>'Vui lòng chọn :attribute.',
            'required_unless'=>'Vui lòng chọn :attribute.', 'required_if'=>'Vui lòng chọn :attribute.',
            'accepted_if'=>'Vui lòng xác nhận đã xem địa chỉ kho nhận.', 'in'=>':attribute không hợp lệ.',
            'integer'=>':attribute phải là số nguyên hợp lệ.', 'numeric'=>':attribute phải là số hợp lệ.',
            'min'=>':attribute chưa đạt giới hạn tối thiểu (:min).', 'max'=>':attribute vượt giới hạn cho phép (:max).',
            'gt'=>':attribute phải lớn hơn :value.', 'uuid'=>'Mã giỏ hàng không hợp lệ.',
            'regex'=>'Mã đơn tạm không hợp lệ.', 'url'=>':attribute phải là link HTTP/HTTPS hợp lệ.',
            'string'=>':attribute phải là văn bản.', 'array'=>':attribute không đúng cấu trúc.',
        ], [
            'draft_id'=>'mã đơn tạm', 'customer_id'=>'khách hàng', 'account_manager_id'=>'nhân viên phụ trách',
            'delivery_method'=>'phương thức nhận hàng', 'collection_method'=>'phương thức thanh toán',
            'customer_address_id'=>'địa chỉ nhận hàng', 'vn_warehouse_id'=>'kho nhận',
            'cross_border_service_id'=>'dịch vụ vận chuyển', 'cross_border_route_id'=>'tuyến vận chuyển',
            'items'=>'danh sách sản phẩm', 'items.*.product_name'=>'tên sản phẩm',
            'items.*.product_link'=>'link sản phẩm', 'items.*.product_image'=>'link ảnh sản phẩm',
            'items.*.price_cny'=>'đơn giá xác nhận', 'items.*.quantity'=>'số lượng sản phẩm',
            'items.*.editor_json'=>'dữ liệu nguồn sản phẩm', 'items.*.source_item_id'=>'mã dòng giỏ hàng',
            'note'=>'ghi chú đơn hàng', 'items.*.note'=>'ghi chú sản phẩm',
        ])->validate();
        $canonical = function ($value) use (&$canonical) { if (!is_array($value)) return $value; if (!array_is_list($value)) ksort($value); return array_map($canonical, $value); };
        $hash = hash('sha256', json_encode($canonical($input), JSON_THROW_ON_ERROR));
        $code = $this->code($input['draft_id']);
        $replay = function (Order $order) use ($actor, $hash, $input) {
            $receipt = json_decode($this->receipt(null, ['draft_id'=>$input['draft_id']]), true);
            abort_unless((int)$order->created_by === $actor && hash_equals($receipt['request_hash'], $hash), 409, 'Đơn tạm đã tạo đơn với nội dung khác. Mở đơn đã tạo, không gửi lại.');
            return json_encode($receipt + ['replayed'=>true], JSON_THROW_ON_ERROR);
        };
        if ($order = Order::where('order_code', $code)->first()) return $replay($order);
        try {
            return DB::transaction(function () use ($actor, $input, $code, $hash, $replay) {
                User::whereKey($actor)->lockForUpdate()->firstOrFail();
                if ($existing = Order::where('order_code', $code)->first()) return $replay($existing);
                $customer = Customer::whereKey($input['customer_id'])->lockForUpdate()->firstOrFail();
                abort_unless($customer->status === 'active', 422, 'Khách hàng không còn hoạt động.');
                if (!empty($input['account_manager_id'])) abort_unless(User::whereKey($input['account_manager_id'])->where('status','active')->exists(), 422, 'Nhân viên phụ trách không hoạt động.');
                $resolver = app(OrderResolver::class);
                $rows = [];
                foreach ($input['items'] as $item) {
                    $editor = json_decode($item['editor_json'] ?? '{}', true);
                    parse_str((string)parse_url($item['product_link'], PHP_URL_QUERY), $parameters);
                    $urlSku = $parameters['skuId'] ?? $parameters['eSkuId'] ?? $parameters['sku_id'] ?? null;
                    if ($urlSku !== null) abort_unless(is_array($editor) && (string)($editor['sku_id'] ?? '') === (string)$urlSku, 422, 'SKU trên link không khớp phân loại đã chọn.');
                    $resolver->validateSourceSelection($item, $input['items']);
                    $rows[] = \Illuminate\Support\Arr::only($item, ['product_name','product_link','product_image','price_cny','quantity','note','seller','shop_id','shop_name','size','color','editor_json']);
                }
                // Use the same decimal arithmetic and fee quote as Customer checkout.
                app(\App\Http\Controllers\PurchaseFeeController::class)->publicQuote(new Request(['items'=>$rows]));
                $order = $resolver->create(null, [
                    'input' => ['customer_id' => $customer->id, 'note' => $input['note'] ?? null, 'items' => $rows],
                    'services_at_creation' => $input['services'] ?? [],
                ]);
                $order->update(['order_code'=>$code,'account_manager_id'=>$input['account_manager_id'] ?? null]);
                app(PurchaseCheckout::class)->save($order, null, $input, null, $actor);
                app(CrossBorderShipping::class)->requestSelection($order, null, $input, $actor);
                $manifest = [];
                foreach ($input['items'] as $item) {
                    if (empty($item['source_item_id'])) continue;
                    $editor = json_decode($item['editor_json'] ?? '{}', true);
                    $manifest[] = ['source_item_id'=>$item['source_item_id'], 'product_link'=>$item['product_link'], 'sku_id'=>$editor['sku_id'] ?? null, 'quantity'=>$item['quantity']];
                }
                $receipt = ['draft_id'=>$input['draft_id'],'cart_id'=>$input['cart_id'] ?? null,'actor_id'=>(string)$actor,'request_hash'=>$hash,'items'=>$manifest];
                AuditLog::create(['user_id'=>$actor,'action'=>'staff_order_created','entity_type'=>'Order','entity_id'=>$order->id,'created_at'=>now(),'after_data'=>$receipt]);
                return json_encode(['used'=>true,'order_id'=>(string)$order->id,'order_code'=>$code,...$receipt,'replayed'=>false], JSON_THROW_ON_ERROR);
            }, 3);
        } catch (QueryException $e) {
            if ((string)$e->getCode() !== '23000' || !($order=Order::where('order_code',$code)->first())) throw $e;
            return $replay($order);
        }
    }
}
