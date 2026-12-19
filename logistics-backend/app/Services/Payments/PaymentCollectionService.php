<?php

namespace App\Services\Payments;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Models\ShippingTask;
use App\Models\Shipment;
use App\Models\VnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Shipping\GhnStagingEnvironment;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PaymentCollectionService
{
    private const CUSTOMER_COD_CANCELLED = 'Khách đã hủy COD trước khi xuất kho.';

    public const METHODS = ['cod', 'postpaid', 'deposit_cod', 'pickup'];

    public function __construct(private readonly PermissionService $permissions, private readonly VipCodPolicy $vipCod) {}

    public function enabled(string $method): bool
    {
        return in_array($method, self::METHODS, true) && config("payment_collection.{$method}") === true;
    }

    public function available(): bool
    {
        return collect(self::METHODS)->contains(fn (string $method) => $this->enabled($method));
    }

    public function installed(): bool
    {
        return Schema::hasTable('payment_collection_authorizations');
    }

    public function checkoutCodAvailability(int $customerId, bool $checkoutReady = true): array
    {
        $carrierReady = $this->enabled('cod') && $this->carrierAvailable();
        $checkoutOverride = config('payment_collection.cod_checkout');
        $assessment = $checkoutReady && $this->vipCod->installed()
            ? $this->vipCod->assess($customerId, forCheckout: true) : null;
        $reason = match (true) {
            ! $checkoutReady || ! $this->installed() => 'Checkout COD đang chờ cập nhật dữ liệu.',
            ! ($checkoutOverride ?? $this->enabled('cod')) => 'Website chưa mở đăng ký COD tại checkout.',
            ! $this->hasCustomerCodAccess($customerId) => 'Tài khoản chưa được cấp quyền COD hoặc đang bị khóa. Vui lòng liên hệ hỗ trợ.',
            $assessment === null && $this->codLimit() <= 0 => 'Hệ thống chưa cấu hình hạn mức COD.',
            default => $assessment['reason'] ?? null,
        };

        return ['reason' => $reason, 'carrier_ready' => $carrierReady, 'vip_cod' => $assessment, 'vip_cod_enforced' => $this->vipCod->enabled()];
    }

    public function hasCustomerCodAccess(int $customerId): bool
    {
        return DB::table('customer_collection_policies')->where('customer_id', $customerId)->where('cod_allowed', true)
            ->whereExists(fn ($customers) => $customers->selectRaw('1')->from('customers')
                ->whereColumn('customers.id', 'customer_collection_policies.customer_id')->where('customers.status', 'active'))->exists();
    }

    public function codLimit(): int
    {
        return max(0, min(50_000_000, (int) config('payment_collection.cod_limit_vnd')));
    }

    public function options(PaymentVoucher $voucher): array
    {
        if ($voucher->deliveryRequest?->checkout_selection || ! $this->available() || ! $this->installed()) {
            return [];
        }

        return array_values(array_filter(self::METHODS, function (string $method) use ($voucher) {
            try {
                $this->assertRequestEligible($voucher, $method, lock: false, requireCapacity: false);

                return true;
            } catch (HttpException) {
                return false;
            }
        }));
    }

    public function request(int $voucherId, string $method, ?int $customerId = null, ?string $deliveryMethod = null): PaymentCollectionAuthorization
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        if ($customerId === null) {
            $this->authorize('payment_collection.request');
        }
        if (! $this->enabled($method) || ! $this->installed()) {
            throw new HttpException(422, 'Phương án thu tiền chưa được bật.');
        }

        return DB::transaction(function () use ($voucherId, $method, $customerId, $deliveryMethod) {
            $voucher = PaymentVoucher::query()->when($customerId !== null, fn ($query) => $query->where('customer_id', $customerId))
                ->lockForUpdate()->findOrFail($voucherId);
            abort_if($voucher->deliveryRequest?->checkout_selection, 409, 'Phương thức đã được kế thừa từ đơn mua hộ.');
            if ($deliveryMethod !== null && $voucher->deliveryRequest?->delivery_method !== $deliveryMethod) {
                throw new HttpException(409, 'Hình thức nhận trên phiếu đã thay đổi. Vui lòng mở lại chi tiết phiếu.');
            }
            $case = PaymentCollectionAuthorization::query()->where('payment_voucher_id', $voucher->id)->lockForUpdate()->first();
            if ($case && in_array($case->status, ['requested', 'approved'], true)) {
                if ($case->method === $method) {
                    return $case;
                }
                throw new HttpException(409, 'Phiếu đã có yêu cầu thu tiền đang hiệu lực.');
            }

            $amount = $this->remaining($voucher);
            $this->assertRequestEligible($voucher, $method, requireCapacity: false);
            $case ??= new PaymentCollectionAuthorization(['payment_voucher_id' => $voucher->id, 'customer_id' => $voucher->customer_id]);
            $case->fill([
                'method' => $method, 'status' => 'requested', 'requested_vnd' => $amount,
                'approved_vnd' => null, 'approved_at' => null, 'approved_by' => null, 'approval_expires_at' => null,
                'decision_reason' => null, 'revoked_at' => null, 'payment_term_days' => null, 'pickup_code' => null,
            ])->save();
            $this->audit($case, 'request', ['customer_actor' => $customerId]);

            return $case;
        }, 3);
    }

    public function inheritCheckout(PaymentVoucher $voucher, string $selectedMethod): void
    {
        if (! $this->installed()) {
            return;
        }
        DB::transaction(function () use ($voucher, $selectedMethod) {
            Customer::query()->lockForUpdate()->findOrFail($voucher->customer_id);
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucher->id);
            if (! $voucher->collectionAuthorization()->exists()) {
                $this->recordCheckoutAuthorization($voucher, $selectedMethod);
            }
        }, 3);
    }

    private function recordCheckoutAuthorization(PaymentVoucher $voucher, string $selectedMethod): void
    {
        $pickup = $voucher->deliveryRequest?->delivery_method === DeliveryRequest::METHOD_PICKUP;
        $amount = $this->remaining($voucher);
        if (! $pickup && ($selectedMethod !== 'cod' || $amount <= 0)) {
            return;
        }
        $method = $pickup ? 'pickup' : 'cod';
        $approved = false;
        $reason = null;
        $snapshot = null;
        try {
            $snapshot = $this->assertRequestEligible($voucher, $method);
            $approved = true;
        } catch (HttpException $error) {
            $reason = $error->getMessage();
        }
        $case = new PaymentCollectionAuthorization;
        $case->forceFill([
            'payment_voucher_id' => $voucher->id, 'customer_id' => $voucher->customer_id,
            'method' => $method, 'status' => $approved ? 'approved' : 'requested',
            'requested_vnd' => $amount, 'approved_vnd' => $approved ? $amount : null,
            'approved_at' => $approved ? now() : null, 'approval_expires_at' => $approved ? now()->addDays(7) : null,
            'pickup_code' => $approved && $pickup ? strtoupper(bin2hex(random_bytes(8))) : null,
            'decision_reason' => $reason,
            ...($snapshot !== null ? ['vip_cod_snapshot' => $snapshot] : []),
        ])->save();
        $this->audit($case, 'request', ['source' => 'purchase_checkout']);
        if ($approved) {
            $this->audit($case, 'approve', ['source' => 'purchase_checkout', ...($snapshot !== null ? ['vip_cod' => $snapshot] : [])]);
        }
    }

    public function decide(int $voucherId, string $action, string $reason): PaymentCollectionAuthorization
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        return DB::transaction(function () use ($voucherId, $action, $reason) {
            if ($action === 'approve') {
                $customerId = PaymentVoucher::query()->findOrFail($voucherId)->customer_id;
                Customer::query()->lockForUpdate()->findOrFail($customerId);
            }
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucherId);
            $case = $this->lockedCase($voucher);
            $this->authorize(match ($case->method) {
                'postpaid' => 'payment_collection.approve_credit',
                'pickup' => 'payment_collection.approve_pickup',
                default => 'payment_collection.approve_cod',
            });
            $snapshot = null;
            if ($case->shipping_task_id || $case->handed_over_at || $case->due_at) {
                throw new HttpException(409, 'Phải hủy nhiệm vụ trước bàn giao hoặc xử lý hoàn hàng.');
            }
            if ($action === 'approve') {
                if ($case->status === 'approved' && $voucher->deliveryRequest?->checkout_method === 'cod'
                    && ! $this->canRecheckCheckout($voucher, $case)) {
                    $this->assertRequestEligible($voucher, $case->method);

                    return $case;
                }
                if ($case->status !== 'requested' && ! $this->canRecheckCheckout($voucher, $case)) {
                    throw new HttpException(409, 'Chỉ duyệt yêu cầu đang chờ.');
                }
                $amount = $this->remaining($voucher);
                $policy = $this->assertPolicy($voucher, $case->method, $amount);
                $this->assertPackagesEligible($voucher);
                $snapshot = $this->usesVipCod($voucher, $case->method)
                    ? $this->vipCod->authorize($voucher, $amount, lock: true, requireCarrier: ! $this->usesInternalCod($voucher, $case->method)) : null;
                if ($case->method === 'postpaid') {
                    $this->assertCreditAvailable((int) $voucher->customer_id, $amount, (int) $policy->credit_limit_vnd);
                }
                $case->forceFill([
                    'status' => 'approved', 'approved_vnd' => $amount, 'approved_by' => Auth::id(),
                    'approved_at' => now(), 'approval_expires_at' => now()->addDays(7),
                    'payment_term_days' => $case->method === 'postpaid' ? $policy->payment_term_days : null,
                    'pickup_code' => $case->method === 'pickup' ? strtoupper(bin2hex(random_bytes(8))) : null,
                    ...($snapshot !== null ? ['vip_cod_snapshot' => $snapshot, 'vip_cod_released_at' => null, 'returned_at' => null] : []),
                ]);
            } elseif ($action === 'reject' && $case->status === 'requested') {
                $case->status = 'rejected';
            } elseif ($action === 'revoke' && in_array($case->status, ['requested', 'approved'], true)) {
                $case->status = 'revoked';
                $case->revoked_at = now();
                $case->pickup_code = null;
                if ($case->vip_cod_snapshot) {
                    $case->vip_cod_released_at = now();
                }
            } else {
                throw new HttpException(409, 'Không thể thực hiện quyết định với trạng thái hiện tại.');
            }
            $case->decision_reason = $reason;
            $case->save();
            $this->audit($case, $action, ['reason' => $reason, 'approved_vnd' => $case->approved_vnd,
                ...($snapshot !== null ? ['vip_cod' => $snapshot] : [])]);

            return $case;
        }, 3);
    }

    public function canRecheckCheckout(PaymentVoucher $voucher, PaymentCollectionAuthorization $case): bool
    {
        if ($case->method === 'cod' && $case->status === 'requested' && $voucher->deliveryRequest?->checkout_method === 'cod'
            && ! $case->shipping_task_id && ! $case->handed_over_at && $this->remaining($voucher) > 0) {
            return true;
        }
        if ($this->usesVipCod($voucher, $case->method)
            && $case->status === 'approved' && ! $case->shipping_task_id && ! $case->handed_over_at
            && (! $case->vip_cod_snapshot || (int) $case->approved_vnd !== $this->remaining($voucher) || $case->approval_expires_at?->isPast())) {
            return true;
        }

        return $voucher->deliveryRequest?->checkout_selection && ! $case->shipping_task_id && ! $case->handed_over_at
            && $case->decision_reason !== self::CUSTOMER_COD_CANCELLED
            && (in_array($case->status, ['revoked', 'rejected'], true)
                || ($case->status === 'approved' && ($case->approval_expires_at?->isPast()
                    || ($case->method === 'cod' && $this->remaining($voucher) > 0 && (int) $case->approved_vnd !== $this->remaining($voucher)))));
    }

    public function setPolicy(int $customerId, bool $codAllowed, int $limit, int $term): void
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->authorize('payment_collection.manage_credit');
        DB::transaction(function () use ($customerId, $codAllowed, $limit, $term) {
            Customer::query()->lockForUpdate()->findOrFail($customerId);
            $old = DB::table('customer_collection_policies')->where('customer_id', $customerId)->first();
            DB::table('customer_collection_policies')->upsert([[
                'customer_id' => $customerId, 'cod_allowed' => $codAllowed, 'credit_limit_vnd' => $limit,
                'payment_term_days' => $term, 'created_at' => now(), 'updated_at' => now(),
            ]], ['customer_id'], ['cod_allowed', 'credit_limit_vnd', 'payment_term_days', 'updated_at']);
            AuditLog::query()->create([
                'user_id' => Auth::id(), 'action' => 'collection_policy_updated', 'entity_type' => 'Customer',
                'entity_id' => $customerId, 'before_data' => $old ? (array) $old : null,
                'after_data' => ['cod_allowed' => $codAllowed, 'credit_limit_vnd' => $limit, 'payment_term_days' => $term],
                'created_at' => now(),
            ]);
        }, 3);
    }

    public function pickup(int $voucherId, string $code, string $recipient, string $evidence): PaymentCollectionAuthorization
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->authorize('payment_collection.handover_pickup');

        return DB::transaction(function () use ($voucherId, $code, $recipient, $evidence) {
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucherId);
            $case = $this->lockedCase($voucher);
            if (! $this->enabled('pickup') || $case->method !== 'pickup' || $case->status !== 'approved'
                || $case->shipping_task_id || $case->handed_over_at || ! $case->approval_expires_at?->isFuture()
                || ! $case->pickup_code || ! hash_equals($case->pickup_code, strtoupper($code))) {
                throw new HttpException(422, 'Mã nhận hàng hoặc quyền bàn giao không còn hợp lệ.');
            }
            $request = $voucher->deliveryRequest()->lockForUpdate()->first();
            if ($voucher->status !== PaymentVoucher::STATUS_PAID || $this->remaining($voucher) !== 0
                || $request?->delivery_method !== DeliveryRequest::METHOD_PICKUP
                || $request->shipping_task_id || $request->status !== DeliveryRequest::STATUS_READY_TO_SHIP) {
                throw new HttpException(422, 'Cần xác nhận đã nhận đủ tiền trước khi bàn giao tại kho.');
            }
            $packages = $this->assertPackagesEligible($voucher);
            VnPackage::query()->whereKey($packages->modelKeys())->update(['delivery_status' => 'delivered']);
            $request->update(['status' => 'delivered']);
            $case->update(['handed_over_at' => now(), 'delivered_at' => now(), 'receipt_confirmed_at' => now(), 'pickup_code' => null]);
            $this->audit($case, 'pickup_handover', ['recipient' => $recipient, 'evidence' => $evidence, 'package_ids' => $packages->modelKeys()]);
            app(\App\Services\Orders\ConsignmentDelivery::class)->synchronize($packages->modelKeys());

            return $case;
        }, 3);
    }

    public function confirmReceipt(int $voucherId, int $customerId): PaymentCollectionAuthorization
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return DB::transaction(function () use ($voucherId, $customerId) {
            $voucher = PaymentVoucher::query()->where('customer_id', $customerId)->lockForUpdate()->findOrFail($voucherId);
            $case = $this->lockedCase($voucher);
            if ($case->method !== 'postpaid' || ! $case->delivered_at) {
                throw new HttpException(422, 'Chưa có giao hàng trả sau hoàn tất để xác nhận.');
            }
            if (! $case->receipt_confirmed_at) {
                $case->update(['receipt_confirmed_at' => now()]);
                $this->audit($case, 'confirm_receipt', ['customer_actor' => $customerId]);
            }

            return $case;
        }, 3);
    }

    public function recordDeliveryException(int $voucherId, string $action, string $evidence): PaymentCollectionAuthorization
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->authorize($action === 'failure' ? 'payment_collection.report_delivery' : 'payment_collection.receive_return');
        abort_if(trim($evidence) === '', 422, 'Cần lý do hoặc bằng chứng giao nhận.');

        return DB::transaction(function () use ($voucherId, $action, $evidence) {
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucherId);
            $case = $this->lockedCase($voucher);
            if ($case->method !== 'postpaid' || ! $case->shipping_task_id || ! $case->handed_over_at || $case->delivered_at) {
                throw new HttpException(422, 'Chỉ xử lý ngoại lệ cho nhiệm vụ trả sau đã bàn giao và chưa giao thành công.');
            }
            $task = ShippingTask::query()->with('exportSlip.items')->lockForUpdate()->findOrFail($case->shipping_task_id);
            $next = match (true) {
                $action === 'failure' && $task->status === ShippingTask::STATUS_IN_TRANSIT => 'delivery_failed',
                $action === 'return' && $task->status === 'delivery_failed' => 'returned',
                default => throw new HttpException(409, 'Trạng thái giao nhận không phù hợp với thao tác.'),
            };
            $ids = $task->exportSlip?->items->pluck('vn_package_id') ?? collect();
            $packages = VnPackage::query()->whereIn('id', $ids)->lockForUpdate()->get();
            if ($packages->isEmpty() || $packages->contains(fn ($package) => (int) $package->payment_voucher_id !== $voucherId
                || $package->delivery_status === 'delivered')) {
                throw new HttpException(422, 'Danh sách kiện không khớp phiếu trả sau.');
            }
            $task->update(['status' => $next]);
            $task->exportSlip->update(['status' => $next]);
            $task->deliveryRequests()->update(['status' => $next]);
            if (Schema::hasTable('shipments')) {
                Shipment::query()->whereIn('delivery_request_id', $task->deliveryRequests()->pluck('id'))
                    ->whereNotIn('status', ['cancel', 'cancelled', 'delivered', 'returned', 'partially_delivered'])->update(['status' => $next]);
            }
            VnPackage::query()->whereIn('id', $ids)->update($action === 'return'
                ? ['delivery_status' => 'returned', 'inspection_status' => VnPackage::STATUS_PENDING]
                : ['delivery_status' => 'delivery_failed']);
            $case->update([$action === 'failure' ? 'failed_at' : 'returned_at' => now()]);
            $this->audit($case, $action, ['task_id' => $task->id, 'package_ids' => $ids->all(), 'evidence' => $evidence]);

            return $case;
        }, 3);
    }

    public function cancelRequest(int $voucherId, int $customerId): PaymentCollectionAuthorization
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        return DB::transaction(function () use ($voucherId, $customerId) {
            $voucher = PaymentVoucher::query()->where('customer_id', $customerId)->lockForUpdate()->findOrFail($voucherId);
            $case = $this->lockedCase($voucher);
            $inherited = (bool) $voucher->deliveryRequest?->checkout_selection;
            if ($inherited && ! $this->canCancelCheckoutCod($voucher, $case)) {
                throw new HttpException(409, 'COD đã được xử lý. Liên hệ nhân viên để đổi phương thức.');
            }
            if (! $inherited && $case->status !== 'requested') {
                throw new HttpException(409, 'Chỉ hủy yêu cầu đang chờ duyệt.');
            }
            $case->forceFill(['status' => 'revoked', 'revoked_at' => now(),
                ...($case->vip_cod_snapshot ? ['vip_cod_released_at' => now()] : []),
                ...($inherited ? ['decision_reason' => self::CUSTOMER_COD_CANCELLED] : []),
            ])->save();
            $this->audit($case, 'customer_cancel', ['customer_actor' => $customerId]);

            return $case;
        }, 3);
    }

    private function canCancelCheckoutCod(PaymentVoucher $voucher, PaymentCollectionAuthorization $case): bool
    {
        return $voucher->deliveryRequest?->checkout_method === 'cod' && $case->method === 'cod'
            && in_array($case->status, ['requested', 'approved'], true)
            && in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)
            && $this->remaining($voucher) > 0 && ! $case->shipping_task_id && ! $case->handed_over_at;
    }

    public function checkoutCodPaymentFallback(PaymentVoucher $voucher, ?PaymentCollectionAuthorization $case): bool
    {
        return $voucher->deliveryRequest?->checkout_method === 'cod' && $case
            && in_array($case->status, ['revoked', 'rejected'], true) && ! $case->shipping_task_id && ! $case->handed_over_at
            && ! GhnStagingDispatch::paymentHeld($voucher->id);
    }

    public function present(PaymentVoucher $voucher, ?PaymentCollectionAuthorization $case, bool $customerView = false): array
    {
        $remaining = $this->remaining($voucher);
        $methods = $this->options($voucher);
        $history = $case ? $this->history($case, $customerView) : [];
        $recheck = $case && $this->canRecheckCheckout($voucher, $case);
        $blockReasons = $case ? $this->codBlockReasons($voucher, $case) : [];
        $blockReason = $blockReasons[0] ?? null;

        return [
            'voucher_id' => (string) $voucher->id,
            'voucher_code' => $voucher->voucher_code,
            'customer_name' => $voucher->customer?->name,
            'payment_status' => $voucher->status,
            'remaining_vnd' => (float) $voucher->remaining_amount,
            'available_methods' => $methods,
            'checkout_method' => $voucher->deliveryRequest?->checkout_method,
            'can_recheck_checkout' => $recheck,
            'cod_block_reason' => $blockReason,
            'cod_block_reasons' => $blockReasons,
            'history' => $history,
            'vip_cod' => $case && $this->usesVipCod($voucher, $case->method)
                ? $this->vipCod->assess((int) $voucher->customer_id, $voucher, requireCarrier: ! $this->usesInternalCod($voucher, $case->method))
                : ($case?->method === 'cod' && $voucher->deliveryRequest?->checkout_method === 'cod' && $this->vipCod->installed()
                    ? $this->vipCod->assess((int) $voucher->customer_id, $voucher, forCheckout: true) : null),
            ...($customerView ? [
                'vip_cod_prepayment_vnd' => $case?->status === 'requested' ? $this->vipCod->prepaymentAmount($voucher) : 0,
                'delivery_method' => $voucher->deliveryRequest?->delivery_method,
                'can_cancel_checkout_cod' => $case && $this->canCancelCheckoutCod($voucher, $case),
                'can_pay_checkout_cod_directly' => $this->checkoutCodPaymentFallback($voucher, $case),
                'pickup_warehouse' => $voucher->deliveryRequest?->checkout_selection['warehouse'] ?? null,
                'postpaid_term_days' => in_array('postpaid', $methods, true)
                    ? (int) DB::table('customer_collection_policies')->where('customer_id', $voucher->customer_id)->value('payment_term_days')
                    : null,
            ] : []),
            'authorization' => $case ? [
                'method' => $case->method, 'status' => $case->status,
                'vip_cod_approval' => $case->vip_cod_snapshot,
                'vip_cod_released_at' => $case->vip_cod_released_at?->toIso8601String(),
                'requested_vnd' => (int) $case->requested_vnd, 'approved_vnd' => $case->approved_vnd,
                'approved_by' => $case->approved_by, 'approved_at' => $case->approved_at?->toIso8601String(),
                'payment_term_days' => $case->payment_term_days,
                'decision_reason' => $recheck && $case->status === 'requested' ? $blockReason : $case->decision_reason,
                'approval_expires_at' => $case->approval_expires_at?->toIso8601String(),
                'approval_expired' => (bool) $case->approval_expires_at?->isPast(),
                'shipping_task_id' => $case->shipping_task_id, 'handed_over_at' => $case->handed_over_at?->toIso8601String(),
                'delivered_at' => $case->delivered_at?->toIso8601String(),
                'failed_at' => $case->failed_at?->toIso8601String(),
                'returned_at' => $case->returned_at?->toIso8601String(),
                'receipt_confirmed_at' => $case->receipt_confirmed_at?->toIso8601String(),
                'due_at' => $case->due_at?->toIso8601String(), 'overdue' => $remaining > 0 && (bool) $case->due_at?->isPast(),
                'pickup_code' => $customerView && $case->approval_expires_at?->isFuture() ? $case->pickup_code : null,
            ] : null,
        ];
    }

    public function carrierAvailable(): bool
    {
        return GhnStagingEnvironment::enabled() && Schema::hasTable('ghn_staging_dispatches');
    }

    public function usesInternalCod(PaymentVoucher $voucher, string $method): bool
    {
        return $method === 'cod' && $voucher->deliveryRequest?->checkout_method === 'cod'
            && ($this->vipCod->enabled() || $this->hasScopedCheckoutApproval($voucher, $method));
    }

    public function usesVipCod(PaymentVoucher $voucher, string $method): bool
    {
        return in_array($method, VipCodPolicy::METHODS, true)
            && ($this->vipCod->enabled() || $this->hasScopedCheckoutApproval($voucher, $method));
    }

    public function voucherMethodEnabled(PaymentVoucher $voucher, string $method): bool
    {
        return $this->enabled($method) || $this->hasScopedCheckoutApproval($voucher, $method);
    }

    private function hasScopedCheckoutApproval(PaymentVoucher $voucher, string $method): bool
    {
        $accounts = config('payment_collection.checkout_cod_approval_accounts', []);

        return $accounts !== [] && $method === 'cod' && $voucher->deliveryRequest?->checkout_method === 'cod'
            && in_array((string) $voucher->customer?->account?->id, $accounts, true);
    }

    public function codBlockReason(PaymentVoucher $voucher, PaymentCollectionAuthorization $case): ?string
    {
        return $this->codBlockReasons($voucher, $case)[0] ?? null;
    }

    public function codBlockReasons(PaymentVoucher $voucher, PaymentCollectionAuthorization $case): array
    {
        if (! $this->canRecheckCheckout($voucher, $case) || $case->shipping_task_id || $case->handed_over_at
            || $case->method !== 'cod' || $voucher->deliveryRequest?->checkout_method !== 'cod') {
            return [];
        }
        $reasons = [];
        try {
            $this->assertPolicy($voucher, $case->method, $this->remaining($voucher));
        } catch (HttpException $error) {
            $reasons[] = $error->getMessage();
        }
        try {
            $this->assertPackagesEligible($voucher, lock: false);
        } catch (HttpException $error) {
            $reasons[] = $error->getMessage();
        }
        if ($this->usesVipCod($voucher, $case->method) || ! $this->carrierAvailable()) {
            $assessment = $this->vipCod->assess((int) $voucher->customer_id, $voucher, requireCarrier: false);
            array_push($reasons, ...$assessment['reasons']);
            if ($assessment['max_cod_vnd'] > 0 && $assessment['required_prepayment_vnd'] > 0) {
                $reasons[] = 'Thanh toán trước tối thiểu '.number_format($assessment['required_prepayment_vnd'], 0, ',', '.').' đ để đáp ứng hạn mức COD.';
            } elseif ($assessment['max_cod_vnd'] === 0 && $assessment['limit_vnd'] > 0 && $assessment['shipment_limit_vnd'] > 0) {
                $reasons[] = 'Hạn mức COD khả dụng đã hết.';
            }
        }
        if (! $this->vipCod->validRecipientPhone($voucher->deliveryRequest?->address?->receiver_phone)) {
            $reasons[] = 'Số điện thoại người nhận không hợp lệ.';
        }

        return array_values(array_unique($reasons));
    }

    private function history(PaymentCollectionAuthorization $case, bool $customerView): array
    {
        $events = AuditLog::query()->where('entity_type', 'PaymentCollectionAuthorization')->where('entity_id', $case->id);
        if ($customerView) {
            $requestId = (clone $events)->where('action', 'payment_collection_request')->max('id');
            $events->whereIn('action', [
                'payment_collection_request', 'payment_collection_approve', 'payment_collection_reject',
                'payment_collection_revoke', 'payment_collection_customer_cancel', 'payment_collection_dispatch_reserved',
                'payment_collection_dispatch_released', 'payment_collection_dispatch_handover',
                'payment_collection_dispatch_delivered', 'payment_collection_pickup_handover',
                'payment_collection_failure', 'payment_collection_return', 'payment_collection_confirm_receipt',
            ])->when($requestId, fn ($query) => $query->where('id', '>=', $requestId));
        } else {
            $events->with('user:id,name');
        }

        return $events->latest('id')->limit(30)->get()->map(fn (AuditLog $event) => [
            'id' => (string) $event->id,
            'action' => str_replace('payment_collection_', '', $event->action),
            'time' => $event->created_at?->toIso8601String(),
            ...(! $customerView ? ['actor' => match (true) {
                ($event->after_data['source'] ?? null) === 'purchase_checkout' => 'Hệ thống',
                isset($event->after_data['customer_actor']) => 'Khách hàng',
                default => $event->user?->name,
            }] : []),
        ])->all();
    }

    private function assertRequestEligible(PaymentVoucher $voucher, string $method, bool $lock = true, bool $requireCapacity = true): ?array
    {
        $amount = $this->remaining($voucher);
        $policy = $this->assertPolicy($voucher, $method, $amount);
        $this->assertPackagesEligible($voucher, $lock);
        if ($method === 'postpaid') {
            $this->assertCreditAvailable((int) $voucher->customer_id, $amount, (int) $policy->credit_limit_vnd, lock: false);
        }

        return $this->usesVipCod($voucher, $method)
            ? $this->vipCod->authorize($voucher, $amount, $lock, $requireCapacity, requireCarrier: ! $this->usesInternalCod($voucher, $method)) : null;
    }

    public function audit(PaymentCollectionAuthorization $case, string $action, array $details = []): void
    {
        AuditLog::query()->create([
            'user_id' => isset($details['customer_actor']) || ($details['source'] ?? null) === 'purchase_checkout' ? null : Auth::id(),
            'action' => "payment_collection_{$action}",
            'entity_type' => 'PaymentCollectionAuthorization', 'entity_id' => $case->id,
            'after_data' => ['voucher_id' => $case->payment_voucher_id, 'method' => $case->method, 'status' => $case->status] + $details,
            'created_at' => now(),
        ]);
    }

    private function assertPolicy(PaymentVoucher $voucher, string $method, int $amount): ?object
    {
        $paidPickup = $method === 'pickup' && $voucher->status === PaymentVoucher::STATUS_PAID && $amount === 0;
        $enabled = $this->voucherMethodEnabled($voucher, $method);
        if ($method === 'cod' && ! $enabled && $voucher->deliveryRequest?->checkout_method === 'cod') {
            throw new HttpException(422, 'Chính sách duyệt COD đang tắt. Cần bật chính sách trước khi kiểm tra lại.');
        }
        if (! $enabled || $voucher->isDeposit()
            || (! $paidPickup && ($amount <= 0 || ! in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)))) {
            throw new HttpException(422, 'Phương án thu tiền không áp dụng cho phiếu này.');
        }
        $request = $voucher->deliveryRequest;
        if (! $request || $request->shipping_task_id
            || $request->status !== ($paidPickup ? DeliveryRequest::STATUS_READY_TO_SHIP : DeliveryRequest::STATUS_AWAITING_PAYMENT)
            || $request->delivery_method !== ($method === 'pickup' ? DeliveryRequest::METHOD_PICKUP : DeliveryRequest::METHOD_DELIVERY)) {
            throw new HttpException(422, 'Hình thức giao nhận không đáp ứng chính sách thu tiền.');
        }
        $policy = DB::table('customer_collection_policies')->where('customer_id', $voucher->customer_id)->first();
        if ($method !== 'pickup' && (! $request->address || (int) $request->address->district_code <= 0
            || trim((string) $request->address->ward_code) === '' || strtolower((string) $request->preferred_carrier) !== 'ghn')) {
            throw new HttpException(422, 'Cần địa chỉ hợp lệ và hãng vận chuyển được hỗ trợ.');
        }
        if ($method === 'postpaid' && (! $policy || $amount > $policy->credit_limit_vnd || $policy->payment_term_days <= 0)) {
            throw new HttpException(422, 'Khách hàng chưa được cấp hạn mức hoặc vượt hạn mức trả sau.');
        }
        if (in_array($method, ['cod', 'deposit_cod'], true)) {
            abort_unless($this->vipCod->validRecipientPhone($request->address?->receiver_phone), 422, 'Số điện thoại người nhận không hợp lệ.');
            if (! $this->usesInternalCod($voucher, $method) && ! $this->carrierAvailable()) {
                if ($method === 'cod' && $request->checkout_method === 'cod' && ! $this->vipCod->enabled()) {
                    throw new HttpException(422, 'Chính sách duyệt COD theo hạng đang tắt.');
                }
                throw new HttpException(422, 'Luồng giao nhận COD chưa khả dụng.');
            }
            abort_unless($this->hasCustomerCodAccess((int) $voucher->customer_id), 422, 'Tài khoản chưa được cấp quyền COD hoặc đang bị khóa.');
            abort_if(! $this->usesVipCod($voucher, $method) && $amount > $this->codLimit(), 422, 'Số tiền còn phải thu vượt hạn mức COD.');
            abort_if($method === 'deposit_cod' && (float) $voucher->deposit_applied <= 0, 422, 'Phiếu chưa áp dụng khoản đặt cọc để dùng COD kết hợp.');
            if (! $this->usesVipCod($voucher, $method) && PaymentCollectionAuthorization::query()->where('customer_id', $voucher->customer_id)
                ->where('payment_voucher_id', '!=', $voucher->id)->whereIn('method', ['cod', 'deposit_cod'])->where('status', 'approved')
                ->where(fn ($query) => $query->where('approval_expires_at', '>', now())->orWhereNotNull('shipping_task_id'))
                ->whereHas('voucher', fn ($query) => $query->whereRaw(PaymentVoucher::remainingSql().' > 0'))->exists()) {
                throw new HttpException(422, 'Khách hàng còn yêu cầu thu hộ chưa xử lý.');
            }
        }

        return $policy;
    }

    public function canTakeVipCodPrepayment(PaymentVoucher $voucher, string $method, bool $lock): bool
    {
        try {
            $this->assertPolicy($voucher, $method, $this->remaining($voucher));
            $this->assertPackagesEligible($voucher, $lock);

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    private function assertCreditAvailable(int $customerId, int $amount, int $limit, bool $lock = true): void
    {
        $commitments = PaymentCollectionAuthorization::query()->where('customer_id', $customerId)
            ->where('method', 'postpaid')->where('status', 'approved')
            ->where(fn ($query) => $query->whereNotNull('shipping_task_id')->orWhereNull('returned_at'))
            ->where(fn ($query) => $query->where('approval_expires_at', '>', now())->orWhereNotNull('shipping_task_id')->orWhereNotNull('due_at'))
            ->with('voucher')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($commitments->contains(fn ($case) => $case->due_at?->isPast() && $this->remaining($case->voucher) > 0)
            || $commitments->sum(fn ($case) => min((int) $case->approved_vnd, $this->remaining($case->voucher))) + $amount > $limit) {
            throw new HttpException(422, 'Hạn mức khả dụng không đủ hoặc khách hàng có khoản trả sau quá hạn.');
        }
    }

    public function assertPackagesEligible(PaymentVoucher $voucher, bool $lock = true): Collection
    {
        $packages = VnPackage::query()->where('payment_voucher_id', $voucher->id)->when($lock, fn ($query) => $query->lockForUpdate())->get();
        if ($packages->isEmpty() || $packages->contains(fn ($package) => ! $package->received_at
            || $package->inspection_status !== VnPackage::STATUS_INSPECTED
            || ! in_array($package->error_resolution_status, [null, 'resolved'], true)
            || ! in_array($package->delivery_status, ['waiting_payment', 'ready_for_delivery'], true)
            || $package->exportItem()->exists())) {
            throw new HttpException(422, 'Phiếu có kiện chưa nhập kho, còn ngoại lệ hoặc đã được xuất.');
        }

        return $packages;
    }

    private function remaining(PaymentVoucher $voucher): int
    {
        return (int) $voucher->remaining_amount;
    }

    private function lockedCase(PaymentVoucher $voucher): PaymentCollectionAuthorization
    {
        return PaymentCollectionAuthorization::query()->where('payment_voucher_id', $voucher->id)->lockForUpdate()->firstOrFail();
    }

    private function authorize(string $permission): void
    {
        $this->permissions->authorize(Auth::user(), $permission);
    }
}
