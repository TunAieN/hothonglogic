<?php

namespace App\Services\Payments;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerBalanceLedger;
use App\Models\CustomerPaymentIntent;
use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\OrderDepositPolicySnapshot;
use App\Models\PaymentAccount;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Models\PaymentVoucherPackage;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Models\VnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Customers\CustomerAddressService;
use App\Services\Delivery\DeliveryRequestService;
use App\Services\Orders\ChinaPurchaseShipping;
use App\Services\Orders\CrossBorderShipping;
use App\Services\Orders\OrderDepositPolicyService;
use App\Services\Orders\OrderPricingService;
use App\Services\Orders\PurchaseCheckout;
use App\Services\Shipping\CrossBorderRetailQuote;
use App\Services\Shipping\CrossBorderTierPricing;
use App\Services\Shipping\GhnInsuranceValueService;
use App\Services\Shipping\GhnService;
use App\Services\Shipping\ShippingRateService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PaymentVoucherService
{
    public function __construct(
        private readonly ShippingRateService $shippingRateService,
        private readonly DeliveryRequestService $deliveryRequestService,
        private readonly GhnService $ghnService,
        private readonly CustomerAddressService $customerAddressService,
        private readonly GhnInsuranceValueService $ghnInsuranceValueService,
        private readonly CustomerLedgerService $ledger,
        private readonly DepositPaymentAutomationService $depositAutomation,
    ) {}

    public function eligiblePackages(array $filter = [])
    {
        return VnPackage::query()
            ->with(['receipt.warehouse', 'cnPackage.order.customer', 'cnPackage.orderTracking'])
            ->whereNotNull('received_at')
            ->where('inspection_status', VnPackage::STATUS_INSPECTED)
            ->where(function ($query) {
                $query->whereNull('payment_status')
                    ->orWhere('payment_status', 'unpaid');
            })
            ->whereNull('payment_voucher_id')
            ->whereNotIn('id', PaymentVoucherPackage::query()
                ->select('vn_package_id')
                ->whereHas('voucher', fn ($voucherQuery) => $voucherQuery->where('status', '<>', PaymentVoucher::STATUS_CANCELLED)))
            ->when($filter['customer_id'] ?? null, fn ($query, $customerId) => $query->whereHas('cnPackage.order', fn ($orderQuery) => $orderQuery->where('customer_id', $customerId)))
            ->when($filter['search'] ?? null, function ($query, $search) {
                $term = '%'.trim((string) $search).'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('tracking_number_snapshot', 'like', $term)
                        ->orWhere('order_code_snapshot', 'like', $term)
                        ->orWhere('customer_name_snapshot', 'like', $term);
                });
            })
            ->orderByDesc('received_at');
    }

    public function preview(array $input): array
    {
        $packageIds = $this->normalizeIds($input['package_ids'] ?? []);
        if ($packageIds === []) {
            throw new HttpException(422, 'Vui lòng chọn ít nhất một vận đơn.');
        }

        $packages = VnPackage::query()
            ->with(['receipt.warehouse', 'cnPackage.order.customer'])
            ->whereIn('id', $packageIds)
            ->get();

        if ($packages->count() !== count($packageIds)) {
            throw new HttpException(422, 'Có vận đơn không tồn tại.');
        }

        $this->assertPackagesEligible($packages);
        PurchaseCheckout::forPackages($packages);
        $surcharges = $this->normalizeSurcharges($input['surcharges'] ?? []);

        return $this->buildVoucherPreview($packages, $surcharges, $this->normalizeDeliveryFee($input));
    }

    public function notifyPickupWarehouseChange(array $packageIds): void
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->ensurePermission('payment_vouchers.create');
        $packageIds = $this->normalizeIds($packageIds);
        abort_if($packageIds === [], 422, 'Chọn kiện cần xác nhận lại kho.');

        DB::transaction(function () use ($packageIds) {
            $packages = $this->eligiblePackages()->whereKey($packageIds)->get();
            abort_unless($packages->count() === count($packageIds), 422, 'Có kiện không còn đủ điều kiện lập phiếu.');
            $orderIds = $packages->map(fn ($package) => $package->cnPackage?->order_id)->unique();
            $warehouseIds = $packages->map(fn ($package) => $package->receipt?->vn_warehouse_id)->unique();
            abort_unless($orderIds->count() === 1 && $orderIds->first() && $warehouseIds->count() === 1 && $warehouseIds->first(), 422, 'Chỉ gửi xác nhận cho một đơn và một kho thực tế mỗi lần.');
            $order = Order::query()->findOrFail($orderIds->first());
            Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $request = $order->deliveryRequest()->first();
            $choice = $request?->checkout_selection;
            $warehouse = PurchaseCheckout::warehouses()->find($warehouseIds->first());
            abort_unless($warehouse && $choice && $request->delivery_method === DeliveryRequest::METHOD_PICKUP
                && app(PurchaseCheckout::class)->editable($order, $request)
                && ((int) $choice['warehouse']['id'] !== (int) $warehouse->id || $choice['warehouse']['address'] !== $warehouse->address),
                422, 'Đơn chưa có thay đổi kho cần khách xác nhận hoặc đã có phiếu.');
            $notification = app(CustomerNotificationService::class)->pickupWarehouseConfirmation($order, $warehouse->only(['id', 'name', 'address']), $choice['version']);
            if ($notification->wasRecentlyCreated) {
                $this->audit('request_pickup_warehouse_confirmation', $order, null, ['warehouse_id' => $warehouse->id, 'checkout_version' => $choice['version']]);
            }
        }, 3);
    }

    public function createDepositVoucher(
        int|string $orderId,
        mixed $depositPercent = null,
        bool $enforcePermission = true,
    ): PaymentVoucher {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        if ($enforcePermission) {
            $this->ensurePermission('payment_vouchers.create');
        }

        // Resolve the mutex key before opening a new repeatable-read transaction;
        // a pre-lock consistent read would retain a stale invoice snapshot.
        $customerId = Order::query()->whereKey($orderId)->value('customer_id');

        return DB::transaction(function () use ($orderId, $depositPercent, $customerId) {
            // Serialize deposit creation/replays with webhook, wallet and support
            // money writers before taking either the order or voucher lock.
            Customer::query()->lockForUpdate()->findOrFail($customerId);
            $order = Order::query()->with(['items', 'customer'])->lockForUpdate()->findOrFail($orderId);
            abort_if($order->service_order_kind === 'consignment', 422, 'Đơn ký gửi chỉ đặt cọc vận chuyển sau khi nhận đủ; không tạo cọc tiền hàng.');
            abort_unless($order->customer_id === $customerId, 409, 'Khách hàng của đơn đã thay đổi. Vui lòng tải lại.');
            if (! in_array((string) $order->status, ['pending', 'awaiting_deposit'], true)) {
                throw new HttpException(422, 'Đơn hàng chưa ở trạng thái có thể tạo yêu cầu đặt cọc.');
            }

            $existing = PaymentVoucher::query()
                ->where('voucher_type', 'deposit')
                ->where('order_id', $order->id)
                ->whereIn('status', [
                    PaymentVoucher::STATUS_WAITING_PAYMENT,
                    PaymentVoucher::STATUS_PARTIAL_PAID,
                    PaymentVoucher::STATUS_PAID,
                ])
                ->whereNull('cancelled_at')
                ->lockForUpdate()
                ->latest('id')
                ->first();
            if ($existing) {
                $this->syncOrderDepositSnapshot($order, $existing);

                return $existing->fresh($this->voucherRelations());
            }

            if (Schema::hasTable('order_deposit_policy_snapshots')) {
                $snapshot = OrderDepositPolicySnapshot::query()->where('order_id', $order->id)->lockForUpdate()->first();
                if ($snapshot) {
                    if ($snapshot->deposit_waived) {
                        throw new HttpException(422, 'Đơn hàng đã được phê duyệt không đặt cọc.');
                    }
                    $depositPercent = $snapshot->final_percent;
                } else {
                    $depositPercent = $order->deposit_percent ?? $depositPercent;
                }
            }

            $percent = round((float) ($depositPercent ?? 70), 2);
            if ($percent <= 0 || $percent > 100) {
                throw new HttpException(422, 'Tỷ lệ đặt cọc phải lớn hơn 0 và không vượt quá 100%.');
            }

            /** @var OrderPricingService $pricing */
            $pricing = app(OrderPricingService::class);
            $lockedOrder = $order->exchange_rate_locked_at ? $order->fresh('items') : $pricing->lockExchangeRateForOrder($order);
            $baseAmountCny = (string) $lockedOrder->product_total_cny;
            $baseAmountVnd = (int) $lockedOrder->product_total_vnd;
            if ($baseAmountVnd <= 0 || ! $lockedOrder->exchange_rate_locked_at) {
                throw new HttpException(422, 'Chưa thể tạo yêu cầu đặt cọc vì chưa xác định được số tiền VND.');
            }

            $depositAmount = (int) round($baseAmountVnd * $percent / 100);
            if ($depositAmount <= 0) {
                throw new HttpException(422, 'Số tiền đặt cọc phải lớn hơn 0.');
            }

            $paymentAccount = $this->defaultPaymentAccount();
            if (! $paymentAccount) {
                throw new HttpException(422, 'Chưa cấu hình tài khoản nhận tiền mặc định.');
            }

            $voucherCode = $this->nextCode('DC', 'payment_vouchers', 'voucher_code');
            $voucher = PaymentVoucher::query()->create([
                'voucher_code' => $voucherCode,
                'voucher_type' => 'deposit',
                'order_id' => $lockedOrder->id,
                'customer_id' => $lockedOrder->customer_id,
                'created_by' => Auth::id(),
                'payment_method_expected' => 'bank_transfer',
                'payment_account_id' => $paymentAccount->id,
                'bank_name_snapshot' => $paymentAccount->bank_name,
                'bank_code_snapshot' => $paymentAccount->bank_code,
                'bank_account_number_snapshot' => $paymentAccount->account_number,
                'bank_account_holder_snapshot' => $paymentAccount->account_holder,
                'bank_branch_name_snapshot' => $paymentAccount->branch_name,
                'exchange_rate' => $lockedOrder->exchange_rate,
                'currency' => 'VND',
                'transfer_content' => 'COC '.$lockedOrder->order_code,
                'status' => PaymentVoucher::STATUS_WAITING_PAYMENT,
                'subtotal' => $depositAmount,
                'discount_amount' => 0,
                'total_amount' => $depositAmount,
                'paid_amount' => 0,
                'note' => 'Deposit for order '.$lockedOrder->order_code,
            ]);

            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => 'deposit',
                'description' => 'Tiền đặt cọc đơn hàng '.$lockedOrder->order_code,
                'quantity' => 1,
                'unit_price' => $depositAmount,
                'amount' => $depositAmount,
                'reference_type' => 'Order',
                'reference_id' => $lockedOrder->id,
                'metadata' => [
                    'amount_cny' => number_format((float) $baseAmountCny, 2, '.', ''),
                    'base_amount_vnd' => $baseAmountVnd,
                    'exchange_rate' => (string) $lockedOrder->exchange_rate,
                    'deposit_percent' => number_format($percent, 2, '.', ''),
                ],
            ]);

            $this->syncLegacyColumns($voucher, [
                'base_amount_cny' => $baseAmountCny,
                'base_amount_vnd' => $baseAmountVnd,
                'deposit_percent' => $percent,
                'deposit_applied' => 0,
                'customer_credit_applied' => 0,
                'payment_method' => 'bank_transfer',
                'paid_at' => null,
                'remaining_amount' => $depositAmount,
            ]);

            app(\App\Services\Finance\PaymentAllocationService::class)->initialize($voucher);
            $this->depositAutomation->prepare($voucher);
            $voucher->refresh();
            $this->syncOrderDepositSnapshot($lockedOrder, $voucher);
            app(OrderDepositPolicyService::class)->markVoucherIssued($lockedOrder);

            $this->audit('create_deposit_payment_voucher', $voucher, null, $voucher->toArray());

            return $voucher->fresh($this->voucherRelations());
        });
    }

    public function confirmDepositPayment(int|string $orderId, array $input, bool $enforcePermission = true): Order
    {
        if (! $enforcePermission) {
            return $this->writeDepositPayment($orderId, $input, false);
        }
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->ensurePermission('payments.confirm');

        $customerId = Order::query()->whereKey($orderId)->value('customer_id');
        return DB::transaction(function () use ($orderId, $input, $customerId) {
            Customer::query()->lockForUpdate()->findOrFail($customerId);
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            abort_unless((string) $order->customer_id === (string) $customerId, 409, 'Khách hàng của đơn đã thay đổi.');
            $voucher = PaymentVoucher::query()->where('voucher_type', 'deposit')->where('order_id', $orderId)
                ->whereNull('cancelled_at')->lockForUpdate()->latest('id')->first();
            if (! $voucher) {
                $voucher = $this->createDepositVoucher($orderId, $order->deposit_percent, false);
            }
            $this->confirmTransaction($voucher->id, [
                'idempotency_key' => $input['idempotency_key'] ?? null,
                'amount' => $input['amount_vnd'] ?? $input['amount'] ?? 0,
                'payment_method' => $input['payment_method'] ?? ($voucher->payment_method_expected ?: 'bank_transfer'),
                'bank_name' => $input['bank_name'] ?? null,
                'bank_transaction_code' => $input['transaction_code'] ?? $input['bank_transaction_code'] ?? null,
                'received_at' => $input['received_at'] ?? null,
                'note' => $input['note'] ?? null,
                'proof_image_path' => $input['proof_image_path'] ?? null,
            ]);

            return $order->fresh();
        }, 3);
    }

    private function writeDepositPayment(int|string $orderId, array $input, bool $enforcePermission = true): Order
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        if ($enforcePermission) {
            $this->ensurePermission('payments.confirm');
        }

        $customerId = Order::query()->whereKey($orderId)->value('customer_id');

        return DB::transaction(function () use ($orderId, $input, $customerId) {
            // Webhook/wallet can already hold the voucher before entering here.
            // Take the same customer mutex first on the manual entry point too.
            Customer::query()->lockForUpdate()->findOrFail($customerId);
            $order = Order::query()->with(['depositVoucher'])->lockForUpdate()->findOrFail($orderId);
            abort_unless($order->customer_id === $customerId, 409, 'Khách hàng của đơn đã thay đổi. Vui lòng tải lại.');
            $voucher = PaymentVoucher::query()
                ->where('voucher_type', 'deposit')
                ->where('order_id', $order->id)
                ->whereNull('cancelled_at')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            // Retried/double-clicked confirmations are idempotent. The row lock makes a
            // concurrent request wait until the first confirmation commits.
            if ((string) $order->status === 'deposited' && $voucher?->status === PaymentVoucher::STATUS_PAID) {
                if ($enforcePermission) {
                    throw new HttpException(422, 'Phiếu đặt cọc đã được thanh toán. Chỉ có thể thử lại bằng đúng mã yêu cầu ban đầu.');
                }
                $confirmedTransaction = $voucher->transactions()
                    ->where('status', PaymentTransaction::STATUS_CONFIRMED)
                    ->lockForUpdate()
                    ->latest('id')
                    ->first();
                if ($confirmedTransaction) {
                    $this->issueInvoice($voucher->id, $confirmedTransaction, false);
                }

                return $order->fresh();
            }
            if ((string) $order->status !== 'awaiting_deposit') {
                throw new HttpException(422, 'Đơn hàng không ở trạng thái chờ đặt cọc.');
            }

            if (! $voucher) {
                // Repair legacy/interrupted two-step flows where the order snapshot was
                // committed but the deposit voucher was never created.
                $voucher = $this->createDepositVoucher($order->id, $order->deposit_percent, false);
            }
            if ($voucher->expires_at && $voucher->expires_at->isPast()) {
                throw new HttpException(422, 'Phiếu đặt cọc đã hết hạn.');
            }
            if ($voucher->status === PaymentVoucher::STATUS_PAID) {
                throw new HttpException(422, 'Phiếu đặt cọc đã được thanh toán.');
            }
            if ($voucher->status !== PaymentVoucher::STATUS_WAITING_PAYMENT) {
                throw new HttpException(422, 'Phiếu đặt cọc không ở trạng thái chờ thanh toán.');
            }
            if ($voucher->transactions()->where('status', PaymentTransaction::STATUS_CONFIRMED)->lockForUpdate()->exists()) {
                throw new HttpException(422, 'Phiếu đặt cọc đã có giao dịch thanh toán thành công.');
            }

            $amount = $this->ledger->vnd($input['amount_vnd'] ?? $input['amount'] ?? 0);
            $remaining = $this->ledger->vnd($voucher->getRawOriginal('total_amount'))
                - $this->ledger->vnd($voucher->getRawOriginal('paid_amount'));
            if ($voucher->financial_version) $remaining = (int) $voucher->remaining_amount;
            if ($remaining < 0) {
                throw new HttpException(422, 'Phiếu có số tiền đã trả vượt tổng tiền và cần đối soát.');
            }
            if ($amount <= 0) {
                throw new HttpException(422, 'Số tiền thực nhận phải lớn hơn 0.');
            }
            if ($remaining <= 0) {
                throw new HttpException(422, 'Phiếu đặt cọc không còn số tiền cần thanh toán.');
            }
            if ($amount !== $remaining) {
                throw new HttpException(422, 'Số tiền thực nhận phải bằng toàn bộ số tiền đặt cọc còn phải thanh toán.');
            }

            $paymentMethod = (string) ($input['payment_method'] ?? ($voucher->payment_method_expected ?: 'bank_transfer'));
            $bankTransactionCode = $paymentMethod === 'cash' ? null : trim((string) ($input['transaction_code'] ?? $input['bank_transaction_code'] ?? ''));
            if ($paymentMethod !== 'cash' && $bankTransactionCode === '') {
                throw new HttpException(422, 'Vui lòng nhập mã giao dịch ngân hàng.');
            }
            if ($bankTransactionCode !== null && PaymentTransaction::query()
                ->where('bank_transaction_code', $bankTransactionCode)
                ->where('status', PaymentTransaction::STATUS_CONFIRMED)
                ->lockForUpdate()
                ->exists()) {
                throw new HttpException(422, 'Mã giao dịch ngân hàng đã tồn tại.');
            }

            $receivedAt = $this->parseReceivedAt($input['received_at'] ?? null);
            $confirmationSource = (string) ($input['confirmation_source'] ?? 'manual');
            $manualReason = trim((string) ($input['note'] ?? ''));
            if ($confirmationSource === 'manual' && mb_strlen($manualReason) < 10) {
                throw new HttpException(422, $paymentMethod === 'cash'
                    ? 'Xác nhận thủ công cần lý do và căn cứ thu tiền tối thiểu 10 ký tự.'
                    : 'Xác nhận thủ công cần lý do và căn cứ ngân hàng tối thiểu 10 ký tự.');
            }
            $transaction = PaymentTransaction::query()->create([
                // Manual idempotency belongs only to staff receipts (migration089).
                // SePay/wallet retain their existing provider/bank-code idempotency.
                ...($confirmationSource === 'manual' ? [
                    'manual_idempotency_key' => $input['manual_idempotency_key'] ?? null,
                    'manual_request_hash' => $input['manual_request_hash'] ?? null,
                ] : []),
                'transaction_code' => $this->nextCode('GD', 'payment_transactions', 'transaction_code'),
                'payment_voucher_id' => $voucher->id,
                'amount' => $this->money($amount),
                'payment_method' => $paymentMethod,
                'bank_name' => $paymentMethod === 'cash' ? null : ($input['bank_name'] ?? $voucher->bank_name_snapshot),
                'bank_transaction_code' => $bankTransactionCode,
                'received_at' => $receivedAt,
                'confirmed_by' => $this->staffId(),
                'confirmation_source' => $confirmationSource,
                'provider' => $input['provider'] ?? null,
                'provider_transaction_id' => $input['provider_transaction_id'] ?? null,
                'verification_details' => $input['verification_details'] ?? null,
                'status' => PaymentTransaction::STATUS_CONFIRMED,
                'note' => $input['note'] ?? null,
                'proof_image_path' => $input['proof_image_path'] ?? null,
            ]);

            $before = $voucher->toArray();
            app(\App\Services\Finance\PaymentAllocationService::class)->receipt($voucher, $transaction);
            $actualPaid = $voucher->financial_version
                ? $this->ledger->vnd($voucher->transactions()->where('status', PaymentTransaction::STATUS_CONFIRMED)->sum('amount'))
                : (int) round((float) $voucher->total_amount);
            $voucher->update([
                'paid_amount' => $actualPaid,
                'status' => PaymentVoucher::STATUS_PAID,
            ]);
            $this->syncLegacyColumns($voucher, [
                'payment_method' => $paymentMethod,
                'paid_at' => $receivedAt,
                'remaining_amount' => 0,
            ]);

            $order->forceFill([
                'status' => 'deposited',
                'deposit_paid_amount_vnd' => $actualPaid,
                'deposit_remaining_amount_vnd' => 0,
                'deposit_status' => PaymentVoucher::STATUS_PAID,
                'deposit_paid_at' => $receivedAt,
                'deposit_confirmed_by' => $this->staffId(),
                'deposit_manual_transaction_code' => $confirmationSource === 'manual' ? $bankTransactionCode : $order->deposit_manual_transaction_code,
                'deposit_note' => $input['note'] ?? $order->deposit_note,
            ])->save();

            $this->audit($confirmationSource === 'manual' ? 'confirm_deposit_payment_manual' : 'confirm_deposit_payment_auto', $transaction, null, $transaction->toArray());
            $this->audit('update_deposit_payment_voucher', $voucher, $before, $voucher->fresh()->toArray());
            $this->issueInvoice($voucher->id, $transaction, false);

            return $order->fresh();
        });
    }

    public function create(array $input): PaymentVoucher
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        $this->ensurePermission('payment_vouchers.create');

        $packageIds = $this->normalizeIds($input['package_ids'] ?? []);
        abort_if($packageIds === [], 422, 'Vui lòng chọn ít nhất một vận đơn.');
        $candidateCustomerIds = VnPackage::query()->with('cnPackage.order:id,customer_id')
            ->whereIn('id', $packageIds)->get()
            ->map(fn (VnPackage $package) => (int) $package->cnPackage?->order?->customer_id)
            ->filter()->unique()->values();
        abort_unless($candidateCustomerIds->count() === 1, 422, 'Các vận đơn phải thuộc cùng một khách hàng hợp lệ.');
        $customerId = $candidateCustomerIds->first();

        // Retry only an InnoDB deadlock during initial locking. Checkout may call GHN.
        $locking = DB::transactionLevel() === 0;
        try {
            return $this->createOnce($input, $packageIds, $customerId, $locking);
        } catch (\Illuminate\Database\QueryException $e) {
            if (!$locking || empty($input['request_uuid']) || DB::transactionLevel() !== 0
                || ($e->errorInfo[1] ?? null) !== 1213 || DB::getDriverName() !== 'mysql') {
                throw $e;
            }
            usleep(random_int(10000, 40000));
            return $this->createOnce($input, $packageIds, $customerId, $locking);
        }
    }

    private function createOnce(array $input, array $packageIds, int $customerId, bool &$locking): PaymentVoucher
    {
        return DB::transaction(function () use ($input, $packageIds, $customerId, &$locking) {
            Customer::query()->lockForUpdate()->findOrFail($customerId);
            if (! empty($input['request_uuid'])) {
                $existing = PaymentVoucher::query()->where('request_uuid', $input['request_uuid'])->lockForUpdate()->first();
                if ($existing) {
                    $locking = false;
                    $priorPackages = $existing->packages()->orderBy('vn_package_id')->lockForUpdate()->pluck('vn_package_id')->all();
                    abort_unless((int) $existing->customer_id === $customerId
                        && count($priorPackages) === count($packageIds) && array_diff($packageIds, $priorPackages) === [],
                        409, 'Mã thao tác đã dùng cho phiếu khác.');
                    return $existing->fresh($this->voucherRelations());
                }
            }

            $packages = VnPackage::query()
                ->with(['receipt.warehouse', 'cnPackage.order.customer'])
                ->whereIn('id', $packageIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($packages->count() !== count($packageIds)) {
                throw new HttpException(422, 'Có vận đơn không tồn tại.');
            }

            $locking = false;
            $this->assertPackagesEligible($packages, true);
            abort_unless((int) $packages->first()->cnPackage?->order?->customer_id === $customerId,
                409, 'Khách hàng của kiện đã đổi. Tải lại danh sách trước khi lập phiếu.');
            $checkout = PurchaseCheckout::forPackages($packages);
            if (isset($input['checkout_revisions'])) {
                $revisions = $input['checkout_revisions'];
                sort($revisions, SORT_STRING);
                abort_unless($revisions === PurchaseCheckout::revisions($packages), 409, 'Khách vừa cập nhật giao nhận hoặc thanh toán. Vui lòng tải lại danh sách kiện.');
            }
            if ($checkout) {
                $input['delivery_method'] = $checkout['delivery_method'];
                $input['vn_warehouse_id'] = $checkout['warehouse']['id'] ?? $packages->first()->receipt?->vn_warehouse_id;
                $input['preferred_carrier'] = 'ghn';
                $input['delivery_note'] = $checkout['delivery_note'];
                $input['customer_address_id'] = null;
                $input['save_address'] = $input['set_address_default'] = false;
                $input = array_replace($input, $checkout['address'] ?? []);
            }
            $surcharges = $this->normalizeSurcharges($input['surcharges'] ?? []);
            $deliveryMethod = $input['delivery_method'] ?? 'pickup_at_warehouse';
            if (! in_array($deliveryMethod, ['pickup_at_warehouse', 'delivery'], true)) {
                throw new HttpException(422, 'Hình thức nhận hàng không hợp lệ.');
            }
            $deliveryFee = 0.0;
            if ($deliveryMethod === 'delivery') {
                if (strtolower(trim((string) ($input['preferred_carrier'] ?? ''))) !== 'ghn') {
                    throw new HttpException(422, 'Đơn vị vận chuyển giao tận nơi phải là GHN.');
                }

                $customerId = (int) $packages->first()->cnPackage?->order?->customer_id;
                $sourceAddress = null;
                $addressWasValidated = false;
                if (! empty($input['customer_address_id'])) {
                    $sourceAddress = $this->customerAddressService->findOwned($customerId, (int) $input['customer_address_id']);
                } elseif ((bool) ($input['save_address'] ?? false)) {
                    $sourceAddress = $this->customerAddressService->create($customerId, [
                        ...$input,
                        'label' => $input['address_label'] ?? null,
                        'is_default' => (bool) ($input['set_address_default'] ?? false),
                    ]);
                    $input['customer_address_id'] = $sourceAddress->id;
                    $addressWasValidated = true;
                } elseif ((bool) ($input['set_address_default'] ?? false)) {
                    throw new HttpException(422, 'Muốn đặt làm mặc định, bạn phải lưu địa chỉ cho lần sau.');
                }

                if ($sourceAddress) {
                    foreach (['receiver_name', 'receiver_phone', 'province_code', 'province_name', 'district_code', 'district_name', 'ward_code', 'ward_name', 'address_line', 'full_address'] as $field) {
                        $input[$field] = $sourceAddress->{$field};
                    }
                } elseif (! $checkout) {
                    $validatedAddress = $this->customerAddressService->validatedValues($input);
                    $addressWasValidated = true;
                    foreach (['receiver_name', 'receiver_phone', 'province_code', 'province_name', 'district_code', 'district_name', 'ward_code', 'ward_name', 'address_line', 'full_address'] as $field) {
                        $input[$field] = $validatedAddress[$field];
                    }
                }

                $provinceId = (int) ($input['province_code'] ?? 0);
                $districtId = (int) ($input['district_code'] ?? 0);
                $wardCode = trim((string) ($input['ward_code'] ?? ''));
                $destination = $addressWasValidated ? [
                    'province' => ['province_id' => $provinceId, 'name' => $input['province_name']],
                    'district' => ['district_id' => $districtId, 'province_id' => $provinceId, 'name' => $input['district_name']],
                    'ward' => ['ward_code' => $wardCode, 'district_id' => $districtId, 'name' => $input['ward_name']],
                ] : $this->ghnService->validateDestination($provinceId, $districtId, $wardCode);
                $insuranceValue = $this->ghnInsuranceValueService->forPackages($packages);
                $quote = $this->ghnService->quote([
                    'package_ids' => $packageIds,
                    'to_district_id' => $districtId,
                    'to_ward_code' => $wardCode,
                    'insurance_value' => $insuranceValue,
                    'cod_amount' => 0,
                    ...array_intersect_key($input, array_flip(['length_cm', 'width_cm', 'height_cm'])),
                ], $packages);
                $deliveryFee = (float) $quote['total'];

                // Persist names resolved from GHN instead of trusting client-provided snapshots.
                $input['province_name'] = $destination['province']['name'];
                $input['district_name'] = $destination['district']['name'];
                $input['ward_name'] = $destination['ward']['name'];
                $input['province_code'] = (string) $destination['province']['province_id'];
                $input['district_code'] = (string) $destination['district']['district_id'];
                $input['ward_code'] = $destination['ward']['ward_code'];
                $input['preferred_carrier'] = 'ghn';
                $input['full_address'] = implode(', ', array_filter([
                    trim((string) ($input['address_line'] ?? '')),
                    $input['ward_name'],
                    $input['district_name'],
                    $input['province_name'],
                ]));
            }
            $preview = $this->buildVoucherPreview($packages, $surcharges, $deliveryFee, lockChinaFees: true);
            abort_unless(($input['storage_quote_hash'] ?? null) === $preview['storage_quote_hash'], 409,
                'Phí lưu kho đã thay đổi. Tải lại dự toán trước khi lập phiếu.');
            if ($preview['customs_tax_lines']) {
                abort_unless(($input['customs_tax_quote_hash'] ?? null) === $preview['customs_tax_quote_hash'], 409,
                    'Nguồn thuế đã thay đổi. Tải lại dự toán trước khi lập phiếu.');
            }
            $settledAtIssue = $checkout && $this->money($preview['total_amount']) === 0.0;
            $customer = $preview['customer'];
            $paymentMethodExpected = $input['payment_method_expected'] ?? 'bank_transfer';
            $paymentAccount = in_array($paymentMethodExpected, ['bank_transfer', 'mixed'], true) ? $this->defaultPaymentAccount() : null;
            if (in_array($paymentMethodExpected, ['bank_transfer', 'mixed'], true) && ! $paymentAccount) {
                throw new HttpException(422, 'Chưa cấu hình tài khoản nhận tiền mặc định.');
            }
            $voucherCode = $this->nextCode('PT', 'payment_vouchers', 'voucher_code');
            $deliveryAddress = trim((string) ($input['full_address'] ?? ''));

            if ($deliveryMethod === 'delivery' && $deliveryAddress === '') {
                throw new HttpException(422, 'Vui lòng nhập địa chỉ giao hàng.');
            }
            $voucher = PaymentVoucher::query()->create([
                'voucher_code' => $voucherCode,
                'request_uuid' => $input['request_uuid'] ?? null,
                'customer_id' => $customer->id,
                'vn_warehouse_id' => $input['vn_warehouse_id'] ?? $packages->first()->receipt?->vn_warehouse_id,
                'created_by' => Auth::id(),
                'payment_method_expected' => $paymentMethodExpected,
                'payment_account_id' => $paymentAccount?->id,
                'bank_name_snapshot' => $paymentAccount?->bank_name,
                'bank_code_snapshot' => $paymentAccount?->bank_code,
                'bank_account_number_snapshot' => $paymentAccount?->account_number,
                'bank_account_holder_snapshot' => $paymentAccount?->account_holder,
                'bank_branch_name_snapshot' => $paymentAccount?->branch_name,
                'transfer_content' => $paymentAccount ? 'TT '.$voucherCode : null,
                'voucher_type' => 'shipping',
                'status' => $settledAtIssue ? PaymentVoucher::STATUS_PAID : PaymentVoucher::STATUS_WAITING_PAYMENT,
                'subtotal' => $preview['gross_total'],
                'discount_amount' => $preview['deposit_applied'] + $preview['customer_credit_applied'],
                'currency' => 'VND',
                'total_amount' => $preview['total_amount'],
                'paid_amount' => 0,
                'note' => $input['note'] ?? null,
            ]);

            foreach ($preview['packages'] as $row) {
                PaymentVoucherPackage::query()->create([
                    'payment_voucher_id' => $voucher->id,
                    'vn_package_id' => $row['id'],
                    'order_id' => $row['order_id'],
                    'actual_weight' => $row['actual_weight'],
                    'volumetric_weight' => $row['volumetric_weight'],
                    'chargeable_weight' => $row['chargeable_weight'],
                    'price_per_kg' => $row['price_per_kg'],
                    'shipping_rate_id' => $row['shipping_rate_id'],
                    'shipping_rate_detail_id' => $row['shipping_rate_detail_id'],
                    'unit_price' => $row['unit_price'],
                    'price_type' => $row['price_type'],
                    'rate_description' => $row['rate_description'],
                    ...(isset($row['rate_snapshot']) ? [
                        'service_code_snapshot' => $row['service_code_snapshot'], 'service_name_snapshot' => $row['service_name_snapshot'],
                    ] : []),
                    'shipping_fee' => $row['shipping_fee'],
                    'total_amount' => $row['total_amount'],
                ]);
            }

            $this->persistVoucherItems($voucher, $preview);
            $this->syncLegacyColumns($voucher, [
                'base_amount_cny' => $preview['product_total_cny'],
                'base_amount_vnd' => $preview['product_total'],
                'deposit_percent' => null,
                'deposit_applied' => $preview['deposit_applied'],
                'customer_credit_applied' => $preview['customer_credit_applied'],
                'payment_method' => $paymentMethodExpected,
                'paid_at' => null,
                'remaining_amount' => $preview['remaining_amount'],
            ]);
            $calculatedTotal = $this->calculateVoucherTotal($voucher);
            if ($calculatedTotal !== $this->money((float) $preview['total_amount'])) {
                throw new HttpException(422, 'Chi tiết phiếu không khớp với tổng thanh toán.');
            }
            $delivery = $this->deliveryRequestService->createForVoucher($voucher, $input);
            if ($checkout) {
                $delivery->checkout_selection = collect($checkout)->only([
                    'collection_method', 'warehouse', 'confirmed_by_account_id', 'confirmed_at', 'version', 'eligibility',
                ])->all();
                $delivery->save();
                if ($checkout['customer_address_id'] && $checkout['address']) {
                    // The source may have been removed from the address book after confirmation.
                    $delivery->address()->update(['source_customer_address_id' => $checkout['customer_address_id']]);
                }
            }

            VnPackage::query()->whereIn('id', $packageIds)->update([
                'payment_status' => $settledAtIssue ? 'paid' : 'unpaid',
                'payment_voucher_id' => $voucher->id,
                'payment_locked_at' => now(),
                'delivery_status' => $settledAtIssue ? 'ready_for_delivery' : 'waiting_payment',
            ]);
            if ($settledAtIssue) {
                $this->deliveryRequestService->markVoucherPaid($voucher);
            }

            if ($checkout) {
                app(PaymentCollectionService::class)->inheritCheckout($voucher, $checkout['collection_method']);
                if (Schema::hasTable('customer_notifications')) {
                    app(CustomerNotificationService::class)->checkoutVoucherIssued($voucher->refresh(), $checkout);
                }
            }

            if ($voucher->customer_credit_applied > 0) {
                $this->appendLedger($voucher->customer_id, $voucher->id, null, 'debit', $voucher->customer_credit_applied, 'Áp dụng tiền dư cho phiếu '.$voucher->voucher_code);
                $this->audit('apply_customer_credit', $voucher, null, ['amount' => $voucher->customer_credit_applied]);
            }

            if (app(\App\Services\Finance\PaymentAllocationService::class)->initialize($voucher)) {
                $settledAtIssue = (int) $voucher->remaining_amount === 0;
                $voucher->update(['status' => $settledAtIssue ? PaymentVoucher::STATUS_PAID : PaymentVoucher::STATUS_WAITING_PAYMENT]);
                if ($settledAtIssue) {
                    $this->deliveryRequestService->markVoucherPaid($voucher);
                    $this->issueInvoice($voucher->id, enforcePermission: false);
                }
            }

            $this->audit('create_payment_voucher', $voucher, null, $voucher->toArray());
            $this->audit('package_status_changed', $voucher, null, ['package_ids' => $packageIds, 'delivery_status' => $settledAtIssue ? 'ready_for_delivery' : 'waiting_payment']);
            if (! $checkout && $preview['customs_tax_lines'] && Schema::hasTable('customer_notifications')) {
                DB::afterCommit(fn () => rescue(fn () => app(CustomerNotificationService::class)->checkoutVoucherIssued(
                    $voucher->refresh(), ['collection_method' => $deliveryMethod === 'pickup_at_warehouse' ? 'pickup' : 'payment']
                )));
            }

            return $voucher->fresh($this->voucherRelations());
        });
    }

    public function manualBankConfirmationBlocked(PaymentVoucher $voucher): bool
    {
        return $voucher->paymentIntents()->where('provider', 'sepay')
            ->where(function ($query) {
                $query->where(fn ($pending) => $pending->where('status', 'pending')->where('expires_at', '>', now()))
                    ->orWhereHas('webhookEvents', fn ($events) => $events->whereIn('status', [
                        'received', 'processing', 'retryable_failed', 'reconciliation_needed',
                    ]));
            })->exists();
    }

    public function confirmTransaction(int|string $voucherId, array $input): PaymentVoucher
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->ensurePermission('payments.confirm');

        return app(ManualPaymentReceiptService::class)->confirm($voucherId, $input,
            fn (array $receiptInput) => $this->writeManualTransaction($voucherId, $receiptInput));
    }

    private function writeManualTransaction(int|string $voucherId, array $input): PaymentVoucher
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        $this->ensurePermission('payments.confirm');

        $depositVoucher = PaymentVoucher::query()->find($voucherId);
        if ($depositVoucher?->voucher_type === 'deposit' && $depositVoucher->order_id) {
            $order = $this->writeDepositPayment($depositVoucher->order_id, [
                'payment_method' => $input['payment_method'] ?? null,
                'bank_name' => $input['bank_name'] ?? null,
                'manual_idempotency_key' => $input['manual_idempotency_key'],
                'manual_request_hash' => $input['manual_request_hash'],
                'amount_vnd' => $input['amount'] ?? 0,
                'transaction_code' => $input['bank_transaction_code'] ?? null,
                'received_at' => $input['received_at'] ?? null,
                'note' => $input['note'] ?? null,
                'proof_image_path' => $input['proof_image_path'] ?? null,
            ]);

            return $order->depositVoucher?->fresh($this->voucherRelations())
                ?? PaymentVoucher::query()->with($this->voucherRelations())->findOrFail($voucherId);
        }

        return DB::transaction(function () use ($voucherId, $input) {
            $customerId = PaymentVoucher::query()->whereKey($voucherId)->value('customer_id');
            if ($customerId) {
                Customer::query()->lockForUpdate()->findOrFail($customerId);
            }
            $voucher = PaymentVoucher::query()->with($this->voucherRelations())->lockForUpdate()->find($voucherId);
            if (! $voucher) {
                throw new HttpException(404, 'Không tìm thấy phiếu thanh toán.');
            }
            GhnStagingDispatch::assertDirectPaymentAvailable($voucher->id);
            if (! in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)) {
                throw new HttpException(422, 'Phiếu không ở trạng thái có thể xác nhận thanh toán.');
            }

            $amount = (float) ($input['amount'] ?? 0);
            if ($amount <= 0) {
                throw new HttpException(422, 'Số tiền nhận phải lớn hơn 0.');
            }

            $method = $input['payment_method'] ?? null;
            if (! in_array($method, ['bank_transfer', 'cash'], true)) {
                throw new HttpException(422, 'Phương thức thanh toán không hợp lệ.');
            }
            if ($method === 'bank_transfer' && trim((string) ($input['bank_name'] ?? '')) === '') {
                throw new HttpException(422, 'Vui lòng nhập ngân hàng nhận tiền.');
            }

            if ($method === 'bank_transfer') {
                abort_if($this->manualBankConfirmationBlocked($voucher), 409,
                    'Phiếu đang chờ SePay hoặc cần đối soát. Hãy xử lý đối soát trước khi xác nhận chuyển khoản thủ công.');
                abort_if(trim((string) ($input['bank_transaction_code'] ?? '')) === ''
                    || trim((string) ($input['proof_image_path'] ?? '')) === ''
                    || mb_strlen(trim((string) ($input['note'] ?? ''))) < 10, 422,
                    'Xác nhận chuyển khoản ngoại lệ cần mã giao dịch, chứng từ và lý do ít nhất 10 ký tự.');
            }

            $transaction = PaymentTransaction::query()->create([
                'manual_idempotency_key' => $input['manual_idempotency_key'] ?? null,
                'manual_request_hash' => $input['manual_request_hash'] ?? null,
                'transaction_code' => $this->nextCode('GD', 'payment_transactions', 'transaction_code'),
                'payment_voucher_id' => $voucher->id,
                'amount' => $this->money($amount),
                'payment_method' => $method,
                'bank_name' => $method === 'bank_transfer' ? ($input['bank_name'] ?? null) : null,
                'bank_transaction_code' => $method === 'bank_transfer' ? ($input['bank_transaction_code'] ?? null) : null,
                'received_at' => $this->parseReceivedAt($input['received_at'] ?? null),
                'confirmed_by' => Auth::id(),
                'status' => PaymentTransaction::STATUS_CONFIRMED,
                'note' => $input['note'] ?? null,
                'proof_image_path' => $input['proof_image_path'] ?? null,
            ]);

            $paid = (float) $voucher->transactions()->where('status', PaymentTransaction::STATUS_CONFIRMED)->sum('amount');
            $overpaid = max(0, $paid - (float) $voucher->total_amount);
            $remaining = max(0, (float) $voucher->total_amount - $paid);
            $before = $voucher->toArray();
            $allocationExcess = app(\App\Services\Finance\PaymentAllocationService::class)->receipt($voucher, $transaction);
            if ($allocationExcess !== null) {
                $overpaid = $allocationExcess;
                $remaining = (int) $voucher->remaining_amount;
            }
            $status = $remaining <= 0 ? PaymentVoucher::STATUS_PAID : PaymentVoucher::STATUS_PARTIAL_PAID;

            $voucher->update([
                'paid_amount' => $this->money($paid),
                'status' => $status,
            ]);
            $this->syncLegacyColumns($voucher, [
                'payment_method' => $method,
                'paid_at' => $status === PaymentVoucher::STATUS_PAID ? $transaction->received_at : null,
                'remaining_amount' => $this->money($remaining),
            ]);

            if ($overpaid > 0) {
                $this->appendLedger($voucher->customer_id, $voucher->id, $transaction->id, 'credit', $overpaid, 'Khách trả dư phiếu '.$voucher->voucher_code);
                $this->audit('create_customer_credit', $voucher, null, ['amount' => $overpaid]);
            }

            $this->audit('confirm_payment_transaction', $transaction, null, $transaction->toArray());
            $this->audit('update_payment_voucher', $voucher, $before, $voucher->fresh()->toArray());

            $freshVoucher = $voucher->fresh();
            if ($freshVoucher?->voucher_type === 'deposit' && $freshVoucher->order_id) {
                $this->syncOrderDepositSnapshot($freshVoucher->order()->lockForUpdate()->first(), $freshVoucher);
            }

            if ($status === PaymentVoucher::STATUS_PAID && $freshVoucher && ! $freshVoucher->isDeposit()) {
                $this->deliveryRequestService->markVoucherPaid($freshVoucher);
                $this->issueInvoice($voucher->id);
            }

            return $voucher->fresh($this->voucherRelations());
        });
    }

    /**
     * Complete one customer-initiated payment using an already authenticated,
     * idempotent provider/wallet transaction code. Customer-facing callers must
     * still verify ownership before entering this trusted domain method.
     *
     * @return array{voucher: PaymentVoucher, transaction: PaymentTransaction}
     */
    public function confirmExactCustomerPayment(
        int|string $voucherId,
        int $amountVnd,
        string $paymentMethod,
        string $bankTransactionCode,
        ?string $bankName = null,
        mixed $receivedAt = null,
        string $confirmationSource = 'customer_portal',
        ?string $providerTransactionId = null,
        array $verificationDetails = [],
        bool $vipCodPrepayment = false,
    ): array {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        return DB::transaction(function () use ($voucherId, $amountVnd, $paymentMethod, $bankTransactionCode, $bankName, $receivedAt, $confirmationSource, $providerTransactionId, $verificationDetails, $vipCodPrepayment) {
            $customerId = PaymentVoucher::query()->whereKey($voucherId)->value('customer_id');
            if ($customerId) {
                Customer::query()->lockForUpdate()->findOrFail($customerId);
            }
            $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucherId);
            GhnStagingDispatch::assertDirectPaymentAvailable($voucher->id);
            $existing = PaymentTransaction::query()
                ->where('bank_transaction_code', $bankTransactionCode)
                ->where('status', PaymentTransaction::STATUS_CONFIRMED)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                if ((int) $existing->payment_voucher_id !== (int) $voucher->id || (int) round((float) $existing->amount) !== $amountVnd) {
                    throw new HttpException(409, 'Mã giao dịch đã được dùng cho một thanh toán khác.');
                }

                return ['voucher' => $voucher->fresh($this->voucherRelations()), 'transaction' => $existing];
            }

            if (! in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)) {
                throw new HttpException(422, 'Phiếu không ở trạng thái có thể thanh toán.');
            }
            $total = $this->ledger->vnd($voucher->getRawOriginal('total_amount'));
            $paid = $this->ledger->vnd($voucher->getRawOriginal('paid_amount'));
            $remaining = $total - $paid;
            if ($voucher->financial_version) $remaining = (int) $voucher->remaining_amount;
            if ($remaining < 0) {
                throw new HttpException(422, 'Phiếu có số tiền đã trả vượt tổng tiền và cần đối soát.');
            }
            $payable = $vipCodPrepayment ? app(VipCodPolicy::class)->prepaymentAmount($voucher, lock: true) : $remaining;
            if ($amountVnd <= 0 || $amountVnd !== $payable) {
                throw new HttpException(422, $vipCodPrepayment ? 'Khoản thanh toán bổ sung COD đã thay đổi.' : 'Số tiền thanh toán phải bằng đúng số tiền còn lại của phiếu.');
            }

            if ($voucher->voucher_type === 'deposit' && $voucher->order_id) {
                $order = $this->confirmDepositPayment($voucher->order_id, [
                    'amount_vnd' => $amountVnd,
                    'transaction_code' => $bankTransactionCode,
                    'payment_method' => $paymentMethod,
                    'bank_name' => $bankName,
                    'received_at' => $receivedAt,
                    'note' => $confirmationSource === 'sepay_auto' ? 'Được đối soát tự động qua SePay.' : 'Customer Portal: '.$paymentMethod,
                    'confirmation_source' => $confirmationSource,
                    'provider' => $confirmationSource === 'sepay_auto' ? 'sepay' : null,
                    'provider_transaction_id' => $providerTransactionId,
                    'verification_details' => $verificationDetails,
                ], false);
                $fresh = $order->depositVoucher?->fresh($this->voucherRelations())
                    ?? PaymentVoucher::query()->with($this->voucherRelations())->findOrFail($voucher->id);
                $transaction = $fresh->transactions()->where('bank_transaction_code', $bankTransactionCode)->firstOrFail();

                return ['voucher' => $fresh, 'transaction' => $transaction];
            }

            $transaction = PaymentTransaction::query()->create([
                'transaction_code' => $this->nextCode('GD', 'payment_transactions', 'transaction_code'),
                'payment_voucher_id' => $voucher->id,
                'amount' => $amountVnd,
                'payment_method' => $paymentMethod,
                'bank_name' => $bankName,
                'bank_transaction_code' => $bankTransactionCode,
                'received_at' => $this->parseReceivedAt($receivedAt),
                'confirmed_by' => null,
                'confirmation_source' => $confirmationSource,
                'provider' => $confirmationSource === 'sepay_auto' ? 'sepay' : null,
                'provider_transaction_id' => $providerTransactionId,
                'verification_details' => $verificationDetails,
                'status' => PaymentTransaction::STATUS_CONFIRMED,
                'note' => 'Được xác nhận tự động từ Customer Portal.',
            ]);

            app(\App\Services\Finance\PaymentAllocationService::class)->receipt($voucher, $transaction);
            $paidInFull = $voucher->financial_version ? (int) $voucher->remaining_amount === 0 : $amountVnd === $remaining;
            $voucher->update(['paid_amount' => $paid + $amountVnd,
                'status' => $paidInFull ? PaymentVoucher::STATUS_PAID : PaymentVoucher::STATUS_PARTIAL_PAID]);
            $this->syncLegacyColumns($voucher, [
                'payment_method' => $paymentMethod,
                'paid_at' => $paidInFull ? $transaction->received_at : null,
                'remaining_amount' => $remaining - $amountVnd,
            ]);
            $this->audit('confirm_customer_payment_transaction', $transaction, null,
                $transaction->toArray() + ['customer_id' => $voucher->customer_id, 'vip_cod_prepayment' => $vipCodPrepayment],
                systemActor: $vipCodPrepayment);
            $fresh = $voucher->fresh();
            if ($paidInFull) {
                if (! $fresh->isDeposit()) $this->deliveryRequestService->markVoucherPaid($fresh);
                if ($fresh->voucher_type !== 'shipping_deposit') $this->issueInvoice($voucher->id, enforcePermission: false);
            }

            return ['voucher' => $voucher->fresh($this->voucherRelations()), 'transaction' => $transaction];
        });
    }

    /** Customer cancellation is limited to untouched unpaid deposit documents. Caller holds customer then order. */
    public function cancelUnpaidForCustomerOrder(Order $order, string $reason): void
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        foreach ($order->paymentVouchers()->orderBy('id')->lockForUpdate()->get() as $voucher) {
            abort_unless($voucher->voucher_type === 'deposit' && (int) $voucher->customer_id === (int) $order->customer_id && in_array($voucher->status, ['draft', 'waiting_payment', 'cancelled'], true) && (float) $voucher->paid_amount === 0.0 && (float) $voucher->customer_credit_applied === 0.0 && ! $voucher->transactions()->whereNotIn('status', ['cancelled', 'failed', 'rejected'])->exists(), 422, 'Phiếu còn nghĩa vụ cần kế toán xác minh.');
            if ($voucher->status === 'cancelled') {
                continue;
            }
            $before = $voucher->only(['status', 'paid_amount', 'cancelled_at']);
            $voucher->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_reason' => $reason]);
            AuditLog::create(['action' => 'customer_cancel_unpaid_deposit', 'entity_type' => 'PaymentVoucher', 'entity_id' => $voucher->id, 'before_data' => $before, 'after_data' => $voucher->only(['status', 'paid_amount', 'cancelled_at']), 'created_at' => now()]);
        }
    }

    public function cancel(int|string $voucherId, string $reason): PaymentVoucher
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        $this->ensurePermission('payment_vouchers.update');

        $managedChinaFee = PaymentVoucherItem::query()->where('payment_voucher_id', $voucherId)
            ->whereIn('item_type', [ChinaPurchaseShipping::ITEM_TYPE, 'purchase_fee'])->exists();
        $customerId = PaymentVoucher::query()->whereKey($voucherId)->value('customer_id');
        return DB::transaction(function () use ($voucherId, $reason, $managedChinaFee, $customerId) {
            if ($customerId) Customer::query()->lockForUpdate()->findOrFail($customerId);
            $voucher = PaymentVoucher::query()->with($this->voucherRelations())->lockForUpdate()->find($voucherId);
            if (! $voucher) {
                throw new HttpException(404, 'Không tìm thấy phiếu thanh toán.');
            }
            if (! in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)) {
                throw new HttpException(422, 'Phiếu không ở trạng thái có thể xác nhận thanh toán.');
            }
            if ($voucher->transactions()->where('status', PaymentTransaction::STATUS_CONFIRMED)->exists()) {
                throw new HttpException(422, 'Phiếu đã có tiền xác nhận. Vui lòng xử lý hoàn tiền hoặc chuyển credit trước khi hủy.');
            }
            if (trim($reason) === '') {
                throw new HttpException(422, 'Vui lòng nhập lý do hủy.');
            }
            if ($voucher->deliveryRequest()->whereNotNull('shipping_task_id')->exists()) {
                throw new HttpException(409, 'Phiếu đã gắn với nhiệm vụ xuất kho. Cần xử lý nhiệm vụ trước khi hủy phiếu.');
            }
            if ($voucher->deliveryRequest?->checkout_selection && ((float) $voucher->customer_credit_applied > 0
                || (Schema::hasTable('customer_payment_intents') && CustomerPaymentIntent::query()
                    ->where('payment_voucher_id', $voucher->id)->where('status', 'pending')->where('expires_at', '>', now())->exists()))) {
                throw new HttpException(409, 'Phiếu có tiền dư đã áp dụng hoặc yêu cầu thanh toán đang hiệu lực. Cần đối soát trước khi hủy và lập lại.');
            }
            if ($managedChinaFee && ((float) $voucher->paid_amount > 0 || (float) $voucher->customer_credit_applied > 0
                || $voucher->invoice()->exists() || (Schema::hasTable('customer_payment_intents') && CustomerPaymentIntent::query()
                    ->where('payment_voucher_id', $voucher->id)->where('status', 'pending')->exists()))) {
                throw new HttpException(409, 'Phiếu đã có tiền, hóa đơn, tiền dư hoặc yêu cầu thanh toán. Cần đối soát trước khi hủy và lập lại.');
            }

            if (! $voucher->isDeposit() && app(VipCodPolicy::class)->installed()) {
                $case = $voucher->collectionAuthorization()->lockForUpdate()->first();
                if ($case?->vip_cod_snapshot && ! $case->vip_cod_released_at) {
                    GhnStagingDispatch::assertDirectPaymentAvailable($voucher->id);
                    abort_if($case->shipping_task_id || $case->handed_over_at, 409, 'Cần xử lý vận đơn COD trước khi hủy phiếu.');
                    $case->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'vip_cod_released_at' => now(),
                        'decision_reason' => $reason])->save();
                    app(PaymentCollectionService::class)->audit($case, 'vip_cod_released', ['reason' => $reason]);
                }
            }
            $before = $voucher->toArray();
            // The database releases the pointer on cancellation. Keep the locked IDs
            // for the operational status update, also on the previous schema.
            $claimedIds = VnPackage::query()->where('payment_voucher_id', $voucher->id)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            app(\App\Services\Finance\PaymentAllocationService::class)->releaseOnCancel($voucher);
            $voucher->update([
                'status' => PaymentVoucher::STATUS_CANCELLED,
                'cancelled_reason' => $reason,
                'cancelled_by' => Auth::id(),
                'cancelled_at' => now(),
            ]);
            if ($voucher->voucher_type === 'shipping_deposit') {
                foreach ($voucher->paymentIntents()->where('status', 'pending')->orderBy('id')->lockForUpdate()->get() as $intent) {
                    $intent->update(['status' => 'cancelled', 'metadata' => [...($intent->metadata ?? []),
                        'cancelled_with_voucher' => $voucher->id, 'cancellation_reason' => $reason]]);
                }
            }
            app(VoucherImportTax::class)->release($voucher);
            app(\App\Services\Fees\PurchaseFeeService::class)->release($voucher);
            app(\App\Services\Fees\ServiceChargeBilling::class)->release($voucher);
            $this->deliveryRequestService->cancelForVoucher($voucher);
            if ($managedChinaFee) {
                app(ChinaPurchaseShipping::class)->releaseCancelledVoucher($voucher);
            }

            VnPackage::query()->whereKey($claimedIds)->update([
                'payment_status' => 'unpaid',
                'payment_voucher_id' => null,
                'payment_locked_at' => null,
                'delivery_status' => 'inspected',
            ]);

            $this->audit('cancel_payment_voucher', $voucher, $before, $voucher->fresh()->toArray());

            return $voucher->fresh($this->voucherRelations());
        });
    }

    public function issueInvoice(
        int|string $voucherId,
        ?PaymentTransaction $paymentTransaction = null,
        bool $enforcePermission = true,
    ): Invoice {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        if ($enforcePermission) {
            $this->ensurePermission('invoices.create');
        }

        $voucher = PaymentVoucher::query()->with($this->voucherRelations())->lockForUpdate()->find($voucherId);
        if (! $voucher) {
            throw new HttpException(404, 'Không tìm thấy phiếu thanh toán.');
        }
        if ($voucher->status !== PaymentVoucher::STATUS_PAID) {
            throw new HttpException(422, 'Chỉ tạo hóa đơn khi phiếu đã thanh toán đủ.');
        }
        abort_if($voucher->voucher_type === 'shipping_deposit', 422, 'Cọc vận chuyển là khoản ứng trước; hóa đơn được lập khi quyết toán chi phí thực tế.');
        if ($voucher->invoice) {
            return $voucher->invoice->load('items');
        }

        $isDeposit = $voucher->isDeposit();
        if ($isDeposit && ! $paymentTransaction) {
            $paymentTransaction = $voucher->transactions
                ->where('status', PaymentTransaction::STATUS_CONFIRMED)
                ->sortByDesc('id')
                ->first();
        }

        $invoice = Invoice::query()->create([
            'payment_voucher_id' => $voucher->id,
            'invoice_type' => $isDeposit ? 'deposit' : 'shipping',
            'order_id' => $voucher->order_id,
            'payment_transaction_id' => $paymentTransaction?->id,
            'invoice_code' => $this->nextCode('HD', 'invoices', 'invoice_code'),
            'customer_id' => $voucher->customer_id,
            'created_by' => $this->staffId() ?? $voucher->created_by,
            'confirmed_by' => $this->staffId() ?? $voucher->created_by,
            'confirmed_at' => now(),
            'issued_by' => $this->staffId(),
            'issued_at' => now(),
            'total_amount' => $voucher->total_amount,
            'paid_amount' => min((float) $voucher->paid_amount, (float) $voucher->total_amount),
            'status' => Invoice::STATUS_ISSUED,
            'note' => $isDeposit
                ? 'Hóa đơn đặt cọc cho đơn hàng '.($voucher->order?->order_code ?? $voucher->order_id)
                : 'Hóa đơn từ phiếu thanh toán '.$voucher->voucher_code,
        ]);

        if ($isDeposit) {
            InvoiceItem::query()->create([
                'invoice_id' => $invoice->id,
                'item_type' => 'deposit',
                'description' => 'Tiền đặt cọc đơn hàng '.($voucher->order?->order_code ?? $voucher->order_id),
                'quantity' => 1,
                'unit_price' => $voucher->total_amount,
                'amount' => $voucher->total_amount,
                'metadata' => [
                    'order_id' => $voucher->order_id,
                    'order_code' => $voucher->order?->order_code,
                    'order_value_vnd' => $voucher->base_amount_vnd,
                    'deposit_percent' => $voucher->deposit_percent,
                    'deposit_amount_vnd' => $voucher->total_amount,
                    'received_amount_vnd' => $paymentTransaction?->amount ?? $voucher->paid_amount,
                    'bank_transaction_code' => $paymentTransaction?->bank_transaction_code,
                    'received_at' => $paymentTransaction?->received_at?->toISOString(),
                ],
            ]);
        }

        foreach ($isDeposit ? [] : $voucher->items as $item) {
            $package = $item->reference_type === 'PaymentVoucherPackage'
                ? $voucher->packages->firstWhere('id', $item->reference_id)
                : null;
            InvoiceItem::query()->create([
                'invoice_id' => $invoice->id,
                'payment_voucher_package_id' => $package?->id,
                'item_type' => $item->item_type,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'amount' => $item->amount,
                'metadata' => $item->metadata,
                ...$this->existingInvoiceItemColumns([
                    'vn_package_id' => $package?->vn_package_id,
                    'weight' => $item->item_type === 'weight_fee'
                        ? ($item->metadata['cross_border_rate']['chargeable_weight'] ?? $item->quantity)
                        : 0,
                    'volume' => $package?->vnPackage?->actual_volume ?? 0,
                    'shipping_fee' => $item->amount,
                ]),
            ]);
        }

        $readyPackages = 0;
        if (! $isDeposit) {
            VnPackage::query()->where('payment_voucher_id', $voucher->id)->update(['payment_status' => 'paid']);
            $readyPackages = VnPackage::query()->where('payment_voucher_id', $voucher->id)
                ->where(fn ($query) => $query->whereNull('delivery_status')->orWhereIn('delivery_status', ['inspected', 'waiting_payment']))
                ->whereDoesntHave('exportItem')
                ->update(['delivery_status' => 'ready_for_delivery']);
            $this->deliveryRequestService->markVoucherPaid($voucher);
        }

        $this->audit('issue_invoice', $invoice, null, $invoice->toArray());
        if ($readyPackages > 0) {
            $this->audit('package_status_changed', $voucher, null, ['delivery_status' => 'ready_for_delivery', 'package_count' => $readyPackages]);
        }

        return $invoice->load('items');
    }

    public function recalculateVoucherStatus(PaymentVoucher $voucher): void
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);

        // A cancelled settlement cannot reclaim parcels already assigned elsewhere.
        DB::transaction(function () use ($voucher) {
            // Same root lock as create, cancel and payment, before the voucher.
            Customer::query()->lockForUpdate()->findOrFail($voucher->customer_id);
            $voucher = PaymentVoucher::query()->where('customer_id', $voucher->customer_id)
                ->lockForUpdate()->findOrFail($voucher->id);
            abort_if($voucher->cancelled_at || $voucher->status === PaymentVoucher::STATUS_CANCELLED, 422, 'Phiếu đã hủy, không thể mở lại nghĩa vụ thanh toán.');
            $paid = (float) $voucher->transactions()->where('status', PaymentTransaction::STATUS_CONFIRMED)->sum('amount');
            $remaining = $voucher->financial_version ? app(\App\Services\Finance\PaymentAllocationService::class)->refresh($voucher)['remaining_vnd'] : max(0, (float) $voucher->total_amount - $paid);
            $voucher->update([
                'paid_amount' => $this->money($paid),
                'status' => $remaining <= 0 ? PaymentVoucher::STATUS_PAID : ($paid > 0 ? PaymentVoucher::STATUS_PARTIAL_PAID : PaymentVoucher::STATUS_WAITING_PAYMENT),
            ]);
            $this->syncLegacyColumns($voucher, [
                'remaining_amount' => $this->money($remaining),
                'paid_at' => $remaining <= 0
                    ? $voucher->transactions()->where('status', PaymentTransaction::STATUS_CONFIRMED)->max('received_at')
                    : null,
            ]);
        });
    }

    private function syncOrderDepositSnapshot(?Order $order, PaymentVoucher $voucher): void
    {
        if (! $order) {
            return;
        }

        $isPaid = $voucher->status === PaymentVoucher::STATUS_PAID;
        $paidAmount = (int) round((float) $voucher->paid_amount);
        $remainingAmount = (int) round((float) $voucher->remaining_amount);

        $order->forceFill([
            'status' => $isPaid ? 'deposited' : 'awaiting_deposit',
            'deposit_percent' => $voucher->deposit_percent,
            'deposit_amount_vnd' => (int) round((float) $voucher->total_amount),
            'deposit_paid_amount_vnd' => $paidAmount,
            'deposit_remaining_amount_vnd' => $remainingAmount,
            'deposit_status' => $voucher->status,
            'deposit_transfer_content' => $voucher->transfer_content,
            'deposit_requested_at' => $order->deposit_requested_at ?? $voucher->created_at ?? now(),
            'deposit_paid_at' => $isPaid ? ($order->deposit_paid_at ?? $voucher->updated_at ?? now()) : $order->deposit_paid_at,
        ])->save();
    }

    public function voucherRelations(): array
    {
        return [
            'customer',
            'paymentAccount',
            'warehouse',
            'creator',
            'packages.vnPackage.cnPackage.order.customer',
            'items',
            'deliveryRequest.address',
            'deliveryRequest.shipments.trackingEvents',
            'transactions',
            'invoice.items',
        ];
    }

    public function defaultPaymentAccount(): ?PaymentAccount
    {
        return PaymentAccount::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->first();
    }

    private function ensurePermission(string $permission): void
    {
        app(PermissionService::class)->authorize(Auth::user(), $permission);
    }

    private function assertPackagesEligible($packages, bool $checkActiveVoucher = false): void
    {
        $customerIds = [];
        foreach ($packages as $package) {
            $customer = $package->cnPackage?->order?->customer;
            if (! $customer) {
                throw new HttpException(422, 'Vận đơn '.$package->id.' chưa liên kết khách hàng.');
            }
            $customerIds[] = (int) $customer->id;
            if (! $package->received_at || ! $package->vn_batch_receipt_id) {
                throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' chưa nhập kho Việt Nam.');
            }
            if ($package->inspection_status !== VnPackage::STATUS_INSPECTED) {
                throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' chưa được kiểm.');
            }
            if (in_array($package->delivery_status, ['delivered', 'cancelled'], true)) {
                throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' đã giao hoặc đã hủy.');
            }
            if ($checkActiveVoucher && ($package->payment_status === 'paid' || $this->isPackageInActiveVoucher($package))) {
                throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' đang nằm trong phiếu thanh toán active.');
            }
        }
        if (count(array_unique($customerIds)) !== 1) {
            throw new HttpException(422, 'Chỉ được tạo phiếu cho các vận đơn cùng một khách hàng.');
        }
    }

    private function isPackageInActiveVoucher(VnPackage $package): bool
    {
        if ($package->payment_voucher_id !== null) {
            return true;
        }

        return PaymentVoucherPackage::query()
            ->where('vn_package_id', $package->id)
            ->whereHas('voucher', fn ($query) => $query->where('status', '<>', PaymentVoucher::STATUS_CANCELLED))
            ->exists();
    }

    private function calculatePackageRows($packages, array $surcharges, float $domesticShippingFee = 0): array
    {
        $crossBorder = app(CrossBorderShipping::class);
        $managed = $crossBorder->managedOrders($packages->map(fn ($package) => $package->cnPackage?->order_id));
        $date = now('Asia/Ho_Chi_Minh')->toDateString();
        $rows = [];
        foreach ($packages as $package) {
            $china = $package->cnPackage;
            $usesService = $china?->cross_border_service_id || ($china && $managed->contains($china->order_id));
            if ($usesService && ! config('cross_border.customer_billing_enabled')) {
                $message = 'Kiện '.$package->tracking_number_snapshot.' có lựa chọn vận chuyển Trung–Việt. Tính cước theo dịch vụ chưa được kích hoạt.';
                if ($china?->cross_border_service_id && ! $this->shippingRateService->findExactCrossBorderRate(
                    (int) $china->cross_border_service_id, (int) ($china->service_snapshot['route_id'] ?? 0),
                    ['warehouse_id' => $package->receipt?->vn_warehouse_id, 'customer_type' => $china->order?->customer?->vip_group]
                )) {
                    $message = 'Kiện '.$package->tracking_number_snapshot.' chưa có bảng giá khả dụng khớp dịch vụ và tuyến Trung–Việt.';
                }
                throw new HttpException(422, $message);
            }
            if (! \App\Services\Shipping\ParcelDimensions::complete($package->getAttributes(), 'actual_weight')) {
                throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' thiếu cân nặng hoặc kích thước hợp lệ để tính cước.');
            }
            if ($usesService) {
                $rateResult = app(CrossBorderRetailQuote::class)->forPackage($package, $date);
                $actualWeight = $rateResult['actual_weight'];
                $volumetricWeight = $rateResult['volumetric_weight'];
                $chargeableWeight = $rateResult['chargeable_weight'];
                $unitPrice = $rateResult['unit_price'];
                $shippingFee = $rateResult['shipping_fee'];
            } else {
                $actualWeight = $this->weight((float) ($package->actual_weight ?? 0));
                $rawVolumeWeight = $this->volumetricWeight($package);
                $volumetricWeight = $this->weight($rawVolumeWeight);
                $rawWeight = max((float) ($package->actual_weight ?? 0), $rawVolumeWeight);
                if ($rawWeight <= 0) {
                    throw new HttpException(422, 'Vận đơn '.$package->tracking_number_snapshot.' chưa có cân tính phí.');
                }
                $chargeableWeight = $this->weight($rawWeight);
                $rateResult = $this->shippingRateService->calculateFee($rawWeight, [
                    'date' => now()->toDateString(),
                    'warehouse_id' => $package->receipt?->vn_warehouse_id,
                    'customer_type' => $china?->order?->customer?->vip_group,
                ]);
                $unitPrice = $this->money($rateResult['unit_price']);
                $shippingFee = $this->money($rateResult['shipping_fee']);
            }
            $packageSurcharge = $this->packageSurchargeTotal((int) $package->id, $surcharges);
            $rows[] = [
                'id' => (string) $package->id,
                'tracking_number' => $package->tracking_number_snapshot,
                'order_id' => $package->cnPackage?->order_id,
                'order_code' => $package->cnPackage?->order?->order_code ?? $package->order_code_snapshot,
                'customer_name' => $package->cnPackage?->order?->customer?->name ?? $package->customer_name_snapshot,
                'actual_weight' => $actualWeight,
                'volumetric_weight' => $volumetricWeight,
                'chargeable_weight' => $chargeableWeight,
                'shipping_rate_id' => $rateResult['rate']->id,
                'shipping_rate_detail_id' => $rateResult['detail']->id,
                'price_per_kg' => $unitPrice,
                'unit_price' => $unitPrice,
                'price_type' => $rateResult['price_type'],
                'rate_description' => $rateResult['rate_description'],
                'shipping_fee' => $shippingFee,
                'additional_charge_amount' => $this->money($packageSurcharge),
                'total_amount' => $shippingFee,
                ...($usesService ? array_intersect_key($rateResult, array_flip(['rate_snapshot', 'service_code_snapshot', 'service_name_snapshot'])) : []),
            ];
        }

        return $rows;
    }

    private function buildVoucherPreview($packages, array $surcharges, float $domesticShippingFee = 0, bool $lockChinaFees = false): array
    {
        app(\App\Services\Orders\ConsignmentSettlement::class)->assertPackages($packages);
        $packageRows = $this->calculatePackageRows($packages, $surcharges, $domesticShippingFee);
        $customer = $packages->first()->cnPackage?->order?->customer;

        if (! $customer) {
            throw new HttpException(422, 'Không xác định được khách hàng của phiếu thanh toán.');
        }

        $amounts = $this->calculateVoucherAmounts($packages, $packageRows, $surcharges, (int) $customer->id, $domesticShippingFee, $lockChinaFees);

        return [
            'customer' => $customer,
            'packages' => array_values($packageRows),
            ...$amounts,
            'payment_account' => $this->defaultPaymentAccount(),
            'transfer_content' => 'TT <ma phieu thanh toan>',
        ];
    }

    private function calculateVoucherAmounts($packages, array $packageRows, array $surcharges, int $customerId, float $domesticShippingFee, bool $lockChinaFees): array
    {
        $orders = $packages
            ->map(fn (VnPackage $package) => $package->cnPackage?->order)
            ->filter()
            ->unique(fn (Order $order) => (int) $order->id)
            ->values();

        $productTotal = (float) $orders->sum(fn (Order $order) => max(0, (float) $order->product_total_vnd));
        $productTotalCny = (float) $orders->sum(fn (Order $order) => max(0, (float) $order->product_total_cny));
        $taxLines = app(VoucherImportTax::class)->quote($packages, $customerId, $lockChinaFees);
        if ($taxLines !== []) {
            $extraOrderIds = array_diff(array_unique(array_column($taxLines, 'order_id')), $orders->modelKeys());
            $extraOrders = Order::whereIn('id', $extraOrderIds)->where('customer_id', $customerId)->get();
            abort_if($extraOrders->contains(fn ($order) => $order->service_order_kind === 'consignment'), 409,
                'Kiện có đơn ký gửi ngoài phạm vi quyết toán đã khóa. Cần đối soát kiện tại kho.');
            $orders = $orders->merge($extraOrders);
        }
        $partial = app(\App\Services\Finance\PartialPurchaseSettlement::class)->quote($packages, $taxLines !== [] ? $orders : null);
        if ($partial !== null) {
            $productTotal = (float) $partial['product_total_vnd'];
            $productTotalCny = (float) $partial['product_total_cny'];
        }
        $shippingTotal = array_sum(array_column($packageRows, 'shipping_fee'));
        $deliveryFeeTotal = $domesticShippingFee;
        $additionalChargeTotal = array_sum(array_column($packageRows, 'additional_charge_amount'))
            + $this->voucherLevelSurchargeTotal($surcharges);
        $partialItemIds = $partial === null ? [] : array_column($partial['components'], 'order_item_id');
        $chinaShipping = app(ChinaPurchaseShipping::class)->forVoucher($orders->pluck('id')->all(), $lockChinaFees, $partial !== null, $partialItemIds);
        $purchaseFees = app(\App\Services\Fees\PurchaseFeeService::class)->forVoucher($orders->pluck('id')->all(), $lockChinaFees, $partial !== null);
        $vas = app(\App\Services\Fees\ServiceChargeBilling::class)->forPackages($packages->pluck('cn_package_id')->all(), $lockChinaFees);
        $storage = app(\App\Services\Orders\ConsignmentStorage::class)->settlementLines($packages);
        $storageTotal = array_sum(array_column($storage, 'amount_vnd'));
        $duty = array_sum(array_column($taxLines, 'duty'));
        $vat = array_sum(array_column($taxLines, 'vat'));
        $grossTotal = $productTotal + $shippingTotal + $deliveryFeeTotal + $additionalChargeTotal
            + $chinaShipping['china_domestic_shipping_total'] + $purchaseFees['purchase_fee_total'] + $vas['vas_total'] + $storageTotal + $duty + $vat;
        abort_if($taxLines && $grossTotal > VoucherImportTax::MAX_VOUCHER_VND, 422, 'Tổng tiền vượt giới hạn của phiếu thanh toán.');
        $consignmentIds = $orders->where('service_order_kind', 'consignment')->pluck('id')->all();
        $shippingAdvanceCredit = 0;
        $paidDeposits = (float) $orders->where('service_order_kind', '!=', 'consignment')->sum(fn (Order $order) => max(0, (float) $order->deposit_paid_amount_vnd));
        if ($consignmentIds) {
            $byId = $packages->keyBy('id');
            $freight = [];
            foreach ($packageRows as $row) {
                if (! in_array($row['order_id'], $consignmentIds, true)) continue;
                $key = \App\Services\Finance\ConsignmentFinancialSnapshot::freightKey($row['order_id'], $byId->get($row['id'])->cn_package_id);
                $freight[$key] = app(CustomerLedgerService::class)->vnd($row['shipping_fee']);
            }
            $shippingAdvance = app(\App\Services\Orders\ConsignmentSettlement::class)->depositAllocationPreview($consignmentIds, $freight);
            $paidDeposits += $shippingAdvance['applied_vnd'];
            $shippingAdvanceCredit = $shippingAdvance['credit_vnd'];
        }
        if ($partial !== null) $paidDeposits = $partial['deposit_applied_vnd'] + ($shippingAdvance['applied_vnd'] ?? 0);
        $depositApplied = min($paidDeposits, $grossTotal);
        $afterDeposit = max(0, $grossTotal - $depositApplied);
        $creditAvailable = $this->customerCreditBalance($customerId);
        $creditApplied = min($creditAvailable, $afterDeposit);
        $totalAmount = max(0, $afterDeposit - $creditApplied);

        return [
            ...$chinaShipping,
            ...$purchaseFees,
            ...$vas,
            'storage_total' => $storageTotal,
            'storage_items' => $storage,
            'storage_quote_hash' => $storage ? \App\Services\Finance\FinancialCommandService::hash($storage) : null,
            'vas_items' => array_map(fn ($line) => ['id' => $line['id'], 'cn_package_id' => $line['cn_package_id'],
                'service_name' => $line['calculation_snapshot']['price']['name'], 'amount_vnd' => $line['amount_vnd']], $vas['vas_lines']),
            'contains_consignment' => $orders->contains(fn ($o) => $o->service_order_kind === 'consignment'),
            'partial_goods_components' => $partial['components'] ?? null,
            'legacy_deposits_by_order' => $partial['legacy_deposits_by_order'] ?? [],
            'import_duty_total' => $duty,
            'import_vat_total' => $vat,
            'customs_tax_lines' => $taxLines,
            'customs_tax_batches' => array_values(array_unique(array_column($taxLines, 'batch_code'))),
            'customs_tax_quote_hash' => $taxLines ? \App\Services\Finance\FinancialCommandService::hash($taxLines) : null,
            'order_total' => $this->money($productTotal),
            'product_total' => $this->money($productTotal),
            'product_total_cny' => round($productTotalCny, 2),
            'weight_shipping_total' => $this->money($shippingTotal),
            'delivery_fee_total' => $this->money($deliveryFeeTotal),
            'additional_charge_total' => $this->money($additionalChargeTotal),
            'surcharges' => $surcharges,
            'gross_total' => $this->money($grossTotal),
            'deposit_applied' => $this->money($depositApplied),
            'shipping_deposit_credit' => $shippingAdvanceCredit,
            'customer_credit_available' => $this->money($creditAvailable),
            'customer_credit_applied' => $this->money($creditApplied),
            'total_amount' => $this->money($totalAmount),
            'remaining_amount' => $this->money($totalAmount),
        ];
    }

    private function volumetricWeight(VnPackage $package): float
    {
        return \App\Services\Shipping\ParcelDimensions::cubicCentimetres($package->getAttributes()) / 6000;
    }

    private function parseReceivedAt(mixed $value): Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if ($value === null || trim((string) $value) === '') {
            return now();
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            throw new HttpException(422, 'Thời gian nhận tiền không hợp lệ.');
        }
    }

    private function persistVoucherItems(PaymentVoucher $voucher, array $preview): void
    {
        // Freight-only purchase previews do not carry a storage quote.
        $storage = array_key_exists('storage_items', $preview) ? $preview['storage_items'] : [];
        $storageTotal = $preview['storage_total'] ?? 0;
        abort_unless(is_array($storage) && array_is_list($storage) && is_int($storageTotal) && $storageTotal >= 0
            && (empty($preview['contains_consignment']) || array_key_exists('storage_items', $preview)),
            422, 'Dữ liệu phí lưu kho không hợp lệ.');
        $storageKeys = [];
        $lineTotal = 0;
        foreach ($storage as $line) {
            abort_unless(is_array($line) && in_array($line['site'] ?? null, ['cn', 'vn'], true)
                && is_int($line['cn_package_id'] ?? null) && $line['cn_package_id'] > 0
                && is_int($line['vn_package_id'] ?? null) && $line['vn_package_id'] > 0
                && is_int($line['billable_days'] ?? null) && $line['billable_days'] > 0
                && is_int($line['policy']['daily_vnd'] ?? null) && $line['policy']['daily_vnd'] > 0
                && is_int($line['amount_vnd'] ?? null)
                && $line['amount_vnd'] === $line['billable_days'] * $line['policy']['daily_vnd'],
                422, 'Dòng phí lưu kho không hợp lệ.');
            $key = $line['site'].':'.$line['vn_package_id'];
            abort_if(isset($storageKeys[$key]), 422, 'Dòng phí lưu kho bị trùng.');
            $storageKeys[$key] = true;
            $lineTotal += $line['amount_vnd'];
        }
        abort_unless($lineTotal === $storageTotal, 422, 'Tổng phí lưu kho không khớp.');

        foreach ($storage as $line) {
            PaymentVoucherItem::create(['payment_voucher_id' => $voucher->id, 'item_type' => 'storage_fee',
                'description' => 'Phí lưu kho '.($line['site'] === 'cn' ? 'Trung Quốc' : 'Việt Nam').' · kiện #'.$line['cn_package_id'],
                'quantity' => $line['billable_days'], 'unit_price' => $line['policy']['daily_vnd'], 'amount' => $line['amount_vnd'],
                'reference_type' => 'VnPackage', 'reference_id' => $line['vn_package_id'], 'metadata' => $line]);
        }
        app(VoucherImportTax::class)->allocate($voucher, $preview['customs_tax_lines'] ?? []);
        app(\App\Services\Fees\ServiceChargeBilling::class)->bill($voucher, $preview['vas_lines'] ?? []);
        app(\App\Services\Fees\PurchaseFeeService::class)->bill($voucher, $preview['purchase_fee_items'] ?? []);
        foreach ($preview['china_domestic_shipping_items'] as $fee) {
            $reserved = TaobaoPurchaseOrder::query()->whereKey($fee['purchase_id'])
                ->whereNull('china_shipping_voucher_id')->update(['china_shipping_voucher_id' => $voucher->id]);
            if ($reserved !== 1) {
                throw new HttpException(409, 'Phí ship Trung Quốc đã được ghi nhận trên một phiếu khác.');
            }
            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => ChinaPurchaseShipping::ITEM_TYPE,
                'description' => 'Phí vận chuyển nội địa Trung Quốc - '.$fee['purchase_code'],
                'quantity' => 1,
                'unit_price' => $fee['amount_vnd'],
                'amount' => $fee['amount_vnd'],
                'reference_type' => 'TaobaoPurchaseOrder',
                'reference_id' => $fee['purchase_id'],
                'metadata' => $fee,
            ]);
        }
        if ((float) $preview['product_total'] > 0 || ! ($preview['contains_consignment'] ?? false)) PaymentVoucherItem::query()->create([
            'payment_voucher_id' => $voucher->id,
            'item_type' => 'order_amount',
            'description' => 'Giá trị hàng hóa',
            'quantity' => 1,
            'unit_price' => $preview['product_total'],
            'amount' => $preview['product_total'],
            'reference_type' => 'PaymentVoucher',
            'reference_id' => $voucher->id,
            'metadata' => [
                'amount_cny' => number_format((float) $preview['product_total_cny'], 2, '.', ''),
                'base_amount_vnd' => (int) round((float) $preview['product_total']),
                ...(($preview['partial_goods_components'] ?? null) !== null ? ['partial_goods_components' => $preview['partial_goods_components'], 'legacy_deposits_by_order' => $preview['legacy_deposits_by_order']] : []),
            ],
        ]);

        $packageModels = $voucher->packages()->get()->keyBy(fn (PaymentVoucherPackage $package) => (string) $package->vn_package_id);
        foreach ($preview['packages'] as $row) {
            $packageModel = $packageModels->get((string) $row['id']);
            $progressive = $row['price_type'] === CrossBorderTierPricing::PROGRESSIVE;
            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => 'weight_fee',
                'description' => 'Cước Trung Quốc → Việt Nam - '.($row['tracking_number'] ?? $row['id'])
                    .($progressive ? ' (lũy tiến, '.$row['chargeable_weight'].' kg)' : ''),
                'quantity' => $progressive ? 1 : $row['chargeable_weight'],
                'unit_price' => $progressive ? $row['shipping_fee'] : $row['price_per_kg'],
                'amount' => $row['shipping_fee'],
                'reference_type' => 'PaymentVoucherPackage',
                'reference_id' => $packageModel?->id,
                'metadata' => ['vn_package_id' => $row['id'], 'price_type' => $row['price_type']]
                    + (isset($row['rate_snapshot']) ? ['cross_border_rate' => $row['rate_snapshot']] : []),
            ]);
        }

        if ((float) $preview['delivery_fee_total'] > 0) {
            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => 'domestic_shipping',
                'description' => 'Phí giao hàng nội địa Việt Nam',
                'quantity' => 1,
                'unit_price' => $preview['delivery_fee_total'],
                'amount' => $preview['delivery_fee_total'],
                'reference_type' => 'PaymentVoucher',
                'reference_id' => $voucher->id,
            ]);
        }

        foreach ($preview['surcharges'] as $surcharge) {
            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => 'surcharge',
                'description' => $surcharge['note'] ?: 'Phụ phí '.$surcharge['surcharge_type'],
                'quantity' => 1,
                'unit_price' => $surcharge['amount'],
                'amount' => $surcharge['amount'],
                'reference_type' => $surcharge['vn_package_id'] ? 'VnPackage' : null,
                'reference_id' => $surcharge['vn_package_id'],
                'metadata' => ['surcharge_type' => $surcharge['surcharge_type'], 'vn_package_id' => $surcharge['vn_package_id']],
            ]);
        }

        if ((float) $preview['deposit_applied'] > 0 || ($preview['shipping_deposit_credit'] ?? 0) > 0) {
            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => PaymentVoucherItem::TYPE_DEPOSIT_APPLIED,
                'description' => 'Tiền đặt cọc đã áp dụng',
                'quantity' => 1,
                'unit_price' => -$preview['deposit_applied'],
                'amount' => -$preview['deposit_applied'],
                'reference_type' => 'PaymentVoucher',
                'reference_id' => $voucher->id,
                'metadata' => isset($preview['shipping_deposit_credit']) ? ['shipping_deposit_credit_vnd' => $preview['shipping_deposit_credit']] : null,
            ]);
        }

        if ((float) $preview['customer_credit_applied'] > 0) {
            PaymentVoucherItem::query()->create([
                'payment_voucher_id' => $voucher->id,
                'item_type' => PaymentVoucherItem::TYPE_CUSTOMER_CREDIT,
                'description' => 'Số dư khách hàng đã áp dụng',
                'quantity' => 1,
                'unit_price' => -$preview['customer_credit_applied'],
                'amount' => -$preview['customer_credit_applied'],
                'reference_type' => 'PaymentVoucher',
                'reference_id' => $voucher->id,
            ]);
        }

        $voucher->update([
            'subtotal' => $voucher->fresh('items')->componentSubtotal(),
            'discount_amount' => $voucher->fresh('items')->itemDiscountTotal(),
        ]);
    }

    public function calculateVoucherTotal(PaymentVoucher $voucher): float
    {
        $voucher->loadMissing('items');

        return $this->money(max(0, $voucher->componentSubtotal() - $voucher->itemDiscountTotal()));
    }

    private function normalizeSurcharges(array $surcharges): array
    {
        return array_values(array_filter(array_map(function ($item) {
            $amount = (float) ($item['amount'] ?? 0);
            if ($amount <= 0) {
                return null;
            }

            abort_if(in_array($item['surcharge_type'] ?? null, VoucherImportTax::TYPES, true), 422, 'Thuế được lấy từ hồ sơ đã xác nhận.');
            return [
                'vn_package_id' => $item['vn_package_id'] ?? null,
                'surcharge_type' => $item['surcharge_type'] ?? 'other',
                'amount' => $this->money($amount),
                'note' => $item['note'] ?? null,
            ];
        }, $surcharges)));
    }

    private function normalizeDeliveryFee(array $input): float
    {
        $fee = (float) ($input['delivery_fee'] ?? 0);

        if (! is_finite($fee) || $fee < 0) {
            throw new HttpException(422, 'Phí vận chuyển nội địa Việt Nam không hợp lệ.');
        }

        return $this->money($fee);
    }

    private function packageSurchargeTotal(int $packageId, array $surcharges): float
    {
        return array_sum(array_map(fn ($item) => (int) ($item['vn_package_id'] ?? 0) === $packageId ? (float) ($item['amount'] ?? 0) : 0, $surcharges));
    }

    private function voucherLevelSurchargeTotal(array $surcharges): float
    {
        return array_sum(array_map(fn ($item) => empty($item['vn_package_id']) ? (float) ($item['amount'] ?? 0) : 0, $surcharges));
    }

    private function customerCreditBalance(int $customerId): float
    {
        return (float) $this->ledger->balance($customerId, true);
    }

    private function appendLedger(int $customerId, int $voucherId, ?int $transactionId, string $type, float $amount, string $description): CustomerBalanceLedger
    {
        $amountVnd = $this->ledger->vnd($this->money($amount));
        if (in_array($type, ['credit', 'deposit', 'refund', 'adjustment'], true)) {
            return $this->ledger->credit($customerId, $amountVnd, $type, $description, $voucherId, $transactionId, Auth::id());
        }

        return $this->ledger->debit($customerId, $amountVnd, $type, $description, $voucherId, $transactionId, Auth::id());
    }

    private function normalizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($id) => (int) $id, $ids))));
    }

    private function nextCode(string $prefix, string $table, string $column): string
    {
        $next = ((int) DB::table($table)->lockForUpdate()->count()) + 1;
        do {
            $code = $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
            $next++;
        } while (DB::table($table)->where($column, $code)->exists());

        return $code;
    }

    /**
     * Dual-write only while the guarded V2 contract migration has not run yet.
     * This keeps rolling deployments safe; after contract it becomes a no-op.
     */
    private function syncLegacyColumns(PaymentVoucher $voucher, array $values): void
    {
        $existing = array_filter(
            $values,
            fn (mixed $value, string $column) => Schema::hasColumn('payment_vouchers', $column),
            ARRAY_FILTER_USE_BOTH,
        );
        if ($existing !== []) {
            DB::table('payment_vouchers')->where('id', $voucher->id)->update($existing);
        }
    }

    private function existingInvoiceItemColumns(array $values): array
    {
        return array_filter(
            $values,
            fn (mixed $value, string $column) => Schema::hasColumn('invoice_items', $column),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function audit(string $action, object $entity, ?array $before, ?array $after, bool $systemActor = false): void
    {
        AuditLog::query()->create([
            'user_id' => $systemActor ? null : $this->staffId(),
            'action' => $action,
            'entity_type' => class_basename($entity),
            'entity_id' => $entity->id ?? null,
            'before_data' => $before,
            'after_data' => $after,
            'ip' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
            'created_at' => now(),
        ]);
    }

    private function money(float $value): float
    {
        return round($value, 0);
    }

    private function staffId(): ?int
    {
        $actor = Auth::user();

        return $actor instanceof User ? (int) $actor->id : null;
    }

    private function weight(float $value): float
    {
        return round($value, 3);
    }
}
