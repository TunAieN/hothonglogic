<?php

namespace App\Services\Payments;

use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Models\VipTier;
use App\Services\Shipping\GhnClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class VipCodPolicy
{
    public const METHODS = ['cod', 'deposit_cod'];

    public function enabled(): bool
    {
        return config('payment_collection.vip_cod') === true;
    }

    public function installed(): bool
    {
        return Schema::hasColumn('payment_collection_authorizations', 'vip_cod_snapshot');
    }

    public function carrierLimit(): int
    {
        if (config('services.ghn.mode') === 'test') {
            return max(0, min(GhnClient::MAX_COD_VND, (int) config('payment_collection.vip_cod_staging_limit_vnd')));
        }

        return max(0, min(50_000_000, (int) config('payment_collection.vip_cod_carrier_limit_vnd'),
            (int) config('payment_collection.cod_limit_vnd')));
    }

    public function validRecipientPhone(?string $phone): bool
    {
        return preg_match('/^(?:\+?84|0)[0-9]{9,10}$/D', trim((string) $phone)) === 1;
    }

    // Call with a locking read inside the voucher transaction before increasing exposure.
    public function assess(int $customerId, ?PaymentVoucher $voucher = null, bool $lock = false, bool $forCheckout = false, bool $requireCarrier = true): array
    {
        $result = [
            'tier' => null, 'limit_vnd' => 0, 'shipment_limit_vnd' => 0, 'exposure_vnd' => 0,
            'tier_limit_vnd' => 0, 'tier_shipment_limit_vnd' => 0, 'tier_active' => false,
            'available_vnd' => 0, 'max_cod_vnd' => 0, 'required_prepayment_vnd' => 0,
            'reason' => null, 'reasons' => [],
        ];
        if (! $this->installed()) {
            $reason = 'Chưa cài đặt dữ liệu chính sách COD theo hạng.';

            return [...$result, 'reason' => $reason, 'reasons' => [$reason]];
        }

        $customer = Customer::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($customerId);
        $policy = DB::table('customer_collection_policies')->where('customer_id', $customerId)
            ->when($lock, fn ($query) => $query->sharedLock())->first();
        $tier = VipTier::query()->when($lock, fn ($query) => $query->sharedLock())->find($customer->vip_tier_id);
        $carrier = $this->carrierLimit();
        $effective = $tier?->cod_effective_at;
        $exception = $policy?->cod_exception_until && Carbon::parse($policy->cod_exception_until)->isFuture()
            ? (int) $policy->cod_exception_vnd : null;
        $limit = $exception ?? (int) $tier?->cod_total_limit_vnd;
        $perShipment = (int) $tier?->cod_shipment_limit_vnd;
        if (! $forCheckout && $requireCarrier) {
            $limit = min($carrier, $limit);
            $perShipment = min($carrier, $perShipment);
        }
        $commitments = $this->activeExposureQuery()->where('customer_id', $customerId)
            ->when($voucher, fn ($query) => $query->where('payment_voucher_id', '!=', $voucher->id))
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['approved_vnd']);
        $exposure = (int) $commitments->sum('approved_vnd');
        $available = max(0, $limit - $exposure);
        $maxCod = min($available, $perShipment);
        $overdue = PaymentCollectionAuthorization::query()->where('customer_id', $customerId)
            ->where('method', 'postpaid')->where('status', 'approved')->whereNull('returned_at')
            ->where('due_at', '<', now())->whereHas('voucher', fn ($query) => $query->whereRaw(PaymentVoucher::REMAINING_VND_SQL.' > 0'))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['id']) !== null;
        $tierUnavailable = ! $tier?->is_active || (($forCheckout || ! $requireCarrier) && ($limit <= 0 || $perShipment <= 0))
            || (! $forCheckout && (! $tier->cod_enabled || ! $effective || Carbon::parse($effective)->isFuture()));
        $reasons = array_values(array_filter([
            $customer->status !== 'active' || ! $policy?->cod_allowed ? 'Tài khoản bị hạn chế hoặc chưa được cấp quyền COD.' : null,
            $tierUnavailable ? 'Hạng VIP chưa có chính sách COD đang hiệu lực.' : null,
            ! $forCheckout && $customer->account?->status !== 'active' ? 'Cần tài khoản khách hàng đang hoạt động.' : null,
            $overdue ? 'Khách hàng còn khoản trả sau quá hạn.' : null,
            ! $forCheckout && $requireCarrier && $carrier <= 0 ? 'Chưa xác minh giới hạn COD của hãng vận chuyển.' : null,
            ...($voucher ? $this->orderBlockReasons($voucher, $lock) : []),
        ]));

        return [
            'tier' => $tier?->name, 'tier_id' => $tier?->id, 'limit_vnd' => $limit, 'shipment_limit_vnd' => $perShipment,
            'tier_limit_vnd' => (int) $tier?->cod_total_limit_vnd, 'tier_shipment_limit_vnd' => (int) $tier?->cod_shipment_limit_vnd,
            'tier_active' => (bool) $tier?->is_active,
            'exposure_vnd' => $exposure, 'available_vnd' => $available, 'max_cod_vnd' => $maxCod,
            'required_prepayment_vnd' => max(0, (int) $voucher?->remaining_amount - $maxCod),
            'reason' => $reasons[0] ?? null, 'reasons' => $reasons, 'carrier_limit_vnd' => $carrier, 'exception_vnd' => $exception,
            'effective_at' => $effective, 'assessed_at' => now()->toIso8601String(),
        ];
    }

    public function activeExposureQuery(): Builder
    {
        return PaymentCollectionAuthorization::query()
            ->whereIn('method', self::METHODS)->where('status', 'approved')->whereNull('vip_cod_released_at')
            ->whereNull('returned_at')->where(fn ($query) => $query->whereNotNull('shipping_task_id')
            ->orWhereNotNull('handed_over_at')->orWhere('approval_expires_at', '>', now()));
    }

    private function orderBlockReasons(PaymentVoucher $voucher, bool $lock): array
    {
        // Shipping vouchers associate their purchase orders through the package rows.
        $orderIds = $voucher->packages()->pluck('order_id')->unique();
        if ($orderIds->isEmpty() && $voucher->order_id) {
            $orderIds->push($voucher->order_id);
        }
        $orders = Order::query()->whereKey($orderIds->filter()->values()->all())
            ->with('depositPolicySnapshot.riskPolicy')->when($lock, fn ($query) => $query->sharedLock())->get();
        if ($orders->isEmpty() || $orders->count() !== $orderIds->count()
            || $orders->contains(fn (Order $order) => (int) $order->customer_id !== (int) $voucher->customer_id)) {
            return ['Chưa xác minh được đơn mua hộ của các kiện trên phiếu.'];
        }
        $reasons = [];
        if ($orders->contains(fn (Order $order) => (int) $order->deposit_remaining_amount_vnd > 0
            || (int) $order->deposit_amount_vnd > (int) $order->deposit_paid_amount_vnd)) {
            $reasons[] = 'Cần xác minh và thanh toán đủ tiền đặt cọc của đơn.';
        }
        if ($orders->contains(fn (Order $order) => $order->depositPolicySnapshot?->riskPolicy?->requires_manager_approval
            && ! $order->depositPolicySnapshot->approved_at)) {
            $reasons[] = 'Đơn đang chờ phê duyệt rủi ro.';
        }

        return $reasons;
    }

    public function authorize(PaymentVoucher $voucher, int $amount, bool $lock, bool $requireCapacity = true, bool $requireCarrier = true): array
    {
        $assessment = $this->assess((int) $voucher->customer_id, $voucher, $lock, requireCarrier: $requireCarrier);
        if ($assessment['reason']) {
            throw new HttpException(422, $assessment['reason']);
        }
        $required = $assessment['required_prepayment_vnd'];
        if ($requireCapacity && $amount > $assessment['max_cod_vnd']) {
            throw new HttpException(422, 'Thanh toán trước tối thiểu '.number_format($required, 0, ',', '.').' đ để đáp ứng hạn mức COD.');
        }

        return $assessment + ($requireCapacity ? ['approved_vnd' => $amount] : []);
    }

    public function prepaymentAmount(PaymentVoucher $voucher, bool $lock = false): int
    {
        if (! $this->installed() || $voucher->voucher_type === 'deposit'
            || ! in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)) {
            return 0;
        }
        $case = $voucher->collectionAuthorization()->getQuery()
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $case || ! in_array($case->method, self::METHODS, true) || $case->status !== 'requested'
            || $case->shipping_task_id || $case->handed_over_at) {
            return 0;
        }
        $collection = app(PaymentCollectionService::class);
        if (! $collection->usesVipCod($voucher, $case->method) || ! $collection->canTakeVipCodPrepayment($voucher, $case->method, $lock)) {
            return 0;
        }
        $assessment = $this->assess((int) $voucher->customer_id, $voucher, $lock,
            requireCarrier: ! $collection->usesInternalCod($voucher, $case->method));

        return ! $assessment['reason'] && $assessment['max_cod_vnd'] > 0 ? $assessment['required_prepayment_vnd'] : 0;
    }
}
