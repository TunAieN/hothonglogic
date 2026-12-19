<?php

namespace App\Http\Controllers;

use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\CnWarehouse;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\OrderServiceRequest;
use App\Models\OrderServiceTask;
use App\Models\PaymentVoucher;
use App\Services\Auth\PermissionService;
use App\Services\Orders\ConsignmentAccess;
use App\Services\Orders\ConsignmentDeclarationItems;
use App\Services\Orders\ConsignmentPilot;
use App\Services\Orders\ConsignmentReadiness;
use App\Services\Payments\ConsignmentShippingDeposit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ConsignmentOperationsController extends Controller
{
    public function index(Request $request): array
    {
        app(PermissionService::class)->authorize($request->user(), 'orders.read');
        $data = $request->validate(['search' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1', 'kind' => 'nullable|in:purchase,consignment', 'warehouse_id' => 'nullable|integer']);
        $kind = $data['kind'] ?? 'consignment';
        $query = Order::with('customer:id,code,name')->where(function ($scope) use ($kind) {
            $scope->where('service_order_kind', $kind);
            if ($kind === 'purchase') {
                $scope->orWhereNull('service_order_kind');
            }
        });
        $assigned = config('cn_warehouse.batch_warehouse_assignments', [])[$request->user()->id] ?? null;
        abort_if($request->user()->role?->key === 'china_warehouse_partner', 403, 'Vai trò đối tác chưa được cấp quyền thực hiện dịch vụ.');
        if ($assigned !== null) {
            if ($kind === 'purchase') {
                app(PermissionService::class)->authorize($request->user(), 'cn_packages.read');
                $query->whereHas('cnPackages', fn ($q) => $q->whereIn('warehouse_id', $assigned)->whereNotNull('received_at'));
            } else {
                $query->whereExists(fn ($q) => $q->selectRaw('1')->from('order_consignment_details as scope_detail')->whereColumn('scope_detail.order_id', 'orders.id')->whereIn('scope_detail.cn_warehouse_id', $assigned));
            }
            $query->whereDoesntHave('cnPackages', fn ($q) => $q->whereNotIn('warehouse_id', $assigned)->orWhereNull('warehouse_id'));
        }
        return $query
            ->when((int) $request->user()->id !== config('consignment.pilot.staff_id'), fn ($q) => $q->where('order_code', 'not like', ConsignmentPilot::PREFIX.'%'))
            ->when($data['search'] ?? null, fn ($q, $text) => $q->where('order_code', 'like', '%'.addcslashes($text, '%_\\').'%'))
            ->when($data['warehouse_id'] ?? null, fn ($q, $id) => $q->whereHas('cnPackages', fn ($p) => $p->where('warehouse_id', $id)))
            ->latest('id')->paginate(20)->toArray();
    }

    public function show(Request $request, int $order): array|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $actor = $request->user();
        app(PermissionService::class)->authorize($actor, 'orders.read');
        abort_if($actor->role?->key === 'china_warehouse_partner', 403, 'Vai trò đối tác chưa được cấp quyền thực hiện dịch vụ.');
        $row = Order::with(['items', 'customer:id,code,name', 'orderTrackings.trackingItems', 'cnPackages.packageItems'])->findOrFail($order);
        abort_if(ConsignmentPilot::archived($row) && (int) $actor->id !== config('consignment.pilot.staff_id'), 404);
        $assigned = config('cn_warehouse.batch_warehouse_assignments', [])[$actor->id] ?? null;
        if ($assigned !== null && in_array($row->service_order_kind, ['purchase', null], true)) {
            abort_unless($row->cnPackages->contains(fn ($package) => $package->received_at !== null
                && in_array((string) $package->warehouse_id, array_map('strval', $assigned), true)), 403, 'Chưa có kiện thực nhận tại kho được phân công.');
        }
        $detail = OrderConsignmentDetail::where('order_id', $order)->first();
        if ($detail) ConsignmentAccess::staff($actor->id, 'orders.read', (int) $detail->cn_warehouse_id);
        foreach ($row->cnPackages as $package) ConsignmentAccess::staff($actor->id, 'cn_packages.read', (int) $package->warehouse_id);
        $declarations = app(ConsignmentDeclarationItems::class);
        if ($request->has('image_item')) {
            abort_unless($detail, 404);
            $item = $request->validate(['image_item' => 'required|integer|min:1']);

            return $declarations->image($row, (int) $item['image_item']);
        }
        $requests = OrderServiceRequest::with('tasks')->where('order_id', $order)->get();
        if ($row->service_order_kind === 'consignment') {
            $performers = \App\Models\User::whereIn('id', $requests->flatMap->tasks->pluck('performed_by')->filter()->unique())->pluck('name', 'id');
            foreach ($requests->flatMap->tasks as $task) $task->setAttribute('performer', $performers->get($task->performed_by));
        }
        $consents = app(\App\Services\Fees\ConsignmentPriceConsent::class);
        $consentHistory = $row->service_order_kind === 'consignment'
            ? $consents->adminHistory($requests->flatMap->tasks->pluck('id')->all())
            : collect();
        foreach ($requests as $service) foreach ($service->tasks as $task) {
            $task->setAttribute('fee_consent_history', $consentHistory->get($task->id, []));
            $task->setAttribute('pricing', app(\App\Services\Fees\ValueAddedService::class)->pricingState($task, $service));
            $task->setAttribute('fee_consent', $consents->adminView($row, $service, $task, (int) $actor->id));
            $task->setAttribute('pending_evidence', $task->status === 'completed' || ! empty($task->calculation_snapshot['work_confirmed_at'])
                ? [] : array_values(array_filter(Storage::disk('local')->files('service-evidence/'.$task->id), fn ($path) => $this->validEvidencePath($path, $task->id))));
        }
        $permission = app(PermissionService::class);
        $financeHeld = ConsignmentPilot::financeHeld($row);
        $readiness = $row->service_order_kind === 'consignment' ? app(ConsignmentReadiness::class)->inspect($row) : null;
        $history = collect();
        $archived = ConsignmentPilot::archived($row);
        if ($detail && $permission->allows($actor, 'audit_logs.read')) {
            $history = \App\Models\AuditLog::whereIn('entity_type', ['Order', Order::class])->where('entity_id', $order)
                ->with('user:id,name')->latest('id')->limit(40)->get()->map(fn ($entry) => [
                    'id' => $entry->id, 'action' => $entry->action, 'at' => $entry->created_at,
                    'actor' => $entry->user?->name, 'reason' => $entry->after_data['reason'] ?? null,
                ]);
        }
        $shipping = null;
        if ($detail) {
            $shipping = [
                'cn' => $detail->cnWarehouse?->name,
                'vn' => DB::table('vn_warehouses')->where('id', $detail->vn_warehouse_id)->value('name'),
                'route' => DB::table('cross_border_routes')->where('id', $detail->route_id)->value('name'),
                'service' => DB::table('cross_border_services')->where('id', $detail->transport_service_id)->value('name'),
                'departed' => $row->cnPackages->isNotEmpty() && ! $row->cnPackages()
                    ->whereDoesntHave('batches', fn ($batch) => $batch->whereNotNull('cn_batches.departed_at'))->exists(),
                'arrived_vn' => $row->cnPackages->isNotEmpty() && ! $row->cnPackages()
                    ->whereDoesntHave('vnPackages', fn ($package) => $package->whereNotNull('received_at'))->exists(),
            ];
        }
        $financial = $detail && $permission->allows($actor, 'payment_vouchers.read')
            ? ['shipping_total_vnd' => $detail->shipping_policy_snapshot['shipping_total_vnd'] ?? null,
                'zero_deposit' => ConsignmentShippingDeposit::hasZeroPolicy($detail),
                'vouchers' => PaymentVoucher::where('customer_id', $row->customer_id)
                    ->whereIn('voucher_type', ['shipping_deposit', 'shipping'])
                    ->where(fn ($vouchers) => $vouchers->where('order_id', $order)
                        ->orWhereHas('packages', fn ($package) => $package->where('order_id', $order)))
                    ->latest('id')->get(['id', 'voucher_code', 'voucher_type', 'status', 'total_amount', 'paid_amount', 'cancelled_at'])]
            : null;
        $batchBlock = null;
        if ($request->boolean('batch_check') && $detail && $row->service_order_kind === 'consignment') {
            app(PermissionService::class)->authorize($actor, 'cn_batches.create');
            $candidate = new \App\Models\CnBatch;
            $candidate->forceFill(['id' => 0, 'warehouse_id' => $detail->cn_warehouse_id,
                'destination_warehouse_id' => $detail->vn_warehouse_id, 'cross_border_route_id' => $detail->route_id,
                'cross_border_service_id' => $detail->transport_service_id]);
            try {
                app(\App\Services\Warehouses\China\ConsignmentDispatch::class)->assertBatchScope($candidate, $row->cnPackages);
            } catch (\App\Exceptions\CnPackageInputException $exception) {
                $batchBlock = $exception->getMessage();
            }
        }
        return ['order' => $row, 'detail' => $detail, 'batch_block_reason' => $batchBlock,
            'delivery_address' => $detail?->deliveryAddress(),
            'shipping' => $shipping, 'financial' => $financial, 'history' => $history,
            'deposit_required' => $detail ? ! ConsignmentShippingDeposit::settlementOnly($detail) : null,
            'finance_hold' => $financeHeld, 'archive_notice' => $archived ? ConsignmentPilot::LEGACY_MESSAGE : null,
            'pilot_warehouse_work_packages' => $financeHeld && $permission->allows($actor, 'cn_packages.update')
                ? $row->cnPackages->filter(fn ($package) => ConsignmentPilot::canRecordWarehouseWork($row, $package, (int) $actor->id))
                    ->pluck('id')->values()->all() : [],
            'can_confirm_service_cost' => ! $financeHeld && $permission->allows($actor, 'payment_vouchers.update'),
            'can_edit_trackings' => $detail && $permission->allows($actor, 'orders.update')
                && app(\App\Services\Orders\ConsignmentTracking::class)->editable($row),
            'tracking_revision' => $detail ? app(\App\Services\Orders\ConsignmentTracking::class)->revision($row) : null,
            'declared_totals' => $detail ? $declarations->totals($row) : [],
            'declared_items' => $declarations->list($row),
            'trackings' => $row->orderTrackings()->with('trackingItems')->get(),
            'has_service_work' => $row->service_order_kind === 'consignment' && app(\App\Services\Fees\ValueAddedService::class)->hasRecordedWork($order),
            'has_paid_shipping_advance' => $detail?->shipping_deposit_voucher_id
                && PaymentVoucher::whereKey($detail->shipping_deposit_voucher_id)->where('order_id', $order)
                    ->where('voucher_type', 'shipping_deposit')->where('status', PaymentVoucher::STATUS_PAID)->whereNull('cancelled_at')->exists(),
            'service_proposal_options' => app(PermissionService::class)->allows($actor, 'cn_packages.update')
                && $row->cnPackages->contains(fn ($package) => $package->received_at !== null)
                ? (\App\Services\Orders\ValueAddedCatalogue::customerOptions($row)['services'] ?? []) : [],
            'readiness' => $readiness,
            'freight_preview' => $readiness ? app(\App\Services\Orders\ConsignmentEstimate::class)->forOrder($row, $readiness['assembly']) : null,
            'storage' => $row->service_order_kind === 'consignment' ? app(\App\Services\Orders\ConsignmentStorage::class)->inspect($row) : [],
            'services' => $requests, 'measurements' => CnPackageMeasurement::whereIn('cn_package_id', $row->cnPackages->modelKeys())->orderBy('id')->get()];
    }

    public function proposeService(Request $request, int $order): array
    {
        abort_if(ConsignmentPilot::financeHeld(Order::findOrFail($order)), 409, ConsignmentPilot::MESSAGE);
        $selection = $request->validate(['service_id' => 'required|integer|min:1']);
        \App\Services\Orders\ValueAddedCatalogue::assertOffered((int) $selection['service_id']);
        return app(\App\Services\Fees\ValueAddedService::class)->propose($order, (int) $request->user()->id, $request->all());
    }

    public function depositPreview(Request $request, int $order): array
    {
        app(PermissionService::class)->authorize($request->user(), 'payment_vouchers.create');
        $detail = OrderConsignmentDetail::where('order_id', $order)->firstOrFail();
        ConsignmentAccess::staff($request->user()->id, 'payment_vouchers.create', (int) $detail->cn_warehouse_id);
        return app(ConsignmentShippingDeposit::class)->quote(Order::findOrFail($order));
    }

    public function deposit(Request $request, int $order): array
    {
        if ($request->boolean('confirm_zero_deposit')) return app(ConsignmentShippingDeposit::class)->confirmZeroDeposit($order, $request->all());
        return app(ConsignmentShippingDeposit::class)->create($order, $request->all())->toArray();
    }

    public function storageReminder(Request $request, int $order): array
    {
        $row = Order::findOrFail($order);
        abort_if(ConsignmentPilot::financeHeld($row), 409, ConsignmentPilot::MESSAGE);
        return app(\App\Services\Orders\ConsignmentStorage::class)->remind($row, $request->user());
    }

    public function reportUnclaimedStorage(Request $request, int $order): array
    {
        $input = $request->validate(['site' => 'required|in:cn,vn', 'cn_package_id' => 'required|integer|min:1',
            'vn_package_id' => 'nullable|required_if:site,vn|prohibited_if:site,cn|integer|min:1',
            'contacted_at' => 'required|date|before_or_equal:now', 'channel' => 'required|in:phone,in_app,email,in_person',
            'outcome' => 'required|in:no_response,declined,needs_follow_up', 'note' => 'required|string|min:10|max:2000',
            'idempotency_key' => 'required|uuid']);

        return app(\App\Services\Orders\ConsignmentStorage::class)->reportUnclaimed($order, $request->user(), $input);
    }

    public function verify(Request $request, int $package): array
    {
        $data = $request->validate(['evidence' => 'required|string|min:10|max:2000', 'items' => 'required|array|min:1',
            'items.*.order_item_id' => 'required|integer|distinct', 'items.*.quantity' => 'required|integer|min:1|max:100000']);
        return DB::transaction(function () use ($request, $package, $data) {
            $hint = CnPackage::findOrFail($package);
            Order::lockForUpdate()->findOrFail($hint->order_id);
            $row = CnPackage::lockForUpdate()->findOrFail($package);
            ConsignmentAccess::staff($request->user()->id, 'cn_packages.update', (int) $row->warehouse_id);
            \App\Services\Orders\ConsignmentScope::assertUnfunded($row->order_id);
            abort_if(OrderServiceTask::where('cn_package_id', $package)->where('status', 'completed')->exists(), 409, 'Kiện đã hoàn tất dịch vụ; xử lý thay đổi qua hỗ trợ.');
            abort_if($row->batchPackages()->exists(), 409, 'Kiện đã gom lô.');
            foreach ($data['items'] as $item) abort_unless(DB::table('order_items')->where('id', $item['order_item_id'])->where('order_id', $row->order_id)->exists(), 422, 'Sản phẩm không thuộc đơn.');
            $row->packageItems()->delete();
            foreach ($data['items'] as $item) $row->packageItems()->create($item);
            return app(\App\Services\Warehouses\China\ConsignmentReceiving::class)->verify($package, $request->user()->id, $data);
        }, 3);
    }

    public function measure(Request $request, int $package): array
    {
        $receiving = app(\App\Services\Warehouses\China\ConsignmentReceiving::class);
        if ($request->input('operation') === 'finish') return $receiving->finish($package, $request->user()->id);
        return $receiving->measure($package, $request->user()->id, $request->all())->toArray();
    }

    public function sendFeeConsent(Request $request, int $task): array
    {
        $data = $request->validate(['fingerprint' => 'required|string|regex:/\A[a-f0-9]{64}\z/']);
        return app(\App\Services\Fees\ConsignmentPriceConsent::class)->send($task, (int) $request->user()->id, $data['fingerprint']);
    }

    public function complete(Request $request, int $task): array
    {
        $data = $request->validate(['evidence' => 'required|array|min:1|max:20', 'evidence.*' => 'required|string|distinct']);
        return DB::transaction(function () use ($request, $task, $data) {
            $hint = OrderServiceTask::findOrFail($task);
            $order = Order::lockForUpdate()->findOrFail(OrderServiceRequest::findOrFail($hint->request_id)->order_id);
            $warehouseOnly = ConsignmentPilot::financeHeld($order);
            $work = OrderServiceTask::lockForUpdate()->findOrFail($task);
            if ($order->service_order_kind === 'consignment') {
                $package = CnPackage::lockForUpdate()->findOrFail($work->cn_package_id);
                ConsignmentAccess::staff($request->user()->id, 'cn_packages.update', (int) $package->warehouse_id);
                if ($warehouseOnly) {
                    abort_unless(ConsignmentPilot::canRecordWarehouseWork($order, $package, (int) $request->user()->id),
                        409, 'Chưa có phê duyệt xử lý vật lý cho kiện này.');
                } elseif ($request->filled('confirmed_cost_vnd')) {
                    app(PermissionService::class)->authorize($request->user(), 'payment_vouchers.update');
                }
                $receiving = app(\App\Services\Warehouses\China\ConsignmentReceiving::class);
                $state = $receiving->packageState($order, (int) $package->id);
                abort_unless($state['verification'] && $state['status'] !== 'incident', 422, 'Xác minh hàng và xử lý sự cố trước khi thực hiện dịch vụ.');
                $receiving->snapshotIntake($package, $request->user()->id);
            }
            foreach ($data['evidence'] as $path) abort_unless($this->validEvidencePath($path, $task) && Storage::disk('local')->exists($path), 422, 'Hình ảnh bằng chứng chưa được tải lên đúng nhiệm vụ.');
            $fees = app(\App\Services\Fees\ValueAddedService::class);
            return ($warehouseOnly ? $fees->recordHeldWarehouseWork($task, $request->user()->id, $request->all())
                : $fees->complete($task, $request->user()->id, $request->all()))->toArray();
        }, 3);
    }

    public function upload(Request $request, int $task): array
    {
        $data = $request->validate(['images' => 'required|array|min:1|max:20', 'images.*' => 'required|image|mimes:jpeg,jpg,png,webp|max:8192|dimensions:max_width=8000,max_height=8000']);
        $hint = OrderServiceTask::findOrFail($task);
        $orderId = OrderServiceRequest::findOrFail($hint->request_id)->order_id;
        $written = [];
        try {
        return DB::transaction(function () use ($request, $task, $data, $orderId, &$written) {
            $order = Order::lockForUpdate()->findOrFail($orderId);
            $row = OrderServiceTask::lockForUpdate()->findOrFail($task);
            $package = CnPackage::findOrFail($row->cn_package_id);
            ConsignmentAccess::staff($request->user()->id, 'cn_packages.update', (int) $package->warehouse_id);
            abort_if(ConsignmentPilot::financeHeld($order)
                && ! ConsignmentPilot::canRecordWarehouseWork($order, $package, (int) $request->user()->id),
                409, 'Chưa có phê duyệt xử lý vật lý cho kiện này.');
            if ($order->service_order_kind === 'consignment') {
                $state = app(\App\Services\Warehouses\China\ConsignmentReceiving::class)->packageState($order, (int) $package->id);
                abort_unless($state['verification'] && $state['status'] !== 'incident', 422, 'Cần xác minh hàng và xử lý sự cố trước khi tải ảnh dịch vụ.');
            }
            abort_unless(in_array($row->status, ['waiting', 'in_progress', 'incident'], true), 409, 'Nhiệm vụ không còn nhận ảnh mới.');
            abort_if($row->calculation_snapshot['work_confirmed_at'] ?? null, 409, 'Bằng chứng công việc đã được xác nhận, không thêm ảnh trực tiếp.');
            $disk = Storage::disk('local');
            $existing = $disk->files('service-evidence/'.$task);
            $byHash = [];
            foreach ($existing as $path) {
                if ($this->validEvidencePath($path, $task)) $byHash[hash_file('sha256', $disk->path($path))] = $path;
            }
            $bytes = array_sum(array_map(fn ($file) => $file->getSize(), $data['images']));
            $free = disk_free_space(storage_path());
            abort_unless($free !== false && $free - $bytes >= 3 * 1024 ** 3, 503, 'Không đủ dung lượng an toàn để lưu ảnh.');
            $paths = []; $files = [];
            try {
                foreach ($data['images'] as $file) {
                    $fingerprint = hash_file('sha256', $file->getRealPath());
                    if (isset($byHash[$fingerprint])) {
                        $paths[] = $byHash[$fingerprint];
                        continue;
                    }
                    abort_if(count($existing) + count($written) >= 20, 422, 'Mỗi nhiệm vụ lưu tối đa 20 ảnh; bỏ ảnh chưa dùng trước khi tải thêm.');
                    $path = $file->store('service-evidence/'.$task, 'local');
                    abort_unless($path, 503, 'Chưa lưu được ảnh bằng chứng.');
                    $paths[] = $path;
                    $written[] = $path;
                    $byHash[$fingerprint] = $path;
                    $files[] = ['path' => $path, 'bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $disk->path($path))];
                }
                \App\Models\AuditLog::create(['user_id' => $request->user()->id, 'action' => 'service_evidence_uploaded', 'entity_type' => 'OrderServiceTask', 'entity_id' => $task,
                    'after_data' => ['files' => $files], 'created_at' => now()]);
            } catch (\Throwable $error) {
                foreach ($written as $path) $disk->delete($path);
                throw $error;
            }
            return ['paths' => array_values(array_unique($paths)), 'total_images' => count($existing) + count($written)];
        });
        } catch (\Throwable $error) {
            foreach ($written as $path) Storage::disk('local')->delete($path);
            throw $error;
        }
    }

    public function removeEvidence(Request $request, int $task): array
    {
        $data = $request->validate(['path' => 'required|string|max:255']);
        abort_unless($this->validEvidencePath($data['path'], $task), 422, 'Đường dẫn ảnh không hợp lệ.');
        $quarantine = null;
        try {
        $result = DB::transaction(function () use ($request, $task, $data, &$quarantine) {
            $hint = OrderServiceTask::findOrFail($task);
            Order::lockForUpdate()->findOrFail(OrderServiceRequest::findOrFail($hint->request_id)->order_id);
            $row = OrderServiceTask::lockForUpdate()->findOrFail($task);
            $package = CnPackage::findOrFail($row->cn_package_id);
            ConsignmentAccess::staff($request->user()->id, 'cn_packages.update', (int) $package->warehouse_id);
            abort_if($row->status === 'completed' || ($row->calculation_snapshot['work_confirmed_at'] ?? null)
                || OrderServiceTask::where('status', 'completed')->whereJsonContains('evidence', $data['path'])->exists(), 409, 'Ảnh thuộc kết quả đã xác nhận, không được xóa.');
            abort_unless(Storage::disk('local')->exists($data['path']), 404);
            $hash = hash_file('sha256', Storage::disk('local')->path($data['path']));
            \App\Models\AuditLog::create(['user_id' => $request->user()->id, 'action' => 'service_pending_evidence_removed', 'entity_type' => 'OrderServiceTask', 'entity_id' => $task,
                'before_data' => ['path' => $data['path'], 'sha256' => $hash], 'created_at' => now()]);
            $quarantine = 'service-evidence-quarantine/'.\Illuminate\Support\Str::uuid();
            abort_unless(Storage::disk('local')->move($data['path'], $quarantine), 503, 'Chưa xóa được ảnh.');
            return ['removed' => true];
        });
        } catch (\Throwable $error) {
            if ($quarantine && Storage::disk('local')->exists($quarantine)) Storage::disk('local')->move($quarantine, $data['path']);
            throw $error;
        }
        if ($quarantine) Storage::disk('local')->delete($quarantine);
        return $result;
    }

    public function evidence(Request $request, int $task, int $index)
    {
        $row = OrderServiceTask::findOrFail($task);
        $package = CnPackage::findOrFail($row->cn_package_id);
        ConsignmentAccess::staff($request->user()->id, 'cn_packages.read', (int) $package->warehouse_id);
        $path = $row->evidence[$index] ?? null;
        abort_unless(is_string($path) && $this->validEvidencePath($path, $task) && Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function validEvidencePath(string $path, int $task): bool
    {
        return preg_match('~\Aservice-evidence/'.$task.'/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp)\z~Di', $path) === 1;
    }

    public function warehouses(Request $request): array
    {
        app(PermissionService::class)->authorize($request->user(), 'cn_warehouses.read');
        return CnWarehouse::orderBy('name')->get()->map(fn ($w) => $w->toArray() + ['consignment_address_fields' => json_decode($w->getRawOriginal('consignment_address') ?? 'null', true)])->all();
    }

    public function warehouse(Request $request, int $warehouse): array
    {
        app(PermissionService::class)->authorize($request->user(), 'cn_warehouses.update');
        $data = $request->validate(['consignment_enabled' => 'required|boolean', 'address' => 'required|array:recipient,phone,province,city,district,address_zh,postal_code,instructions',
            'address.recipient' => 'required|string|max:255', 'address.phone' => 'required|string|max:100', 'address.address_zh' => 'required|string|max:2000',
            'address.province' => 'nullable|string|max:255', 'address.city' => 'nullable|string|max:255', 'address.district' => 'nullable|string|max:255',
            'address.postal_code' => 'nullable|string|max:40', 'address.instructions' => 'nullable|string|max:2000']);
        $row = CnWarehouse::findOrFail($warehouse);
        $before = $row->toArray();
        $row->forceFill(['consignment_enabled' => $data['consignment_enabled'], 'consignment_address' => json_encode($data['address'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)])->save();
        \App\Models\AuditLog::create(['user_id' => $request->user()->id, 'action' => 'consignment_warehouse_updated', 'entity_type' => 'CnWarehouse', 'entity_id' => $warehouse, 'before_data' => $before, 'after_data' => $row->toArray(), 'created_at' => now()]);
        return $row->toArray();
    }
}
