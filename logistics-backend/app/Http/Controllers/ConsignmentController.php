<?php

namespace App\Http\Controllers;

use App\Models\CnPackageMeasurement;
use App\Models\CnWarehouse;
use App\Models\CrossBorderRoute;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\OrderServiceRequest;
use App\Services\Fees\ValueAddedService;
use App\Services\Orders\ConsignmentIntake;
use App\Services\Orders\ConsignmentDeclarationItems;
use App\Services\Orders\ConsignmentPilot;
use App\Services\Orders\ConsignmentReadiness;
use App\Services\Orders\ConsignmentWarehouseAddress;
use App\Services\Orders\CrossBorderShipping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

class ConsignmentController extends Controller
{
    public function __construct(private ValueAddedService $vas) {}

    public function options(Request $request): array
    {
        $pilot = $this->available($request);
        $customer = $request->user('customer')->customer;
        if ($pilot) {
            $warehouse = CnWarehouse::where('status', 'active')->findOrFail(config('consignment.pilot.cn_warehouse_id'));
            $shipping = array_values(array_filter(app(CrossBorderShipping::class)->customerOptions(), static fn ($option) =>
                (int) $option['route_id'] === config('consignment.pilot.route_id')
                && (int) $option['vn_warehouse_id'] === config('consignment.pilot.vn_warehouse_id')
                && in_array((int) $option['id'], config('consignment.pilot.service_ids'), true)));
            $rates = \App\Services\Orders\ValueAddedCatalogue::enrollmentOffers(\App\Services\Orders\ValueAddedCatalogue::published(approvedOnly: true));
            abort_unless($shipping, 503, 'Kho hoặc tuyến vận chuyển đã thay đổi.');

            $entry = ConsignmentWarehouseAddress::directoryEntry($warehouse, (string) $customer->code, true);

            return [
                'finance_hold' => true,
                'warehouses' => $entry['can_declare'] ? [$entry] : [],
                'warehouse_directory' => [$entry],
                'services' => $rates, 'storage_policies' => [], 'storage_fee_consent_hash' => null,
                'shipping_options' => array_map(fn ($option) => $option + ['cn_warehouse_id' => $warehouse->id], $shipping),
                'notice' => 'Kho có thể tiếp nhận và xử lý hàng. Đơn cần được kiểm tra trước khi gom lô.',
            ];
        }
        $directory = CnWarehouse::where(fn ($q) => $q->where('consignment_enabled', true)
            ->orWhereNotNull('consignment_address'))->orderBy('name')->get()
            ->reject(fn ($warehouse) => ConsignmentWarehouseAddress::isLocalDemo(ConsignmentWarehouseAddress::configured($warehouse))
                && ! ConsignmentWarehouseAddress::localDemoStandardIntake())
            ->map(fn ($warehouse) => ConsignmentWarehouseAddress::directoryEntry($warehouse, (string) $customer->code))
            ->values();
        $warehouses = $directory->where('can_declare', true)->values()->all();
        $shipping = app(CrossBorderShipping::class)->customerOptions();
        $routes = CrossBorderRoute::whereIn('id', array_column($shipping, 'route_id'))->pluck('cn_warehouse_id', 'id');

        $storage = app(\App\Services\Orders\ConsignmentStorage::class);
        $policies = $storage->policySnapshot();
        return ['warehouses' => $warehouses, 'warehouse_directory' => $directory->all(), 'services' => \App\Services\Orders\ValueAddedCatalogue::enrollmentOffers(\App\Services\Orders\ValueAddedCatalogue::published(approvedOnly: true)), 'storage_policies' => $policies,
            'storage_fee_consent_hash' => $storage->consentHash($policies),
            'shipping_options' => array_map(fn ($o) => $o + ['cn_warehouse_id' => $routes[$o['route_id']] ?? null], $shipping),
            'notice' => 'Quý khách thanh toán phí vận chuyển và dịch vụ khi hàng về kho Việt Nam.'];
    }

    public function index(Request $request): array
    {
        $data = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|string|max:40', 'page' => 'nullable|integer|min:1']);
        $base = Order::where('customer_id', $request->user('customer')->customer_id)->where('service_order_kind', 'consignment')
            ->when(! ConsignmentPilot::customer($request->user('customer')), fn ($q) => $q->where('order_code', 'not like', ConsignmentPilot::PREFIX.'%'));
        $counts = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $page = $base->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['search'] ?? null, function ($q, $search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';
                $q->where(fn ($filter) => $filter->where('order_code', 'like', $like)
                    ->orWhereHas('items', fn ($items) => $items->where('product_name', 'like', $like))
                    ->orWhereHas('orderTrackings', fn ($trackings) => $trackings->where('tracking_number', 'like', $like)));
            })->latest('id')->paginate(10);
        $states = app(ConsignmentReadiness::class)->inspectPage($page->getCollection());
        $transport = app(\App\Services\Customer\CustomerCustomsJourney::class)
            ->forOrders($page->getCollection(), (int) $request->user('customer')->customer_id);

        return $page->through(fn (Order $order) => $order->only(['id', 'order_code', 'status', 'created_at']) + [
            'progress' => $this->publicProgress($states[$order->id]['assembly'] ?? []),
            'transport' => $transport[$order->id] ?? null,
        ])->toArray() + ['stats' => ['total' => $counts->sum(), 'receiving' => (int) $counts->get('waiting_cn_warehouse', 0),
            'processing' => $counts->only(['receiving', 'shipped', 'arrived_vn', 'delivering'])->sum(),
            'completed' => $counts->only(['completed', 'delivered'])->sum()]];
    }

    public function estimate(Request $request): array
    {
        $pilot = $this->available($request);
        return app(\App\Services\Orders\ConsignmentEstimate::class)->calculate($request->user('customer')->customer, $request->all(), $pilot);
    }

    public function show(Request $request, int $order): array|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $owned = $this->owned($request, $order);
        $declarations = app(ConsignmentDeclarationItems::class);
        if ($request->has('image_item')) {
            $item = $request->validate(['image_item' => 'required|integer|min:1']);

            return $declarations->image($owned, (int) $item['image_item']);
        }
        $requests = OrderServiceRequest::with('tasks')->where('order_id', $order)->get();
        $record = OrderConsignmentDetail::where('order_id', $order)->firstOrFail();
        $readiness = app(ConsignmentReadiness::class)->inspect($owned);
        $assembly = $readiness['assembly'];
        $declaration = $record->only(['declaration_version', 'cn_warehouse_id', 'vn_warehouse_id', 'route_id', 'transport_service_id', 'customer_code', 'warehouse_snapshot', 'terms_version', 'accepted_at']);
        $declaration['warehouse_snapshot'] = Arr::except($declaration['warehouse_snapshot'] ?? [], ['vn_delivery_address']);
        $readiness['reasons'] = array_map(function ($reason) use ($requests) {
            if (preg_match('/^Dịch vụ #(\d+) chưa hoàn thành cho kiện #(\d+)\.$/u', $reason, $match)) {
                $service = $requests->firstWhere('id', (int) $match[1]);
                $name = $service?->price_snapshot['name'] ?? 'dịch vụ đã đăng ký';
                $task = $service?->tasks->firstWhere('cn_package_id', (int) $match[2]);
                if ($task?->status === 'in_progress' && ! empty($task->calculation_snapshot['warehouse_only_finance_pending'])) {
                    return 'Kiện #'.$match[2].' đã thực hiện '.$name.', chờ xác nhận chi phí.';
                }
                return 'Kiện #'.$match[2].' đang chờ hoàn thành '.$name.'.';
            }
            return $reason;
        }, $readiness['reasons']);

        $customerId = (int) $request->user('customer')->customer_id;
        $owned->loadMissing('items');
        $transport = app(\App\Services\Customer\CustomerCustomsJourney::class)->forOrders(collect([$owned]), $customerId, detailed: true)[$owned->id] ?? null;
        $packageIds = collect($transport['packages'] ?? [])->pluck('package_id');

        return ['order' => $owned->only(['id', 'order_code', 'status', 'note', 'created_at', 'items']),
            'transport' => $transport, 'import_tax' => app(\App\Services\Customer\CustomerImportTax::class)
                ->forOrder($owned, $customerId, $transport['packages'] ?? []),
            'declaration' => $declaration, 'delivery_address' => $record->deliveryAddress(),
            'shipping' => ['cn' => $record->cnWarehouse?->name, 'vn' => DB::table('vn_warehouses')->where('id', $record->vn_warehouse_id)->value('name'),
                'route' => DB::table('cross_border_routes')->where('id', $record->route_id)->value('name'),
                'service' => DB::table('cross_border_services')->where('id', $record->transport_service_id)->value('name')],
            'readiness' => Arr::except($readiness, ['assembly', 'package_ids']),
            'progress' => $this->publicProgress($assembly) + ['trackings' => $assembly['trackings']->map(fn ($row) => Arr::only($row, ['id', 'complete']) + [
                'package_ids' => collect($row['package_ids'])->intersect($packageIds)->values()->all(),
            ]), 'packages' => collect($assembly['packages'])->filter(fn ($row) => $packageIds->contains($row['id']))
                ->map(fn ($row) => Arr::only($row, ['id', 'status', 'intake', 'received_at'])
                    + ['has_final_measurement' => $row['final'] !== null])->values()],
            'freight_preview' => app(\App\Services\Orders\ConsignmentEstimate::class)->forOrder($owned, $assembly),
            'deposit_required' => ! \App\Services\Payments\ConsignmentShippingDeposit::settlementOnly($record),
            'finance_hold' => ConsignmentPilot::financeHeld($owned),
            'fee_consents' => app(\App\Services\Fees\ConsignmentPriceConsent::class)->customerViews($owned),
            'can_edit_trackings' => app(\App\Services\Orders\ConsignmentTracking::class)->editable($owned),
            'storage' => collect(app(\App\Services\Orders\ConsignmentStorage::class)->inspect($owned))
                ->filter(fn ($row) => $packageIds->contains($row['cn_package_id']))->values(),
            'trackings' => $owned->orderTrackings()->with('trackingItems')->get(),
            'declared_items' => $declarations->list($owned),
            'declared_totals' => $declarations->totals($owned),
            'vnd_supplement_allowed' => $declarations->vndSupplementAllowed($owned),
            'shipping_deposit' => $this->depositSummary($owned),
            'settlement_vouchers' => \App\Models\PaymentVoucher::where('customer_id', $owned->customer_id)->where('voucher_type', 'shipping')
                ->whereNull('cancelled_at')->where(fn ($q) => $q->where('order_id', $order)
                    ->orWhereHas('packages', fn ($packages) => $packages->where('order_id', $order)))
                ->latest('id')->get()->map(fn ($voucher) => $voucher->only(['id', 'voucher_code', 'status', 'total_amount', 'paid_amount', 'remaining_amount'])),
            'value_added_options' => \App\Services\Orders\ValueAddedCatalogue::customerOptions($owned),
            'services' => $requests->map(fn ($r) => ['id' => $r->id, 'name' => $r->price_snapshot['name'], 'status' => $r->status, 'scope' => $r->scope,
                'tasks' => $r->tasks->filter(fn ($t) => ! $t->cn_package_id || $packageIds->contains($t->cn_package_id))
                    ->map(fn ($t) => \App\Services\Fees\ValueAddedCustomerView::task($t, $r))->values()]),
            'measurements' => CnPackageMeasurement::whereIn('cn_package_id', $packageIds)->orderBy('id')->get()->map(fn ($m) => $m->only(['id', 'cn_package_id', 'stage', 'weight_kg', 'length_cm', 'width_cm', 'height_cm', 'volume_m3', 'volumetric_kg', 'chargeable_kg', 'measured_at']))];
    }

    private function publicProgress(array $state): array
    {
        return Arr::only($state, ['tracking_total', 'tracking_complete', 'package_total', 'package_complete',
            'declared_quantity', 'verified_quantity', 'status', 'processed', 'incident']);
    }

    public function store(Request $request): JsonResponse
    {
        $pilot = $this->available($request);
        $account = $request->user('customer');
        $input = $request->all();
        if ($request->isMethod('POST') && str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data')) {
            $payload = $request->validate(['declaration' => 'required|json']);
            $input = json_decode($payload['declaration'], true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($input)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['declaration' => 'Khai báo hàng hóa không hợp lệ.']);
            }
        }
        validator($input, ['customer_address_id' => 'required|integer|min:1'], [
            'customer_address_id.required' => 'Chọn địa chỉ nhận hàng tại Việt Nam.',
        ])->validate();
        $files = $request->validate(['images' => 'sometimes|array']);
        $order = app(ConsignmentIntake::class)->create((int) $account->customer_id, (int) $account->id, $input,
            pilot: $pilot, images: $files['images'] ?? []);

        return response()->json(['order' => $order->only(['id', 'order_code', 'status'])]);
    }

    public function requestService(Request $request, int $order): array
    {
        abort_if($this->available($request), 409, ConsignmentPilot::MESSAGE);
        $this->owned($request, $order, false);
        $service = $this->vas->request($order, $request->all(), (int) $request->user('customer')->id, null);

        return $service->only(['id', 'status', 'price_snapshot', 'scope', 'item_ids']);
    }

    public function trackings(Request $request, int $order): array
    {
        $this->available($request);
        return app(\App\Services\Orders\ConsignmentTracking::class)->replace($this->owned($request, $order), $request->all(), (int) $request->user('customer')->id, null);
    }

    public function amend(Request $request, int $order): array
    {
        abort_if($this->available($request), 409, ConsignmentPilot::MESSAGE);
        $owned = $this->owned($request, $order);
        $account = (int) $request->user('customer')->id;
        if (array_key_exists('vnd_supplement', $request->all())) {
            return app(\App\Services\Orders\ConsignmentDeclarationItems::class)->supplementVnd($owned, $account, $request->all());
        }
        $row = app(\App\Services\Orders\ConsignmentAmendment::class)->amend($owned, $request->all(), $account, null);
        return ['order' => $row->only(['id', 'order_code', 'items'])];
    }

    public function cancelService(Request $request, int $service): array
    {
        abort_if($this->available($request), 409, ConsignmentPilot::MESSAGE);
        $row = OrderServiceRequest::findOrFail($service);
        $this->owned($request, (int) $row->order_id, false);
        $data = $request->validate(['reason' => 'required|string|min:5|max:2000']);
        $this->vas->cancel($service, (int) $request->user('customer')->id, null, $data['reason']);
        return ['status' => 'cancelled'];
    }

    private function owned(Request $request, int $id, bool $consignment = true): Order
    {
        return Order::where('customer_id', $request->user('customer')->customer_id)
            ->when(! ConsignmentPilot::customer($request->user('customer')), fn ($q) => $q->where('order_code', 'not like', ConsignmentPilot::PREFIX.'%'))
            ->when($consignment, fn ($q) => $q->where('service_order_kind', 'consignment'))->findOrFail($id);
    }

    private function depositSummary(Order $order): ?array
    {
        $detail = OrderConsignmentDetail::where('order_id', $order->id)->first();
        if ($detail && \App\Services\Payments\ConsignmentShippingDeposit::hasZeroPolicy($detail)) return $detail->only(['shipping_deposit_voucher_id', 'shipping_policy_snapshot']) + ['voucher' => null, 'deposit_required' => false];
        if (! $detail?->shipping_deposit_voucher_id) return null;
        $voucher = \App\Models\PaymentVoucher::where('customer_id', $order->customer_id)->where('voucher_type', 'shipping_deposit')->findOrFail($detail->shipping_deposit_voucher_id);
        return $detail->only(['shipping_deposit_voucher_id', 'shipping_policy_snapshot']) + ['voucher' => $voucher->only(['id', 'voucher_code', 'status', 'cancelled_at', 'total_amount', 'paid_amount', 'remaining_amount'])];
    }

    private function available(Request $request): bool
    {
        $enabled = config('consignment.enabled') === true;
        $pilot = ! $enabled && ConsignmentPilot::customer($request->user('customer'));
        abort_unless(($pilot || $enabled) && Schema::hasTable('order_consignment_details'), 503, 'Dịch vụ ký gửi đang được chuẩn bị. Vui lòng liên hệ hỗ trợ.');

        return $pilot;
    }
}
