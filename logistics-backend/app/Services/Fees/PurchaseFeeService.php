<?php

namespace App\Services\Fees;

use App\Models\AuditLog;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Models\OrderServiceCharge;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherItem;
use App\Services\Orders\OrderPricingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PurchaseFeeService
{
    public function __construct(private PurchaseFeeCalculator $calculator) {}

    public function installed(): bool
    {
        return Schema::hasTable('order_service_charges');
    }

    /** Called only by actual purchase intake handlers, never inferred from provenance/platform. */
    public function enrollPurchase(Order $order): void
    {
        if (! config('purchase_fees.enabled')) {
            return;
        }
        abort_if($order->service_order_kind === 'consignment', 422, 'Đơn ký gửi không áp dụng phí mua hộ.');
        abort_unless($this->installed(), 503, 'Phí mua hộ chưa được triển khai cấu trúc dữ liệu.');
        $order->forceFill(['service_order_kind' => 'purchase', 'purchase_fee_eligible' => true])->save();
        if (\App\Services\Finance\FinancialSchema::enrollmentEnabled() && ! $order->financial_policy_version) {
            $order->forceFill(['financial_policy_version' => (int) config('financial_adjustments.policy_version')])->save();
        }
    }

    public function activeCard(bool $locking = false): ?FeeRateCard
    {
        if (! $this->installed()) {
            return null;
        }
        $service = DB::table('fee_services')->where('code', 'PURCHASE')->where('is_active', true);
        $id = ($locking ? $service->lockForUpdate() : $service)->value('id');
        if (! $id) {
            return null;
        }
        $at = now();
        $cards = FeeRateCard::with(['details' => function ($query) use ($locking) {
            if ($locking) {
                $query->lockForUpdate();
            }
        }])->where('service_id', $id)->when($locking, fn ($q) => $q->lockForUpdate())
            ->where('status', 'published')->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))->limit(2)->get();
        abort_if($cards->count() > 1, 422, 'Có nhiều biểu phí mua hộ cùng hiệu lực.');

        return $cards->first();
    }

    public function catalogue(): array
    {
        if (! config('purchase_fees.enabled')) {
            return ['status' => 'disabled', 'message' => 'Chính sách phí mua hộ chưa kích hoạt.'];
        }
        $card = $this->activeCard();

        return $card ? ['status' => 'available', 'card' => $card->only(['id', 'name', 'version', 'calculation_method', 'effective_from', 'effective_to']), 'details' => $card->details->toArray(), 'message' => $card->calculation_method === 'progressive_tier'
                ? 'Phí mua hộ được tính lũy tiến từng phần theo giá trị tiền hàng của đơn. Mỗi phần giá trị được áp dụng mức phí tương ứng với từng bậc.'
                : 'Áp dụng một tỷ lệ cho toàn bộ tiền hàng của đơn.']
            : ['status' => 'unavailable', 'message' => 'Chưa có bảng giá mua hộ hợp lệ.'];
    }

    public function quote(?int $base, bool $enrolled = false): array
    {
        if (! config('purchase_fees.enabled') && ! $enrolled) {
            return ['status' => 'disabled', 'message' => 'Chính sách phí mua hộ chưa kích hoạt.'];
        }
        if ($base === null) {
            return ['status' => 'unavailable', 'message' => 'Chưa đủ giá sản phẩm hoặc tỷ giá để tính phí mua hộ.'];
        }
        $card = $this->activeCard();
        if (! $card) {
            return ['status' => 'unavailable', 'message' => 'Chưa có bảng giá mua hộ hợp lệ.'];
        }
        $fee = $this->calculator->calculate($base, $card->details->toArray(), $card->calculation_method);

        return [...$fee, 'quote_token' => $this->token($card, $fee), 'final_amount_vnd' => $fee['gross_amount_vnd'], 'status' => 'estimated', 'rate_card_id' => $card->id,
            'rate_detail_id' => $fee['band']['id'] ?? null, 'rate_card_name' => $card->name, 'version' => $card->version,
            'calculation_method' => $card->calculation_method, 'rounding' => 'HALF_UP', 'message' => 'Phí dự kiến; được khóa khi xác nhận đơn.'];
    }

    private function token(FeeRateCard $card, array $fee): string
    {
        return hash('sha256', json_encode([$card->id, $card->version, $card->calculation_method,
            $fee['base_amount_vnd'], $fee['gross_amount_vnd'], $fee['tiers'] ?? []], JSON_THROW_ON_ERROR));
    }

    public function forOrder(Order $order, bool $financialDetails = false): array
    {
        if ($this->installed() && ($charge = OrderServiceCharge::where('charge_key', 'PURCHASE:'.$order->id)->first())) {
            return [...$charge->calculation_snapshot, ...$charge->only(['id', 'status', 'base_amount_vnd', 'percentage', 'gross_amount_vnd', 'discount_amount_vnd', 'final_amount_vnd', 'active_voucher_id']),
                ...($financialDetails ? ['financial'=>app(\App\Services\Finance\FinancialReadService::class)->orderSummary($order)] : [])];
        }
        if (! $order->purchase_fee_eligible || $order->service_order_kind !== 'purchase') {
            return ['status' => 'not_applicable', 'message' => 'Đơn không thuộc chính sách phí mua hộ mới.'];
        }
        if($order->status==='cancelled')return ['status'=>'cancelled','final_amount_vnd'=>0,'message'=>'Đơn hủy trước khi khóa phí, không phát sinh phí mua hộ.'];
        $pricing = app(OrderPricingService::class);
        $rate = $order->exchange_rate_locked_at ? $order->exchange_rate : $pricing->getActiveExchangeRate()?->rate;
        $known = $rate && $order->items()->exists() && ! $order->items()->where(fn ($q) => $q->whereNull('price_cny')->orWhere('price_cny', '<=', 0))->exists();

        return $this->quote($known ? ($order->exchange_rate_locked_at ? (int) $order->product_total_vnd : $pricing->orderProductTotals($order, (string) $rate)['product_total_vnd']) : null, true);
    }

    /** Caller owns the order lock in the exchange-rate confirmation transaction. */
    public function confirm(Order $order, ?string $expected = null): ?OrderServiceCharge
    {
        if (! $order->purchase_fee_eligible || $order->service_order_kind !== 'purchase') {
            return null;
        }

        return DB::transaction(fn () => $this->confirmLocked(Order::lockForUpdate()->findOrFail($order->id), $expected));
    }

    private function confirmLocked(Order $order, ?string $expected): ?OrderServiceCharge
    {
        if (! $order->purchase_fee_eligible || $order->service_order_kind !== 'purchase') {
            return null;
        }
        abort_if($order->status === 'cancelled', 409, 'Không xác nhận phí cho đơn đã hủy.');
        // An enrolled agreement remains enforceable if new enrollment is later disabled.
        abort_unless($this->installed(), 503, 'Thiếu cấu trúc phí mua hộ; không thể xác nhận.');
        $existing = OrderServiceCharge::where('charge_key', 'PURCHASE:'.$order->id)->lockForUpdate()->first();
        if ($existing) {
            abort_if($existing->status === 'cancelled', 409, 'Khoản phí đã hủy; cần CSKH đối soát trước khi xác nhận lại.');

            return $existing;
        }
        abort_unless($order->exchange_rate_locked_at, 422, 'Cần khóa tỷ giá trước khi xác nhận phí.');
        abort_unless($order->items()->exists(), 422, 'Đơn chưa có sản phẩm; không thể khóa phí mua hộ.');
        abort_if($order->items()->where(fn ($q) => $q->whereNull('price_cny')->orWhere('price_cny', '<=', 0))->exists(), 422, 'Giá sản phẩm chưa xác định; không thể khóa phí.');
        $card = $this->activeCard(true);
        abort_unless($card, 422, 'Chưa có biểu phí mua hộ hợp lệ; không thể xác nhận đơn.');
        $fee = $this->calculator->calculate((int) $order->product_total_vnd, $card->details->toArray(), $card->calculation_method);
        if ($expected !== null || $card->calculation_method === 'progressive_tier') {
            abort_unless(hash_equals($this->token($card, $fee), $expected ?? ''), 409,
                'Dự toán phí mua hộ đã thay đổi hoặc chưa được xem. Vui lòng tải lại và xác nhận phí mới.');
        }
        $snapshot = [...$fee, 'rate_card_id' => $card->id, 'rate_card_name' => $card->name, 'version' => $card->version,
            'rate_detail_id' => $fee['band']['id'] ?? null, 'exchange_rate' => (string) $order->exchange_rate, 'calculation_method' => $card->calculation_method, 'rounding' => 'HALF_UP'];
        $charge = OrderServiceCharge::create(['order_id' => $order->id, 'service_id' => $card->service_id, 'rate_card_id' => $card->id, 'rate_detail_id' => $fee['band']['id'] ?? null,
            'charge_key' => 'PURCHASE:'.$order->id, 'base_amount_vnd' => $fee['base_amount_vnd'], 'percentage' => $fee['percentage'],
            'gross_amount_vnd' => $fee['gross_amount_vnd'], 'final_amount_vnd' => $fee['gross_amount_vnd'], 'status' => 'confirmed',
            'calculation_snapshot' => $snapshot, 'confirmed_by' => Auth::id(), 'confirmed_at' => now()]);
        $this->audit($charge, 'purchase_fee_confirmed');

        return $charge;
    }

    public function forVoucher(array $orderIds, bool $lock, bool $allowPreviouslyBilled = false): array
    {
        if (! $this->installed()) {
            return ['purchase_fee_total' => 0, 'purchase_fee_items' => []];
        }
        $query = OrderServiceCharge::whereIn('order_id', $orderIds)->where('charge_key', 'like', 'PURCHASE:%')->whereIn('status', ['confirmed', 'billed'])->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $charges = $query->get();
        foreach ($charges as $charge) {
            abort_if($charge->active_voucher_id && ! $allowPreviouslyBilled, 409, 'Phí mua hộ của đơn đã nằm trên phiếu khác. Không hỗ trợ chia phiếu cùng đơn.');
        }
        foreach (Order::whereIn('id', $orderIds)->where('purchase_fee_eligible', true)->where('service_order_kind', 'purchase')->get() as $order) {
            abort_unless($charges->contains('order_id', $order->id) || OrderServiceCharge::where('order_id', $order->id)->where('status', 'waived')->exists(), 422, 'Đơn chưa có phí mua hộ được xác nhận.');
        }

        if ($allowPreviouslyBilled) $charges = $charges->whereNull('active_voucher_id')->values();
        return ['purchase_fee_total' => $charges->sum('final_amount_vnd'), 'purchase_fee_items' => $charges->toArray()];
    }

    public function bill(PaymentVoucher $voucher, array $charges): void
    {
        abort_unless(DB::transactionLevel() > 0, 409, 'Lập phí cần nằm trong giao dịch tài chính.');
        abort_if($voucher->voucher_type === 'deposit' && $charges !== [], 422, 'Phiếu đặt cọc không chứa phí mua hộ.');
        foreach ($charges as $row) {
            $charge = OrderServiceCharge::lockForUpdate()->findOrFail($row['id']);
            abort_if($charge->active_voucher_id || $charge->status !== 'confirmed', 409, 'Phí mua hộ đã được lập phiếu hoặc thay đổi.');
            PaymentVoucherItem::create(['payment_voucher_id' => $voucher->id, 'service_charge_id' => $charge->id, 'item_type' => 'purchase_fee',
                'description' => 'Phí mua hộ đơn #'.$charge->order_id, 'quantity' => 1, 'unit_price' => $charge->final_amount_vnd, 'amount' => $charge->final_amount_vnd,
                'reference_type' => 'OrderServiceCharge', 'reference_id' => $charge->id, 'metadata' => $charge->calculation_snapshot + ['order_id' => $charge->order_id, 'order_code' => Order::whereKey($charge->order_id)->value('order_code'), 'service_charge_id' => $charge->id]]);
            $charge->update(['active_voucher_id' => $voucher->id, 'status' => 'billed']);
            $this->audit($charge, 'purchase_fee_billed');
        }
    }

    public function release(PaymentVoucher $voucher): void
    {
        if (! $this->installed()) {
            return;
        }
        foreach (OrderServiceCharge::where('active_voucher_id', $voucher->id)->orderBy('id')->lockForUpdate()->get() as $charge) {
            abort_if((int) $voucher->paid_amount > 0 || $voucher->invoice()->exists(), 409, 'Phí đã có thanh toán/hóa đơn. Cần đối soát qua CSKH; chưa hỗ trợ hoàn phí tự động.');
            $charge->update(['active_voucher_id' => null, 'status' => 'confirmed']);
            $this->audit($charge, 'purchase_fee_voucher_released');
        }
    }

    public function cancelOrder(Order $order): void
    {
        if (! $this->installed()) {
            return;
        }
        $charge = OrderServiceCharge::where('order_id', $order->id)->lockForUpdate()->first();
        if (! $charge || $charge->status === 'cancelled') {
            return;
        }
        if($order->financial_policy_version){
            app(\App\Services\Finance\FinancialCancellationService::class)->assertCancellationContext($order);
            $this->audit($charge,'purchase_fee_preserved_by_approved_financial_cancellation');
            return;
        }
        abort_if($charge->active_voucher_id || $order->taobaoPurchaseOrders()->where('status', 'confirmed')->exists(), 409,
            'Đơn đã lập phiếu hoặc đã mua; cần CSKH đối soát. Chưa hỗ trợ điều chỉnh/hoàn phí mua hộ tự động.');
        $charge->update(['status' => 'cancelled']);
        $this->audit($charge, 'purchase_fee_cancelled');
    }

    private function audit(OrderServiceCharge $charge, string $action): void
    {
        AuditLog::create(['user_id' => Auth::id(), 'action' => $action, 'entity_type' => 'OrderServiceCharge', 'entity_id' => (string) $charge->id, 'after_data' => $charge->toArray(), 'created_at' => now()]);
    }
}
