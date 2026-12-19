<?php

namespace App\Services\Payments;

use App\Models\AuditLog;
use App\Models\CnPackage;
use App\Models\CnPackageMeasurement;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Services\Finance\PaymentAllocationService;
use App\Services\Orders\ConsignmentReadiness;
use App\Services\Orders\ConsignmentScope;
use App\Services\Orders\OrderDepositPolicyService;
use App\Services\Shipping\CrossBorderWeight;
use App\Services\Shipping\ShippingRateService;
use App\Support\BusinessWriteGuard;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class ConsignmentShippingDeposit
{
    public static function settlementOnly(OrderConsignmentDetail $detail): bool
    {
        return ($detail->warehouse_snapshot['payment_policy'] ?? null) === 'settlement_only_v1';
    }

    public function quote(Order $order): array
    {
        abort_if(\App\Services\Orders\ConsignmentPilot::order($order), 409, \App\Services\Orders\ConsignmentPilot::MESSAGE);
        abort_if(self::settlementOnly(OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail()), 409, 'Đơn ký gửi thu chi phí thực tế khi lập phiếu thanh toán, không tạo cọc.');
        $state = app(ConsignmentReadiness::class)->inspect($order);
        abort_unless($state['ready_for_deposit'], 422, implode(' ', $state['reasons']));
        $detail = OrderConsignmentDetail::where('order_id', $order->id)->firstOrFail();
        $prior = $detail->shipping_deposit_voucher_id ? PaymentVoucher::find($detail->shipping_deposit_voucher_id) : null;
        if (self::hasZeroPolicy($detail) || ($prior && ! $prior->cancelled_at)) {
            abort_unless(app(ConsignmentScope::class)->matchesConfirmed($detail), 409, 'Phạm vi khác chính sách đã khóa; cần xử lý qua hỗ trợ.');
            return $this->withQuoteHash($detail->shipping_policy_snapshot) + ['locked' => true];
        }
        abort_if(DB::table('support_cases')->where('order_id', $order->id)->whereIn('type', ['cancel', 'cn_warehouse'])
            ->whereNotIn('status', ['closed', 'resolved', 'rejected'])->exists(), 409, 'Đơn có sự cố đang chặn vận chuyển.');
        $customer = $order->customer()->with('vipTier')->firstOrFail();
        $rows = [];
        foreach (CnPackage::whereIn('id', $state['package_ids'])->orderBy('id')->get() as $package) {
            $final = CnPackageMeasurement::where('cn_package_id', $package->id)->where('stage', 'final')->latest('id')->firstOrFail();
            $actual = CrossBorderWeight::kg($final->weight_kg);
            $volumetric = CrossBorderWeight::volumetric(['actual_length' => $final->length_cm, 'actual_width' => $final->width_cm, 'actual_height' => $final->height_cm]);
            $weight = BigDecimal::max($actual, $volumetric);
            $quote = app(ShippingRateService::class)->calculateCrossBorderFee($weight, (int) $detail->transport_service_id, (int) $detail->route_id,
                ['warehouse_id' => $detail->vn_warehouse_id, 'customer_type' => $customer->vip_group]);
            $rows[] = ['cn_package_id' => $package->id, 'tracking_number' => $package->tracking_number, 'measurement_id' => $final->id,
                'actual_kg' => (string) $actual, 'volumetric_kg' => (string) $volumetric, 'chargeable_kg' => (string) $weight,
                'shipping_fee_vnd' => (int) $quote['shipping_fee'], 'unit_price_vnd' => $quote['unit_price'], 'rate_snapshot' => $quote['rate_snapshot']];
        }
        $total = array_sum(array_column($rows, 'shipping_fee_vnd'));
        $policy = app(OrderDepositPolicyService::class)->shippingPolicy($customer, $total);
        return $this->withQuoteHash(['order_id' => $order->id, 'order_code' => $order->order_code, 'customer_id' => $customer->id,
            'customer_code' => $customer->code, 'customer_name' => $customer->name, 'route_id' => $detail->route_id,
            'cn_warehouse_id' => $detail->cn_warehouse_id, 'vn_warehouse_id' => $detail->vn_warehouse_id,
            'transport_service_id' => $detail->transport_service_id, 'scope_hash' => app(ConsignmentScope::class)->fingerprint($order->id),
            'route_name' => \App\Models\CrossBorderRoute::whereKey($detail->route_id)->value('name'),
            'transport_service_name' => DB::table('cross_border_services')->where('id', $detail->transport_service_id)->value('name'),
            'cn_warehouse_name' => DB::table('cn_warehouses')->where('id', $detail->cn_warehouse_id)->value('name'),
            'vn_warehouse_name' => DB::table('vn_warehouses')->where('id', $detail->vn_warehouse_id)->value('name'),
            'packages' => $rows, 'shipping_total_vnd' => $total, 'policy' => $policy,
            'deposit_amount_vnd' => $policy['deposit_amount_vnd'], 'remaining_shipping_vnd' => $total - $policy['deposit_amount_vnd']]);
    }

    public function create(int $orderId, array $input): PaymentVoucher
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        app(\App\Services\Auth\PermissionService::class)->authorize(Auth::user(), 'payment_vouchers.create');
        $data = Validator::make($input, ['idempotency_key' => 'required|uuid', 'scope_hash' => 'required|string|size:64', 'quote_hash' => 'required|string|size:64', 'note' => 'nullable|string|max:2000'])->validate();
        $customerId = Order::whereKey($orderId)->value('customer_id');
        return DB::transaction(function () use ($orderId, $customerId, $data) {
            Customer::lockForUpdate()->findOrFail($customerId);
            $order = Order::lockForUpdate()->findOrFail($orderId);
            abort_unless($order->service_order_kind === 'consignment' && (int) $order->customer_id === (int) $customerId, 422, 'Chỉ tạo cọc vận chuyển cho đúng đơn ký gửi.');
            $detail = OrderConsignmentDetail::where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            \App\Services\Orders\ConsignmentAccess::staff(Auth::id(), 'payment_vouchers.create', (int) $detail->cn_warehouse_id);
            abort_if(self::settlementOnly($detail), 409, 'Đơn ký gửi không yêu cầu đặt cọc.');
            abort_if(self::hasZeroPolicy($detail), 409, 'Đơn đã khóa chính sách không yêu cầu cọc; xử lý thay đổi qua hỗ trợ.');
            if ($detail->shipping_deposit_voucher_id) {
                $prior = PaymentVoucher::lockForUpdate()->findOrFail($detail->shipping_deposit_voucher_id);
                if (! $prior->cancelled_at) {
                    abort_unless(app(ConsignmentScope::class)->matchesConfirmed($detail), 409, 'Phạm vi hàng đã thay đổi; cần đối soát nghĩa vụ cũ.');
                    abort_unless(hash_equals($this->withQuoteHash($detail->shipping_policy_snapshot)['quote_hash'], $data['quote_hash']), 409, 'Dự toán khác phiếu đã khóa; tải lại để đối chiếu.');
                    return $prior;
                }
                abort_if($prior->paid_amount > 0, 409, 'Cọc cũ có thanh toán; cần xử lý tài chính trước.');
            }
            abort_if(PaymentVoucher::where('request_uuid', $data['idempotency_key'])->exists(), 409, 'Mã tạo phiếu đã được dùng cho nghĩa vụ khác.');
            $quote = $this->quote($order);
            abort_unless(hash_equals($quote['scope_hash'], $data['scope_hash']), 409, 'Phạm vi/cân đo đã thay đổi; tải lại dự toán.');
            abort_unless(hash_equals($quote['quote_hash'], $data['quote_hash']), 409, 'Bảng giá hoặc chính sách cọc đã thay đổi; tải lại và xác nhận dự toán mới.');
            abort_unless($quote['deposit_amount_vnd'] > 0, 422, 'Chính sách không yêu cầu cọc; không tạo phiếu giá trị 0.');
            $account = app(PaymentVoucherService::class)->defaultPaymentAccount();
            abort_unless($account, 422, 'Chưa cấu hình tài khoản nhận thanh toán.');
            $code = 'VC-'.Str::upper((string) Str::ulid());
            $voucher = PaymentVoucher::create(['voucher_code' => $code, 'request_uuid' => $data['idempotency_key'], 'voucher_type' => 'shipping_deposit',
                'order_id' => $orderId, 'customer_id' => $customerId, 'created_by' => Auth::id(), 'vn_warehouse_id' => $detail->vn_warehouse_id,
                'payment_method_expected' => 'bank_transfer', 'payment_account_id' => $account->id, 'bank_name_snapshot' => $account->bank_name,
                'bank_code_snapshot' => $account->bank_code, 'bank_account_number_snapshot' => $account->account_number,
                'bank_account_holder_snapshot' => $account->account_holder, 'bank_branch_name_snapshot' => $account->branch_name,
                'currency' => 'VND', 'transfer_content' => 'COCVC '.$code, 'status' => PaymentVoucher::STATUS_WAITING_PAYMENT,
                'subtotal' => $quote['deposit_amount_vnd'], 'discount_amount' => 0, 'total_amount' => $quote['deposit_amount_vnd'], 'paid_amount' => 0, 'note' => $data['note'] ?? null]);
            PaymentVoucherItem::create(['payment_voucher_id' => $voucher->id, 'item_type' => 'shipping_deposit', 'description' => 'Đặt cọc vận chuyển '.$order->order_code,
                'quantity' => 1, 'unit_price' => $quote['deposit_amount_vnd'], 'amount' => $quote['deposit_amount_vnd'], 'reference_type' => 'Order', 'reference_id' => $orderId,
                'metadata' => $quote + ['deposit_percent' => $quote['policy']['percent'], 'base_amount_vnd' => $quote['shipping_total_vnd']]]);
            $detail->update(['shipping_deposit_voucher_id' => $voucher->id, 'shipping_policy_snapshot' => $quote, 'confirmed_scope_hash' => $quote['scope_hash'], 'confirmed_scope_version' => $detail->declaration_version]);
            app(PaymentAllocationService::class)->initialize($voucher);
            app(DepositPaymentAutomationService::class)->prepare($voucher);
            AuditLog::create(['user_id' => Auth::id(), 'action' => 'shipping_deposit_created', 'entity_type' => 'PaymentVoucher', 'entity_id' => $voucher->id,
                'after_data' => $quote + ['voucher_id' => $voucher->id], 'created_at' => now()]);
            return $voucher->fresh();
        }, 3);
    }

    public static function hasZeroPolicy(OrderConsignmentDetail $detail): bool
    {
        return ! $detail->shipping_deposit_voucher_id && ($detail->shipping_policy_snapshot['zero_deposit_confirmed'] ?? false) === true
            && ($detail->shipping_policy_snapshot['deposit_amount_vnd'] ?? null) === 0 && filled($detail->confirmed_scope_hash);
    }

    public function confirmZeroDeposit(int $orderId, array $input): array
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $data = Validator::make($input, ['idempotency_key' => 'required|uuid', 'scope_hash' => 'required|string|size:64', 'quote_hash' => 'required|string|size:64'])->validate();
        app(\App\Services\Auth\PermissionService::class)->authorize(Auth::user(), 'payment_vouchers.create');
        $customerId = Order::whereKey($orderId)->value('customer_id');
        return DB::transaction(function () use ($orderId, $customerId, $data) {
            Customer::lockForUpdate()->findOrFail($customerId);
            $order = Order::lockForUpdate()->findOrFail($orderId);
            abort_unless($order->service_order_kind === 'consignment' && (int) $order->customer_id === (int) $customerId, 422);
            $detail = OrderConsignmentDetail::where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            \App\Services\Orders\ConsignmentAccess::staff(Auth::id(), 'payment_vouchers.create', (int) $detail->cn_warehouse_id);
            $quote = $this->quote($order);
            abort_unless($quote['deposit_amount_vnd'] === 0 && hash_equals($quote['scope_hash'], $data['scope_hash']), 409, 'Chỉ xác nhận không yêu cầu cọc khi dự toán hiện hành có số tiền cọc bằng 0.');
            abort_unless(hash_equals($quote['quote_hash'], $data['quote_hash']), 409, 'Dự toán đã thay đổi; tải lại trước khi xác nhận.');
            if (! self::hasZeroPolicy($detail)) {
                if ($detail->shipping_deposit_voucher_id) {
                    $prior = PaymentVoucher::lockForUpdate()->findOrFail($detail->shipping_deposit_voucher_id);
                    abort_unless($prior->cancelled_at && (int) $prior->paid_amount === 0, 409, 'Cần xử lý phiếu cọc cũ trước.');
                }
                $quote += ['zero_deposit_confirmed' => true, 'confirmed_at' => now()->toIso8601String(), 'confirmed_by' => Auth::id()];
                $detail->update(['shipping_deposit_voucher_id' => null, 'shipping_policy_snapshot' => $quote,
                    'confirmed_scope_hash' => $quote['scope_hash'], 'confirmed_scope_version' => $detail->declaration_version]);
                AuditLog::create(['user_id' => Auth::id(), 'action' => 'shipping_zero_deposit_confirmed', 'entity_type' => 'Order', 'entity_id' => $orderId,
                    'after_data' => $quote + ['idempotency_key' => $data['idempotency_key']], 'created_at' => now()]);
            }
            return ['deposit_required' => false, 'order_id' => $orderId, 'shipping_policy_snapshot' => $detail->fresh()->shipping_policy_snapshot];
        }, 3);
    }

    private function withQuoteHash(array $quote): array
    {
        if (! isset($quote['quote_hash'])) $quote['quote_hash'] = \App\Services\Finance\FinancialCommandService::hash($quote);
        return $quote;
    }
}
