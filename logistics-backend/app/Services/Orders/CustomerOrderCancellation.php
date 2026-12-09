<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerBalanceLedger;
use App\Models\CustomerNotification;
use App\Models\CustomerPaymentIntent;
use App\Models\Order;
use App\Models\SupportCase;
use App\Services\Support\CaseWorkflow;
use App\Services\Support\SupportCatalog;
use App\Services\Payments\PaymentVoucherService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerOrderCancellation
{
    public function canRequest(Order $order): bool
    {
        return in_array($order->status, ['pending', 'awaiting_deposit', 'deposited', 'purchasing', 'awaiting_tracking', 'waiting_cn_warehouse', 'receiving', 'shipped'], true);
    }

    public const REASONS = [
        'no_longer_needed' => 'Không còn nhu cầu mua hàng',
        'wrong_order' => 'Đặt nhầm sản phẩm, số lượng hoặc phân loại',
        'change_product' => 'Muốn thay đổi sản phẩm hoặc nhà cung cấp',
        'other' => 'Lý do khác',
    ];

    public function normalizeReason(array $data): array
    {
        if (! isset($data['reason_code'])) return $data;
        $detail = trim($data['reason_detail'] ?? '');
        return [...$data, 'reason_detail' => $detail,
            'reason' => $data['reason_code'] === 'other' ? $detail : self::REASONS[$data['reason_code']]];
    }

    public function inspect(Order $order): array
    {
        return $this->inspectMany(new \Illuminate\Database\Eloquent\Collection([$order]))[$order->id];
    }

    /** One set of bounded source reads for the whole visible page; also used under the cancel lock. */
    public function inspectMany(\Illuminate\Database\Eloquent\Collection $orders): array
    {
        if ($orders->isEmpty()) return [];
        $ready = Schema::hasTable('order_purchase_assignments');
        $orders->load([...($ready ? ['purchaseAssignment'] : []), 'taobaoPurchaseOrders', 'orderTrackings',
            'cnPackages', 'deliveryRequests.shipments' => fn ($q) => $q->withTrashed(), 'invoices', 'shippingTasks', 'paymentVouchers.transactions', 'paymentVouchers.items',
            'paymentVouchers.packages', 'paymentVouchers.deliveryRequest', 'paymentVouchers.collectionAuthorization']);
        $ids = $orders->modelKeys();
        $voucherIds = $orders->flatMap(fn ($o) => $o->paymentVouchers->modelKeys())->all();
        $intents = CustomerPaymentIntent::whereIn('payment_voucher_id', $voucherIds)->get();
        $webhooks = DB::table('sepay_webhook_events')->whereIn('payment_intent_id', $intents->modelKeys())
            ->whereNotIn('status', ['rejected', 'ignored'])->pluck('payment_intent_id')->all();
        $ledgers = CustomerBalanceLedger::whereIn('payment_voucher_id', $voucherIds)->pluck('payment_voucher_id')->all();
        $packageOrders = DB::table('cn_package_items')->join('order_items', 'order_items.id', '=', 'cn_package_items.order_item_id')
            ->whereIn('order_items.order_id', $ids)->pluck('order_items.order_id')->all();
        $refundOrders = DB::table('refund_requests')->join('support_cases', 'support_cases.id', '=', 'refund_requests.support_case_id')
            ->whereIn('support_cases.order_id', $ids)->where('refund_requests.status', '!=', 'rejected')->pluck('support_cases.order_id')->all();
        $workOrders = DB::table('case_work_items')->join('support_cases', 'support_cases.id', '=', 'case_work_items.support_case_id')
            ->whereIn('support_cases.order_id', $ids)->whereNotIn('case_work_items.status', ['completed', 'cancelled', 'rejected'])
            ->whereNotIn('support_cases.status', CaseWorkflow::TERMINAL)->pluck('support_cases.order_id')->all();
        $cases = SupportCase::whereIn('order_id', $ids)->where('type', 'cancel')->whereNotIn('status', CaseWorkflow::TERMINAL)
            ->where(fn ($q) => $q->whereNull('source_key')->orWhere('source_key', 'not like', 'incident:%'))->orderBy('id')->get();
        // Resolve each candidate's scope once, rather than once per visible order.
        $wholeCases = $cases->filter(fn ($case) => app(SupportCatalog::class)->context($case) === [])->groupBy('order_id');
        $out = [];
        foreach ($orders as $order) {
            $checks = [];
            $block = function (bool $ok, string $key, string $label) use (&$checks) {
                $checks[] = ['key' => $key, 'passed' => $ok, 'label' => $label];
            };
            $block($ready, 'ownership_ready', 'Chưa xác minh được dữ liệu tiếp nhận mua hàng');
            $block($order->creation_source === Order::SOURCE_CUSTOMER_PORTAL && (bool) $order->submitted_at, 'known_submission', 'Chưa xác minh được nguồn gửi đơn từ tài khoản khách');
            $block(in_array($order->status, ['pending', 'awaiting_deposit'], true), 'early_status', 'Trạng thái đơn không còn cho phép tự hủy');
            $assignment = $ready ? $order->purchaseAssignment : null;
            $block(! $assignment?->accepted_at && ! $assignment?->started_at, 'not_started', 'Nhân viên đã tiếp nhận hoặc bắt đầu xử lý');
            $block($order->taobaoPurchaseOrders->isEmpty(), 'no_purchase', 'Đơn đã có giao dịch mua tại shop');
            $block($order->orderTrackings->isEmpty() && $order->cnPackages->isEmpty() && ! in_array($order->id, $packageOrders), 'no_goods', 'Đơn đã có vận đơn hoặc kiện hàng');
            $block($order->deliveryRequests->every(fn ($request) => app(PurchaseCheckout::class)->isUntouchedSelection($order, $request))
                && $order->shippingTasks->isEmpty(), 'no_delivery', 'Đơn đã có tác vụ xuất hoặc giao hàng');
            $block($order->invoices->isEmpty(), 'no_invoice', 'Đơn đã có nghĩa vụ hóa đơn cần kiểm tra');
            $block(! $order->exchange_rate_locked_at && ! $order->deposit_paid_at && ! in_array($order->deposit_status, ['paid', 'partial_paid'], true) && (int) $order->deposit_paid_amount_vnd === 0, 'order_finance', 'Đơn đã chốt xử lý mua hoặc ghi nhận cọc');
            $vouchers = $order->paymentVouchers;
            $clear = $vouchers->every(fn ($v) => $v->voucher_type === 'deposit' && (int) $v->customer_id === (int) $order->customer_id
                && in_array($v->status, ['draft', 'waiting_payment', 'cancelled'], true) && (float) $v->paid_amount === 0.0 && (float) $v->customer_credit_applied === 0.0
                && ! $v->transactions->contains(fn ($t) => ! in_array($t->status, ['cancelled', 'failed', 'rejected'], true))
                && $v->packages->isEmpty() && ! $v->deliveryRequest && ! $v->collectionAuthorization);
            $block($clear, 'no_obligation', 'Có khoản thu, tiền ví hoặc nghĩa vụ cần quyết toán');
            $ownIds = $vouchers->modelKeys();
            $ownIntents = $intents->whereIn('payment_voucher_id', $ownIds);
            $block(! $ownIntents->contains(fn ($i) => in_array($i->status, ['pending', 'completed'], true)) && ! array_intersect($ownIntents->modelKeys(), $webhooks), 'no_payment_race', 'Có yêu cầu thanh toán hoặc giao dịch đến đang chờ xử lý');
            $block(! array_intersect($ownIds, $ledgers), 'no_ledger', 'Đã phát sinh sổ cái liên quan cần kiểm tra');
            $block(! in_array($order->id, $refundOrders), 'no_refund', 'Có khoản hoàn đang xử lý');
            $existing = $wholeCases->get($order->id)?->first(fn ($c) => (int) $c->customer_id === (int) $order->customer_id);
            $block(! $existing && ! in_array($order->id, $workOrders), 'no_open_cancellation', 'Có hồ sơ hủy hoặc công việc nghiệp vụ đang xử lý');
            $failed = collect($checks)->firstWhere('passed', false);
            $requestable = $this->canRequest($order);
            $out[$order->id] = ['can_self_cancel' => ! $failed, 'eligible' => ! $failed, 'can_request' => $requestable,
                'reason_code' => $failed['key'] ?? 'eligible', 'checked_at' => now()->toISOString(),
                'recommended_action' => ! $failed ? 'self_cancel' : ($requestable ? 'support_request' : null),
                'existing_case' => $existing?->only(['id', 'code']),
                'reason' => $failed ? $failed['label'].': cần CSKH xác minh.' : 'Hệ thống đã kiểm tra: đơn chưa bắt đầu mua hàng và chưa có khoản thu cần xử lý.',
                'checks' => $checks, 'order' => $order->only(['id', 'order_code', 'status']), 'confirmed_vnd' => (int) $vouchers->sum('paid_amount')];
        }
        return $out;
    }

    public function cancel(Order $source, CustomerAccount $account, array $data): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = $this->normalizeReason($data);

        return DB::transaction(function () use ($source, $account, $data) {
            Customer::lockForUpdate()->findOrFail($account->customer_id);
            $order = Order::where('customer_id', $account->customer_id)->lockForUpdate()->findOrFail($source->id);
            $fingerprint = ['reason' => $data['reason'], 'customer_account_id' => $account->id];
            if (isset($data['reason_code'])) $fingerprint += ['reason_code' => $data['reason_code'], 'reason_detail' => $data['reason_detail']];
            $hash = hash('sha256', json_encode($fingerprint));
            $existing = AuditLog::where('entity_type', 'Order')->where('entity_id', $order->id)->where('action', 'customer_self_cancel')->where('after_data->idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless($existing->after_data['request_hash'] === $hash, 409, 'Mã hủy đã dùng với nội dung khác.');

                return ['order' => $order->only(['id', 'order_code', 'status']), 'cancelled' => true];
            }
            $order->paymentVouchers()->orderBy('id')->lockForUpdate()->get();
            $order->deliveryRequests()->orderBy('id')->lockForUpdate()->get();
            $result = $this->inspect($order);
            abort_unless($result['can_self_cancel'], 422, $result['reason']);
            $before = $order->only(['status', 'deposit_status', 'deposit_remaining_amount_vnd']);
            app(PaymentVoucherService::class)->cancelUnpaidForCustomerOrder($order, $data['reason']);
            app(PurchaseCheckout::class)->cancelUntouchedSelections($order, $account->id, $data['reason']);
            $order->update(['status' => 'cancelled', 'deposit_status' => 'cancelled', 'deposit_remaining_amount_vnd' => 0]);
            AuditLog::create(['action' => 'customer_self_cancel', 'entity_type' => 'Order', 'entity_id' => $order->id, 'before_data' => $before, 'after_data' => [...$order->only(array_keys($before)), 'reason' => $data['reason'], 'reason_code' => $data['reason_code'] ?? 'legacy', 'reason_detail' => $data['reason_detail'] ?? null, 'customer_id' => $account->customer_id, 'mechanism' => 'customer_self_cancel', 'customer_account_id' => $account->id, 'idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash], 'created_at' => now()]);
            CustomerNotification::create(['customer_id' => $account->customer_id, 'order_id' => $order->id, 'type' => 'order_cancelled', 'channel' => 'in_app', 'status' => 'sent', 'title' => 'Đã hủy đơn '.$order->order_code, 'body' => 'Đơn chưa bắt đầu xử lý đã được hủy theo xác nhận của bạn. Không phát sinh hoàn tiền.', 'action_url' => '/tai-khoan/don-mua-ho/chi-tiet?id='.$order->id, 'idempotency_key' => 'customer-cancel:'.$order->id, 'sent_at' => now()]);

            return ['order' => $order->only(['id', 'order_code', 'status']), 'cancelled' => true];
        }, 3);
    }
}
