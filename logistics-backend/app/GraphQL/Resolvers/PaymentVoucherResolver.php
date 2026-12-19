<?php

namespace App\GraphQL\Resolvers;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderDepositPolicySnapshot;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\SepayWebhookEvent;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\CustomerNotificationService;
use App\Services\Payments\DepositPaymentAutomationService;
use App\Services\Payments\PaymentVoucherService;
use App\Support\BusinessDay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PaymentVoucherResolver
{
    public function __construct(
        private readonly PaymentVoucherService $service,
        private readonly CustomerFinanceService $finance,
        private readonly CustomerNotificationService $notifications,
        private readonly DepositPaymentAutomationService $automation,
    ) {}

    public function automation(PaymentVoucher $voucher): array
    {
        $intent = $voucher->paymentIntents()->where('provider', 'sepay')->with(['paymentAccount', 'webhookEvents'])->latest('id')->first();
        $payload = $intent ? $this->finance->qrPayload($intent) : null;
        $event = $intent?->webhookEvents->sortByDesc('id')->first();
        $reviewEvent = SepayWebhookEvent::query()->whereHas('intent', fn ($query) => $query
            ->where('payment_voucher_id', $voucher->id)->where('provider', 'sepay'))
            ->where('status', 'reconciliation_needed')->latest('id')->first();

        return [
            'enabled' => config('sepay.enabled') === true && config('sepay.webhook_enabled') === true
                && ($voucher->voucher_type === 'deposit' ? $this->automation->enabled() : config('sepay.direct_voucher_payment_enabled') === true),
            'manual_bank_blocked' => $this->service->manualBankConfirmationBlocked($voucher),
            'intent' => $payload ? [
                ...$payload,
                // CustomerFinanceService::qrPayload() is also returned by the
                // REST customer portal, so its dates are ISO-8601 strings.
                // Lighthouse's DateTime scalar expects DateTimeInterface here;
                // passing those strings makes the whole parent order query fail
                // with "Unexpected data found / Trailing data".
                'expires_at' => $intent->expires_at,
                'created_at' => $intent->created_at,
                'completed_at' => $intent->completed_at,
                'bank_name' => $payload['bank']['name'] ?? null,
                'bank_code' => $payload['bank']['code'] ?? null,
                'account_number' => $payload['bank']['account_number'] ?? null,
                'account_holder' => $payload['bank']['account_holder'] ?? null,
            ] : null,
            'review_event' => $reviewEvent,
            'latest_event' => $event ? [
                'provider_transaction_id' => $event->provider_transaction_id,
                'status' => $event->status,
                'reconciliation_reason' => $event->reconciliation_reason,
                'amount_vnd' => $event->amount_vnd,
                'occurred_at' => $event->occurred_at,
                'processed_at' => $event->processed_at,
            ] : null,
            'notifications' => $voucher->customerNotifications()->latest('id')->limit(50)->get(),
        ];
    }

    public function financialDocuments(PaymentVoucher $voucher): array
    {
        return app(\App\Services\Finance\FinancialReadService::class)->voucherDocuments($voucher);
    }

    public function eligiblePackages($_, array $args)
    {
        return $this->service->eligiblePackages($args['filter'] ?? []);
    }

    public function taxReadiness($_, array $args): array
    {
        $ids = Validator::make($args, [
            'package_ids' => ['required', 'array', 'min:1', 'max:200'],
            'package_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ])->validate()['package_ids'];
        $packages = $this->service->eligiblePackages()->whereKey($ids)->get();
        $rows = app(\App\Services\Payments\VoucherImportTax::class)->eligibility($packages);

        return array_map(fn ($id) => $rows[$id] ?? ['package_id' => $id, 'batch_id' => null, 'state' => 'not_applicable',
            'eligible' => false, 'reason' => 'package_unavailable', 'message' => 'Vận đơn không còn trong danh sách chờ lập phiếu. Vui lòng tải lại.'], $ids);
    }

    public function preview($_, array $args): array
    {
        return $this->service->preview($args['input'] ?? []);
    }

    public function defaultPaymentAccount()
    {
        return $this->service->defaultPaymentAccount();
    }

    public function list($_, array $args)
    {
        $filter = $args['filter'] ?? [];

        return PaymentVoucher::query()
            ->with(['customer', 'creator', 'warehouse'])
            ->when($filter['customer_id'] ?? null, fn ($query, $value) => $query->where('customer_id', $value))
            ->when($filter['status'] ?? null, fn ($query, $value) => $query->where('status', $value))
            ->when($filter['voucher_code'] ?? null, fn ($query, $value) => $query->where('voucher_code', 'like', '%'.trim($value).'%'))
            ->when($filter['created_by'] ?? null, fn ($query, $value) => $query->where('created_by', $value))
            ->tap(fn ($query) => BusinessDay::constrain($query, 'created_at', $filter['created_from'] ?? null, $filter['created_to'] ?? null))
            ->orderByDesc('created_at');
    }

    public function show($_, array $args)
    {
        return PaymentVoucher::query()
            ->with($this->service->voucherRelations())
            ->findOrFail($args['id']);
    }

    public function transactions($_, array $args)
    {
        return PaymentTransaction::query()
            ->where('payment_voucher_id', $args['payment_voucher_id'])
            ->orderByDesc('received_at')
            ->get();
    }

    public function invoice($_, array $args)
    {
        return Invoice::query()
            ->with('items')
            ->where('payment_voucher_id', $args['payment_voucher_id'])
            ->first();
    }

    public function auditLogs($_, array $args)
    {
        return AuditLog::query()
            ->where('entity_type', 'PaymentVoucher')
            ->where('entity_id', $args['payment_voucher_id'])
            ->orderByDesc('created_at')
            ->get();
    }

    public function create($_, array $args)
    {
        return $this->service->create($args['input'] ?? []);
    }

    public function notifyPickupWarehouseChange($_, array $args): bool
    {
        Validator::make($args, ['package_ids' => 'required|array|min:1|max:100'])->validate();
        $this->service->notifyPickupWarehouseChange($args['package_ids']);

        return true;
    }

    public function createDeposit($_, array $args)
    {
        if (Schema::hasTable('order_deposit_policy_snapshots')) {
            $order = Order::query()->findOrFail($args['order_id']);
            if ((string) $order->status === 'pending' && ! OrderDepositPolicySnapshot::query()->where('order_id', $order->id)->exists()) {
                throw new HttpException(422, 'Phải đánh giá rủi ro trước khi phát hành phiếu đặt cọc.');
            }
        }

        return $this->service->createDepositVoucher($args['order_id'], $args['deposit_percent'] ?? null);
    }

    public function confirmTransaction($_, array $args)
    {
        try {
            return $this->service->confirmTransaction($args['payment_voucher_id'], $args['input'] ?? []);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            throw new \App\Exceptions\ManualPaymentException($exception->getMessage(), $exception->getStatusCode());
        }
    }

    public function sendReminder($_, array $args)
    {
        $voucher = PaymentVoucher::query()->findOrFail($args['payment_voucher_id']);

        return $this->notifications->remind($voucher);
    }

    public function cancel($_, array $args)
    {
        return $this->service->cancel($args['id'], $args['reason'] ?? '');
    }

    public function issueInvoice($_, array $args)
    {
        return DB::transaction(fn () => $this->service->issueInvoice($args['payment_voucher_id']));
    }
}
