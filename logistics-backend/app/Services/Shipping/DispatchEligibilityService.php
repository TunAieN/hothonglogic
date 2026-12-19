<?php

namespace App\Services\Shipping;

use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Models\ShippingTask;
use App\Models\VnPackage;
use App\Services\Payments\PaymentCollectionService;
use App\Services\Payments\VipCodPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DispatchEligibilityService
{
    public const COD_METHODS = ['cod', 'deposit_cod'];

    public function __construct(private readonly PaymentCollectionService $collection, private readonly VipCodPolicy $vipCod) {}

    public function constrain(Builder|Relation $packages, bool $settledVoucherRequired = false, bool $allowLegacyWithoutVoucher = true): void
    {
        $installed = $this->collection->installed();
        $codMethods = GhnStagingEnvironment::enabled() && Schema::hasTable('ghn_staging_dispatches')
            ? array_values(array_filter(self::COD_METHODS, $this->collection->enabled(...))) : [];
        if ($this->vipCod->enabled() && (! $this->vipCod->installed() || $this->vipCod->carrierLimit() <= 0)) {
            $codMethods = [];
        }
        $checkoutApprovals = $installed ? $this->checkoutApprovals() : [];
        $packages->whereDoesntHave('paymentVoucher.deliveryRequest', fn ($r) => $r->where('delivery_method', DeliveryRequest::METHOD_PICKUP))
            ->whereDoesntHave('exportItem')->where(function (Builder $eligible) use ($installed, $settledVoucherRequired, $allowLegacyWithoutVoucher, $codMethods, $checkoutApprovals) {
            $eligible->where(function (Builder $paid) use ($settledVoucherRequired, $allowLegacyWithoutVoucher, $installed) {
                $paid->where('payment_status', 'paid')->where('delivery_status', 'ready_for_delivery');
                $paid->where(fn (Builder $inspection) => $inspection->whereNull('inspection_status')->orWhere('inspection_status', VnPackage::STATUS_INSPECTED))
                    ->where(fn (Builder $resolution) => $resolution->whereNull('error_resolution_status')->orWhere('error_resolution_status', 'resolved'));
                $paid->whereDoesntHave('paymentVoucher.deliveryRequest', fn (Builder $request) => $request->whereNotNull('shipping_task_id'));
                if ($settledVoucherRequired) {
                    $paid->where(function (Builder $payment) use ($allowLegacyWithoutVoucher) {
                        if ($allowLegacyWithoutVoucher) {
                            $payment->whereNull('payment_voucher_id');
                        }
                        $payment->orWhereHas('paymentVoucher', fn (Builder $voucher) => $voucher
                            ->where('status', PaymentVoucher::STATUS_PAID)->where(function(Builder $position){
                                // Preserve the legacy predicate exactly. Enrolled
                                // vouchers can settle below the original total only
                                // through the approved net-position projection.
                                if(!\App\Services\Finance\FinancialSchema::installed()){
                                    $position->whereColumn('paid_amount', '>=', 'total_amount');return;
                                }
                                $position->where(fn(Builder $legacy)=>$legacy->whereNull('financial_version')->whereColumn('paid_amount', '>=', 'total_amount'))
                                    ->orWhere(fn(Builder $net)=>$net->whereNotNull('financial_version')->whereRaw('('.PaymentVoucher::remainingSql().') <= 0'));
                            }));
                    });
                }
                if ($installed) {
                    $paid->whereDoesntHave('paymentVoucher.collectionAuthorization', fn (Builder $case) => $case
                        ->where('method', 'pickup')->whereIn('status', ['requested', 'approved']));
                }
                if (Schema::hasColumn('delivery_requests', 'checkout_selection')) {
                    $paid->whereDoesntHave('paymentVoucher.deliveryRequest', fn (Builder $request) => $request
                        ->where('delivery_method', DeliveryRequest::METHOD_PICKUP)->whereNotNull('checkout_selection'));
                }
            });

            $postpaid = $this->collection->enabled('postpaid');
            if (! $installed || (! $postpaid && $codMethods === [] && $checkoutApprovals === [])) {
                return;
            }

            $eligible->orWhere(function (Builder $deferred) use ($postpaid, $codMethods, $checkoutApprovals) {
                $deferred->where('delivery_status', 'waiting_payment')->where('payment_status', '!=', 'paid')->whereNotNull('received_at')
                    ->where('inspection_status', VnPackage::STATUS_INSPECTED)
                    ->where(fn (Builder $state) => $state->whereNull('error_resolution_status')->orWhere('error_resolution_status', 'resolved'))
                    ->whereHas('paymentVoucher', fn (Builder $voucher) => $voucher
                        ->whereIn('status', [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID])
                        ->whereRaw(PaymentVoucher::remainingSql().' > 0')
                        ->whereHas('collectionAuthorization', fn (Builder $case) => $case->where('status', 'approved')
                            ->whereNull('shipping_task_id')->where('approval_expires_at', '>', now())
                            ->where(function (Builder $method) use ($postpaid, $codMethods, $checkoutApprovals) {
                                if ($checkoutApprovals !== []) {
                                    $method->orWhereIn('payment_collection_authorizations.id', $checkoutApprovals);
                                }
                                if ($postpaid) {
                                    $method->orWhere(fn (Builder $credit) => $credit->where('method', 'postpaid')
                                        ->whereRaw('approved_vnd >= ('.PaymentVoucher::remainingSql().')'));
                                }
                                if ($codMethods !== []) {
                                    $method->orWhere(fn (Builder $cod) => $cod->whereIn('method', $codMethods)
                                        ->when($this->vipCod->enabled() && Schema::hasColumn('delivery_requests', 'checkout_selection'), fn (Builder $legacy) => $legacy
                                            ->where(fn (Builder $path) => $path->where('method', '!=', 'cod')
                                                ->orWhereDoesntHave('voucher.deliveryRequest', fn (Builder $request) => $request->where('checkout_selection->collection_method', 'cod'))))
                                        ->when($this->vipCod->enabled(), fn (Builder $reserved) => $reserved
                                            ->whereNotNull('vip_cod_snapshot')->whereNull('vip_cod_released_at'))
                                        ->where('approved_vnd', '<=', $this->vipCod->enabled() ? $this->vipCod->carrierLimit() : $this->codLimit())
                                        ->whereRaw('approved_vnd = ('.PaymentVoucher::remainingSql().')')
                                        ->whereHas('voucher.deliveryRequest', fn (Builder $request) => $request
                                            ->where('delivery_method', DeliveryRequest::METHOD_DELIVERY)
                                            ->where('status', DeliveryRequest::STATUS_AWAITING_PAYMENT)->whereNull('shipping_task_id')
                                            ->whereRaw("LOWER(preferred_carrier) = 'ghn'")
                                            ->whereHas('address', fn (Builder $address) => $address->where('district_code', '>', 0)
                                                ->whereRaw("TRIM(ward_code) <> ''")))
                                        ->whereExists(fn ($policy) => $policy->selectRaw('1')->from('customer_collection_policies')
                                            ->whereColumn('customer_collection_policies.customer_id', 'payment_collection_authorizations.customer_id')
                                            ->where('cod_allowed', true)
                                            ->whereExists(fn ($customer) => $customer->selectRaw('1')->from('customers')
                                                ->whereColumn('customers.id', 'customer_collection_policies.customer_id')
                                                ->where('customers.status', 'active'))));
                                }
                            })));
            });
        });
    }

    private function checkoutApprovals(): array
    {
        $scoped = config('payment_collection.checkout_cod_approval_accounts', []) !== [];
        if ((! $scoped && (! $this->collection->enabled('cod') || ! $this->vipCod->enabled())) || ! $this->vipCod->installed()
            || ! Schema::hasColumn('delivery_requests', 'checkout_selection')) {
            return [];
        }

        return PaymentCollectionAuthorization::query()->where('method', 'cod')->where('status', 'approved')
            ->whereNull('shipping_task_id')->whereNull('handed_over_at')->where('approval_expires_at', '>', now())
            ->whereNotNull('vip_cod_snapshot')->whereNull('vip_cod_released_at')
            ->whereHas('voucher.deliveryRequest', fn (Builder $request) => $request
                ->where('checkout_selection->collection_method', 'cod')
                ->where('delivery_method', DeliveryRequest::METHOD_DELIVERY)->where('status', DeliveryRequest::STATUS_AWAITING_PAYMENT)
                ->whereNull('shipping_task_id')->whereRaw("LOWER(preferred_carrier) = 'ghn'")
                ->whereHas('address', fn (Builder $address) => $address->where('district_code', '>', 0)
                    ->whereRaw("TRIM(ward_code) <> ''")))
            ->with('voucher.deliveryRequest')->get()
            ->filter(function (PaymentCollectionAuthorization $case) {
                $voucher = $case->voucher;
                if (! $voucher) {
                    return false;
                }
                try {
                    $this->assertCodAmount($case, $voucher, requireCarrier: false, lock: false);

                    return $this->collection->assertPackagesEligible($voucher, lock: false)
                        ->every(fn (VnPackage $package) => $package->payment_status !== 'paid' && $package->delivery_status === 'waiting_payment');
                } catch (HttpException) {
                    return false;
                }
            })->modelKeys();
    }

    public function allocation(Collection $packages, bool $lock = true): ?PaymentCollectionAuthorization
    {
        $deferred = $packages->where('payment_status', '!=', 'paid');
        if ($deferred->isEmpty()) {
            return null;
        }
        $ids = $packages->pluck('payment_voucher_id')->unique();
        if ($ids->count() !== 1 || $deferred->count() !== $packages->count()) {
            throw new HttpException(422, 'Nhiệm vụ thu tiền sau phải chứa đủ kiện của một phiếu đã được duyệt.');
        }
        $voucher = PaymentVoucher::query()->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($ids->first());
        $case = $voucher->collectionAuthorization()->getQuery()->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        $request = $voucher->deliveryRequest()->getQuery()->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        if (! $case || $case->status !== 'approved' || $case->shipping_task_id
            || (! $this->isCod($case) && ($case->method !== 'postpaid' || ! $this->collection->enabled('postpaid')))
            || ! $case->approval_expires_at?->isFuture() || ! in_array($voucher->status, PaymentVoucher::ACTIVE_STATUSES, true)
            || (float) $voucher->remaining_amount <= 0 || (float) $voucher->remaining_amount > (int) $case->approved_vnd
            || $request?->delivery_method !== DeliveryRequest::METHOD_DELIVERY || $request->shipping_task_id
            || $request->status !== DeliveryRequest::STATUS_AWAITING_PAYMENT
            || VnPackage::query()->where('payment_voucher_id', $voucher->id)
                ->where(fn (Builder $state) => $state->whereNull('delivery_status')->orWhere('delivery_status', '!=', 'delivered'))
                ->count() !== $packages->count()) {
            throw new HttpException(422, 'Quyền xuất trả sau đã thay đổi hoặc chưa chọn đủ kiện trong phiếu.');
        }
        if ($this->isCod($case)) {
            if ($this->collection->usesVipCod($voucher, $case->method)) {
                $packages->loadMissing('cnPackage.order');
                abort_if($packages->contains(fn (VnPackage $package) => (int) $package->cnPackage?->order?->customer_id !== (int) $voucher->customer_id),
                    422, 'Không thể gộp kiện của khách khác hoặc kiện chưa xác minh được khách hàng.');
            }
            $this->assertCodAmount($case, $voucher, requireCarrier: false, lock: $lock);
        }

        return $case;
    }

    public function isCod(?PaymentCollectionAuthorization $case): bool
    {
        return $case && in_array($case->method, self::COD_METHODS, true);
    }

    public function queueCodReason(PaymentCollectionAuthorization $case, PaymentVoucher $voucher): ?string
    {
        if (in_array($case->status, ['approved', 'requested'], true)
            && $case->approval_expires_at && ! $case->approval_expires_at->isFuture()) {
            return 'Phê duyệt COD trước đó đã hết hạn. Cần xét duyệt lại COD.';
        }
        if ($case->vip_cod_released_at && $case->status === 'requested') {
            return 'Quyền COD trước đó đã được giải phóng. Cần xét duyệt lại COD.';
        }
        if ($case->status === 'requested') {
            $reasons = $this->collection->codBlockReasons($voucher, $case);

            return $this->collection->canRecheckCheckout($voucher, $case)
                ? ($reasons !== [] ? implode(' ', $reasons) : 'COD đang chờ xét duyệt.') : $case->decision_reason;
        }
        if ($case->status === 'approved') {
            try {
                $this->assertCodAmount($case, $voucher, requireCarrier: false, lock: false);
                $this->collection->assertPackagesEligible($voucher, lock: false);
            } catch (HttpException $error) {
                return $error->getMessage();
            }
        }

        return $case->decision_reason;
    }

    public function releasedPackageBlockReason(VnPackage $package): string
    {
        if (! $package->received_at || ! in_array($package->inspection_status, [null, VnPackage::STATUS_INSPECTED], true)
            || ! in_array($package->error_resolution_status, [null, 'resolved'], true)) {
            return 'Kiện chưa hoàn tất nhận kho, kiểm tra hoặc xử lý ngoại lệ.';
        }
        $voucher = $package->paymentVoucher;
        $request = $voucher?->deliveryRequest;
        if ($request?->shipping_task_id) {
            return 'Yêu cầu giao hàng đang gắn với nhiệm vụ khác.';
        }
        if ($request?->delivery_method === DeliveryRequest::METHOD_PICKUP) {
            return 'Khách nhận hàng tại kho. Xử lý trong luồng nhận tại kho.';
        }
        $case = $voucher?->relationLoaded('collectionAuthorization') ? $voucher->collectionAuthorization : null;
        if ($package->payment_status !== 'paid' && $case?->method === 'postpaid') {
            return match (true) {
                $case->status !== 'approved' => 'Quyền trả sau chưa được duyệt.',
                ! $case->approval_expires_at?->isFuture() => 'Quyền trả sau đã hết hạn.',
                (float) $case->approved_vnd < (float) $voucher->remaining_amount => 'Hạn mức trả sau không đủ cho số tiền còn phải trả.',
                default => 'Phiếu trả sau chưa đáp ứng điều kiện xuất. Kiểm tra phiếu và yêu cầu giao hàng.',
            };
        }
        if ($package->payment_status !== 'paid' && $this->isCod($case)) {
            return $this->queueCodReason($case, $voucher) ?? 'Phiếu COD chưa đáp ứng điều kiện xuất. Kiểm tra phê duyệt và yêu cầu giao hàng.';
        }
        if ($package->payment_status !== 'paid' || ($voucher && $voucher->status !== PaymentVoucher::STATUS_PAID)) {
            return 'Kiện hoặc phiếu thanh toán chưa tất toán.';
        }

        return 'Kiện chưa đáp ứng điều kiện chờ xuất. Kiểm tra tình trạng kiện và phiếu thanh toán.';
    }

    public function voucherReadiness(PaymentVoucher $voucher, ?PaymentCollectionAuthorization $case): string
    {
        $request = $voucher->deliveryRequest;
        if ($request?->status === 'delivered' || $case?->delivered_at) {
            return 'delivered';
        }
        if ($request?->shipping_task_id && in_array($request->status, ['delivery_failed', 'returning', 'returned'], true)) {
            return 'delivery_exception';
        }
        if ($request?->shipping_task_id || $case?->shipping_task_id) {
            return 'assigned';
        }
        if ($request?->delivery_method === DeliveryRequest::METHOD_PICKUP) {
            return 'pickup';
        }
        $paid = $voucher->status === PaymentVoucher::STATUS_PAID && $voucher->remaining_amount <= 0;
        if (! $paid) {
            if ($case?->status !== 'approved') {
                if ($case && $this->collection->codBlockReason($voucher, $case)) {
                    return 'cod_blocked';
                }

                return $case?->status === 'requested' ? 'waiting_approval' : 'waiting_payment';
            }
            if (! $case->approval_expires_at?->isFuture()) {
                return 'expired';
            }
            if (! $this->collection->voucherMethodEnabled($voucher, $case->method)) {
                return 'method_disabled';
            }
            if ($this->isCod($case) && $this->collection->usesVipCod($voucher, $case->method)) {
                try {
                    $this->assertCodAmount($case, $voucher, requireCarrier: false, lock: false);
                } catch (HttpException) {
                    return 'cod_blocked';
                }
            }
        }
        $packages = VnPackage::query()->where('payment_voucher_id', $voucher->id);
        $total = (clone $packages)->count();
        $this->constrain($packages, settledVoucherRequired: true);
        if (! $paid && $request?->status !== DeliveryRequest::STATUS_AWAITING_PAYMENT) {
            return 'packages_or_request';
        }

        return $total > 0 && $packages->count() === $total ? 'ready' : 'packages_or_request';
    }

    public function assertCodAmount(PaymentCollectionAuthorization $case, PaymentVoucher $voucher, bool $requireCarrier = true, ?bool $lock = null): int
    {
        $remaining = (int) $voucher->remaining_amount;
        $requireCarrier = $requireCarrier || ! $this->collection->usesInternalCod($voucher, $case->method);
        abort_unless($this->vipCod->validRecipientPhone($voucher->deliveryRequest?->address?->receiver_phone),
            422, 'Số điện thoại người nhận không hợp lệ.');
        abort_if($requireCarrier && ! $this->collection->carrierAvailable(), 422, 'Cổng tạo vận đơn GHN Staging chưa khả dụng.');
        if (! $this->collection->voucherMethodEnabled($voucher, $case->method)
            || $case->status !== 'approved' || ! $case->approval_expires_at?->isFuture()
            || ! in_array($voucher->status, PaymentVoucher::ACTIVE_STATUSES, true)
            || $remaining <= 0 || $remaining !== (int) $case->approved_vnd
            || ($requireCarrier && ! $this->collection->usesVipCod($voucher, $case->method) && $remaining > $this->codLimit())
            || ! $this->collection->hasCustomerCodAccess((int) $voucher->customer_id)) {
            throw new HttpException(422, 'Quyền duyệt COD đã thay đổi, hết hạn hoặc không khớp với số tiền còn phải thu.');
        }
        $vip = $this->collection->usesVipCod($voucher, $case->method);
        abort_if($case->vip_cod_snapshot && ! $vip, 422, 'Chính sách COD theo hạng đang tạm tắt.');
        if ($vip) {
            abort_unless($case->vip_cod_snapshot && ! $case->vip_cod_released_at, 422, 'Phiếu cần được duyệt lại theo chính sách COD theo hạng.');
            $this->vipCod->authorize($voucher, $remaining, lock: $lock ?? DB::transactionLevel() > 0, requireCarrier: $requireCarrier);
        }

        return $remaining;
    }

    private function codLimit(): int
    {
        return $this->collection->codLimit();
    }

    public function reserve(ShippingTask $task, PaymentCollectionAuthorization $case): void
    {
        $case->update(['shipping_task_id' => $task->id, 'returned_at' => null, 'failed_at' => null]);
        if ($case->vip_cod_snapshot) {
            $assessment = $this->vipCod->authorize($case->voucher, (int) $case->approved_vnd, lock: true,
                requireCarrier: ! $this->collection->usesInternalCod($case->voucher, $case->method));
            $case->forceFill(['vip_cod_snapshot' => [...$case->vip_cod_snapshot, 'dispatch' => $assessment + ['task_id' => $task->id]]])->save();
        }
        DeliveryRequest::query()->where('payment_voucher_id', $case->payment_voucher_id)
            ->update(['shipping_task_id' => $task->id, 'status' => DeliveryRequest::STATUS_PROCESSING]);
        $this->collection->audit($case, 'dispatch_reserved', ['task_id' => $task->id]);
    }

    public function transition(ShippingTask $task, string $status): ?string
    {
        if (! $this->collection->installed()) {
            return null;
        }
        $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->lockForUpdate()->first();
        if (! $case) {
            return null;
        }
        $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($case->payment_voucher_id);
        if ($this->isCod($case)) {
            if (in_array($status, [ShippingTask::STATUS_IN_TRANSIT, ShippingTask::STATUS_COMPLETED], true)) {
                throw new HttpException(409, 'Cập nhật giao nhận COD qua trạng thái đã xác minh của GHN Staging.');
            }
            if ($status === ShippingTask::STATUS_CANCELLED && GhnStagingDispatch::paymentHeld($voucher->id)) {
                throw new HttpException(409, 'Phải xác minh vận đơn GHN Staging đã hủy hoặc đã hoàn trước khi giải phóng kiện.');
            }
        }
        if ($status === ShippingTask::STATUS_IN_TRANSIT) {
            if ($voucher->status !== PaymentVoucher::STATUS_PAID && (! $this->collection->enabled('postpaid')
                || ! $case->approval_expires_at?->isFuture() || $case->status !== 'approved'
                || ! in_array($voucher->status, PaymentVoucher::ACTIVE_STATUSES, true)
                || (float) $voucher->remaining_amount > $case->approved_vnd)) {
                throw new HttpException(422, 'Quyền trả sau không còn hiệu lực. Hủy nhiệm vụ để kiểm tra lại.');
            }
            $packageIds = $task->exportSlip?->items->pluck('vn_package_id') ?? collect();
            $packages = VnPackage::query()->whereIn('id', $packageIds)->lockForUpdate()->get();
            if ($packages->isEmpty() || $packages->count() !== $packageIds->count() || $packages->contains(fn ($package) => ! $package->received_at || $package->inspection_status !== VnPackage::STATUS_INSPECTED
                || ! in_array($package->error_resolution_status, [null, 'resolved'], true)
                || (int) $package->payment_voucher_id !== (int) $voucher->id)) {
                throw new HttpException(422, 'Không thể bàn giao kiện đang có ngoại lệ kho.');
            }
            $case->update(['handed_over_at' => now()]);
            $this->collection->audit($case, 'dispatch_handover', ['task_id' => $task->id]);
        }
        if ($status === ShippingTask::STATUS_COMPLETED) {
            $case->update(['delivered_at' => $case->delivered_at ?? now(), 'due_at' => $case->due_at ?? now()->addDays((int) $case->payment_term_days)]);
            $this->collection->audit($case, 'dispatch_delivered', ['task_id' => $task->id]);
        }
        if ($status === ShippingTask::STATUS_CANCELLED) {
            if ($case->handed_over_at) {
                throw new HttpException(409, 'Nhiệm vụ đã bàn giao phải được xử lý theo luồng hoàn hàng.');
            }
            $this->archiveExportReservation($task);
            if ($this->isCod($case) && Schema::hasTable('ghn_staging_dispatches')) {
                GhnStagingDispatch::query()->where('shipping_task_id', $task->id)->where('state', 'retryable')->update(['state' => 'released']);
            }
            $this->detachCancelledDispatch($task, $case);

            return $voucher->status === PaymentVoucher::STATUS_PAID ? 'ready_for_delivery' : 'waiting_payment';
        }

        return null;
    }

    public function detachCancelledDispatch(ShippingTask $task, PaymentCollectionAuthorization $case): void
    {
        // The approval already accounts for this voucher in the customer's exposure.
        // Releasing an export must only remove the task association.
        $case->update(['shipping_task_id' => null]);
        $this->collection->audit($case, 'dispatch_released', [
            'task_id' => $task->id,
            'approved_vnd' => $case->approved_vnd,
            'approval_expires_at' => $case->approval_expires_at?->toIso8601String(),
        ]);
    }

    public function recordPartialDelivery(ShippingTask $task): void
    {
        if (! $this->collection->installed()) {
            return;
        }
        $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->lockForUpdate()->first();
        if ($case?->method === 'postpaid' && ! $case->due_at) {
            $case->update(['due_at' => now()->addDays((int) $case->payment_term_days)]);
            $this->collection->audit($case, 'dispatch_partially_delivered', ['task_id' => $task->id]);
        }
    }

    public function markDeliveryFailure(ShippingTask $task, bool $failed): void
    {
        if ($this->collection->installed()) {
            PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->where('method', 'postpaid')
                ->update(['failed_at' => $failed ? now() : null]);
        }
    }

    public function archiveExportReservation(ShippingTask $task, ?Collection $packageIds = null): void
    {
        $items = $task->exportSlip?->items()->when($packageIds !== null, fn ($query) => $query->whereIn('vn_package_id', $packageIds))
            ->orderBy('vn_package_id')->lockForUpdate()->get() ?? collect();
        foreach ($items as $item) {
            DB::table('collection_released_exports')->insert([
                'source_export_item_id' => $item->id,
                'export_id' => $item->export_id, 'vn_package_id' => $item->vn_package_id, 'released_at' => now(),
                'reserved_at' => $item->created_at,
            ]);
            $item->delete();
        }
    }

    public function finishReturnedDispatch(ShippingTask $task, bool $hasDeliveredPackages): void
    {
        if (! $this->collection->installed()) {
            return;
        }
        $case = PaymentCollectionAuthorization::query()->where('shipping_task_id', $task->id)->lockForUpdate()->first();
        if (! $case || $case->method !== 'postpaid') {
            return;
        }
        $case->update([
            'shipping_task_id' => null, 'handed_over_at' => null, 'failed_at' => null,
            // Keep the credit exposure represented by any delivered goods.
            'returned_at' => ($hasDeliveredPackages || $case->due_at || $case->delivered_at) ? null : now(),
            'due_at' => $case->due_at ?? ($hasDeliveredPackages ? now()->addDays((int) $case->payment_term_days) : null),
        ]);
        $this->collection->audit($case, 'dispatch_released', ['task_id' => $task->id]);
    }
}
