<?php

namespace App\Services\Shipping;

use App\Models\{DeliveryRequest, ExportItem, GhnStagingDispatch, PaymentCollectionAuthorization, PaymentVoucher, ShippingTask, VnPackage, VnWarehouse};
use App\Services\Payments\PaymentCollectionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class PickupDispatch
{
    public const METHOD = 'warehouse_pickup';

    public function __construct(private readonly PaymentCollectionService $collection) {}

    public function visible($query): void
    {
        $query->whereNotNull('received_at')->whereDoesntHave('exportItem')
            ->whereIn('delivery_status', ['ready_for_delivery', 'waiting_payment'])
            ->whereHas('paymentVoucher', fn ($v) => $v->whereIn('status', [
                PaymentVoucher::STATUS_PAID, PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID,
            ])->whereHas('deliveryRequest', fn ($r) => $r->where('delivery_method', DeliveryRequest::METHOD_PICKUP)
                ->whereNull('shipping_task_id')->whereIn('status', [DeliveryRequest::STATUS_READY_TO_SHIP, DeliveryRequest::STATUS_AWAITING_PAYMENT])));
        if ($this->collection->installed()) {
            $query->whereDoesntHave('paymentVoucher.collectionAuthorization', fn ($c) => $c
                ->whereNotNull('shipping_task_id')->orWhereNotNull('handed_over_at')->orWhereNotNull('delivered_at'));
        }
    }

    public function warehouse(VnPackage $package): ?VnWarehouse
    {
        return $package->receipt?->warehouse ?? ($package->vn_batch_receipt_id ? null : $package->cnBatch?->vnBatchReceipt?->warehouse);
    }

    public function reason(VnPackage $package, int $customer): ?string
    {
        $v = $package->paymentVoucher;
        $r = $v?->deliveryRequest;
        if (! $v || $v->isDeposit() || $r?->delivery_method !== DeliveryRequest::METHOD_PICKUP
            || $r->shipping_task_id || $v->cancelled_at || ! $customer || (int) $v->customer_id !== $customer
            || (int) $r->customer_id !== $customer) {
            return 'Kiểm tra lại khách hàng, phiếu thanh toán và yêu cầu nhận tại kho.';
        }
        $warehouse = $this->warehouse($package);
        if (! $warehouse || (int) $v->vn_warehouse_id !== $warehouse->id
            || (int) ($r->checkout_warehouse['id'] ?? $warehouse->id) !== $warehouse->id) {
            return 'Kho thực nhập và kho nhận chưa xác định hoặc không khớp.';
        }
        if (! $package->received_at || $package->inspection_status !== VnPackage::STATUS_INSPECTED
            || ! in_array($package->error_resolution_status, [null, 'resolved'], true)) {
            return 'Kiện chưa nhập, chưa kiểm xong hoặc còn lỗi kho.';
        }
        $case = $this->collection->installed() ? $v->collectionAuthorization : null;
        if ($case && ($case->shipping_task_id || $case->handed_over_at || $case->delivered_at || $case->receipt_confirmed_at
            || $case->method !== 'pickup' || (int) $case->customer_id !== $customer)) {
            return 'Phương án thu không khớp hoặc kiện đã được phân công, bàn giao.';
        }
        if (GhnStagingDispatch::paymentHeld($v->id)) {
            return 'Phiếu còn ràng buộc vận chuyển, cần đối soát.';
        }
        $due = (int) $v->remaining_amount;
        if ($v->status === PaymentVoucher::STATUS_PAID && $due === 0) {
            return $package->payment_status === 'paid' && $package->delivery_status === 'ready_for_delivery'
                && $r->status === DeliveryRequest::STATUS_READY_TO_SHIP ? null : 'Chờ đồng bộ trạng thái thanh toán và kho.';
        }
        if ($r->checkout_method === 'prepaid') {
            return 'Đã chọn thanh toán trước, chưa thanh toán đủ.';
        }
        if (! in_array($v->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)
            || $due <= 0 || $package->delivery_status !== 'waiting_payment' || $package->payment_status === 'paid'
            || $r->status !== DeliveryRequest::STATUS_AWAITING_PAYMENT) {
            return 'Trạng thái thu tiền và giao nhận không đồng nhất.';
        }
        if (! $this->collection->enabled('pickup') || ! $case || $case->status !== 'approved' || $case->revoked_at
            || ! in_array($r->checkout_method, ['pickup', null], true)) {
            return 'Chưa có phê duyệt thanh toán tại kho hợp lệ.';
        }
        if (! $case->approval_expires_at?->isFuture()) {
            return 'Phê duyệt thanh toán tại kho đã hết hiệu lực.';
        }

        return $due > (int) $case->approved_vnd ? 'Còn phải thu vượt số tiền đã duyệt.' : null;
    }

    // One delivery request reserves its whole voucher. Never silently add other packages.
    public function lock(array $ids, Collection $orders, int $warehouseId): Collection
    {
        abort_unless($orders->pluck('customer_id')->unique()->count() === 1, 422, 'Chỉ chọn một khách hàng.');
        $warehouse = VnWarehouse::whereKey($warehouseId)->lockForUpdate()->firstOrFail();
        $vouchers = VnPackage::whereKey($ids)->pluck('payment_voucher_id')->filter()->unique();
        $locked = PaymentVoucher::whereKey($vouchers)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $requests = DeliveryRequest::whereIn('payment_voucher_id', $vouchers)->orderBy('id')->lockForUpdate()->get()->keyBy('payment_voucher_id');
        $cases = $this->collection->installed() ? PaymentCollectionAuthorization::whereIn('payment_voucher_id', $vouchers)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('payment_voucher_id') : collect();
        $packages = VnPackage::whereIn('payment_voucher_id', $vouchers)->orderBy('id')->lockForUpdate()->get();
        abort_unless($packages->isNotEmpty() && $packages->count() === count($ids) && ! array_diff($packages->modelKeys(), $ids),
            409, 'Cần chọn đủ các kiện cùng phiếu thanh toán.');
        abort_if(ExportItem::whereIn('vn_package_id', $ids)->lockForUpdate()->first(), 409, 'Kiện đã được phân công.');
        $packages->load(['cnPackage.order.customer', 'receipt' => fn ($q) => $q->lockForUpdate()->with('warehouse'),
            'cnBatch.vnBatchReceipt' => fn ($q) => $q->lockForUpdate()->with('warehouse'), 'paymentVoucherPackage']);
        foreach ($packages as $package) {
            $id = $package->payment_voucher_id;
            $v = $locked->get($id);
            $order = $orders->get($package->cnPackage?->order_id);
            abort_unless($v && $order && $this->warehouse($package)?->id === $warehouse->id, 422, 'Sai đơn hoặc kho thực nhận.');
            $v->setRelation('deliveryRequest', $requests->get($id))->setRelation('collectionAuthorization', $cases->get($id));
            $package->setRelation('paymentVoucher', $v);
            $reason = $this->reason($package, (int) $order->customer_id);
            abort_if($reason !== null, 409, $reason ?? '');
        }
        app(ShippingDispatchDraft::class)->assertUnreserved($packages);

        return $packages;
    }

    public function attach(ShippingTask $task, Collection $packages): array
    {
        $summary = [];
        foreach ($packages->pluck('paymentVoucher')->unique('id') as $v) {
            $v->deliveryRequest->update(['shipping_task_id' => $task->id, 'status' => DeliveryRequest::STATUS_PROCESSING]);
            $case = $v->collectionAuthorization;
            if ($case) {
                $case->update(['shipping_task_id' => $task->id, 'pickup_code' => null]);
                $this->collection->audit($case, 'pickup_reserved', ['task_id' => $task->id]);
            }
            $summary[] = ['voucher_id' => $v->id, 'request_id' => $v->deliveryRequest->id, 'authorization_id' => $case?->id,
                'approved_until' => $case?->approval_expires_at, 'paid_vnd' => $v->paid_amount, 'remaining_vnd' => $v->remaining_amount];
        }

        return $summary;
    }

    public function release(ShippingTask $task): void
    {
        app(PickupPass::class)->cancel($task);
        foreach ($task->deliveryRequests()->lockForUpdate()->get() as $request) {
            $v = PaymentVoucher::whereKey($request->payment_voucher_id)->lockForUpdate()->firstOrFail();
            $case = $this->collection->installed() ? $v->collectionAuthorization()->lockForUpdate()->first() : null;
            if ($case) {
                abort_if($case->handed_over_at || $case->delivered_at || $case->receipt_confirmed_at
                    || (int) $case->shipping_task_id !== $task->id, 409, 'Cần đối soát liên kết trước khi hủy.');
                $case->update(['shipping_task_id' => null]);
                $this->collection->audit($case, 'pickup_released', ['task_id' => $task->id]);
            }
            $request->update(['shipping_task_id' => null, 'status' => $v->status === PaymentVoucher::STATUS_PAID
                ? DeliveryRequest::STATUS_READY_TO_SHIP : DeliveryRequest::STATUS_AWAITING_PAYMENT]);
        }
    }
    public const READY = 'ready_for_pickup';

    public function approval(PaymentVoucher $v): string
    {
        $case = $v->collectionAuthorization;
        if (! $case || $case->method !== 'pickup') return 'none';
        if ($case->revoked_at) return 'revoked';
        if ($case->status !== 'approved') return (string) $case->status;
        if (! $case->approval_expires_at?->isFuture()) return 'expired';
        if (! $this->collection->enabled('pickup') || $v->remaining_amount > $case->approved_vnd) return 'invalid';

        return 'approved';
    }

    // Called inside the task transaction. Read all links again under locks before changing only the task.
    public function prepare(ShippingTask $task, array $creation): array
    {
        $this->lockedVouchers($task, $creation, ShippingTask::STATUS_PREPARING);
        $task->update(['status' => self::READY]);
        app(PickupPass::class)->seed($task->id);

        return collect($creation['vn_package_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    public function lockedVouchers(ShippingTask $task, array $creation, string $expected): Collection
    {
        abort_unless($task->delivery_method === self::METHOD && $task->carrier_code === 'pickup'
            && $task->status === $expected && ! $task->cod_amount,
            409, 'Nhiệm vụ không còn ở bước chuẩn bị nhận tại kho.');
        $warehouse = VnWarehouse::whereKey($task->vn_warehouse_id)->lockForUpdate()->first();
        $slip = $task->exportSlip()->lockForUpdate()->first();
        abort_unless($warehouse && $slip && $slip->status === 'pending'
            && $slip->id === (int) ($creation['export_slip_id'] ?? 0)
            && $warehouse->id === (int) ($creation['warehouse_id'] ?? 0)
            && $slip->customer_id && (int) $slip->customer_id === (int) ($creation['customer_id'] ?? 0),
            409, 'Kiểm tra lại kho, khách hàng và phiếu xuất.');
        $ids = $slip->items()->orderBy('vn_package_id')->lockForUpdate()->pluck('vn_package_id');
        $original = collect($creation['vn_package_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values();
        abort_unless($ids->isNotEmpty() && $ids->unique()->count() === $ids->count()
            && $ids->map(fn ($id) => (int) $id)->values()->all() === $original->all(),
            409, 'Danh sách kiện không khớp phiếu xuất ban đầu.');
        $links = collect($creation['pickups'] ?? [])->keyBy('voucher_id');
        $vouchers = PaymentVoucher::whereKey($links->keys()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $requests = $task->deliveryRequests()->orderBy('id')->lockForUpdate()->get()->keyBy('payment_voucher_id');
        $cases = $this->collection->installed() ? PaymentCollectionAuthorization::whereIn('payment_voucher_id', $links->keys())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('payment_voucher_id') : collect();
        $packages = VnPackage::whereIn('payment_voucher_id', $links->keys())->orderBy('id')->lockForUpdate()->get();
        abort_unless($packages->modelKeys() === $original->all() && $links->count() === $vouchers->count()
            && $requests->count() === $links->count() && $packages->pluck('payment_voucher_id')->unique()->count() === $links->count(),
            409, 'Liên kết kiện, phiếu thanh toán hoặc yêu cầu nhận hàng đã thay đổi.');
        $packages->load(['receipt' => fn ($q) => $q->lockForUpdate()->with('warehouse'),
            'cnBatch.vnBatchReceipt' => fn ($q) => $q->lockForUpdate()->with('warehouse'),
            'cnPackage' => fn ($q) => $q->lockForUpdate()->with(['order' => fn ($order) => $order->lockForUpdate()])]);
        $orders = $task->taskOrders()->lockForUpdate()->get()->keyBy('order_id');
        $counts = $packages->countBy(fn ($p) => $p->cnPackage?->order_id);
        abort_unless($orders->count() === $counts->count(), 409, 'Sai đơn hàng của nhiệm vụ.');
        foreach ($packages as $p) {
            $order = $p->cnPackage?->order;
            abort_unless($order && (int) $order->customer_id === (int) $slip->customer_id
                && (int) $orders->get($order->id)?->package_count === $counts->get($order->id)
                && $this->warehouse($p)?->id === $warehouse->id && $p->received_at
                && $p->inspection_status === VnPackage::STATUS_INSPECTED && in_array($p->error_resolution_status, [null, 'resolved'], true)
                && $p->delivery_status === 'export_preparing', 409, 'Kiện không còn ở trạng thái chuẩn bị tại đúng kho nhận.');
        }
        foreach ($vouchers as $id => $v) {
            $r = $requests->get($id);
            $case = $cases->get($id);
            $link = $links->get($id);
            abort_unless($r && $r->id === (int) $link['request_id'] && $r->delivery_method === DeliveryRequest::METHOD_PICKUP
                && $r->status === DeliveryRequest::STATUS_PROCESSING && (int) $r->customer_id === (int) $slip->customer_id
                && (int) $v->customer_id === (int) $slip->customer_id && (int) $v->vn_warehouse_id === $warehouse->id
                && (int) ($r->checkout_warehouse['id'] ?? $warehouse->id) === $warehouse->id
                && ! $v->isDeposit() && ! $v->cancelled_at && ! GhnStagingDispatch::paymentHeld($id)
                && (int) $case?->id === (int) ($link['authorization_id'] ?? null)
                && (! $case || ($case->method === 'pickup' && (int) $case->shipping_task_id === $task->id
                    && (int) $case->customer_id === (int) $slip->customer_id
                    && ! $case->handed_over_at && ! $case->delivered_at && ! $case->receipt_confirmed_at)),
                409, 'Liên kết nhận tại kho không hợp lệ hoặc đã bàn giao.');
            $v->setRelation('collectionAuthorization', $case);
            $paid = $v->status === PaymentVoucher::STATUS_PAID && (int) $v->remaining_amount === 0;
            abort_unless($paid || (in_array($v->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)
                && $v->remaining_amount > 0 && in_array($r->checkout_method, ['pickup', null], true)
                && $this->approval($v) === 'approved'), 409, 'Cần thanh toán đủ hoặc có phê duyệt thu tại kho còn hiệu lực.');
            abort_if($packages->where('payment_voucher_id', $id)->contains(fn ($p) => ($p->payment_status === 'paid') !== $paid),
                409, 'Thanh toán của kiện chưa đồng bộ với phiếu.');
        }
        return $vouchers;
    }

}
