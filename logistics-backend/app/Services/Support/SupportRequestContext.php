<?php

namespace App\Services\Support;

use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\SupportCase;
use Illuminate\Support\Facades\DB;

class SupportRequestContext
{
    public function validate(array $data, ?int $customerId): array
    {
        $context = $data['request_context'] ?? [];
        $group = app(SupportCatalog::class)->groups()[$data['category']] ?? null;
        if ($group) {
            abort_unless($data['type'] === $group['type'], 422, 'Loại hồ sơ chưa khớp nhóm yêu cầu.');
            abort_if($group['order_required'] && empty($data['order_id']), 422, 'Nhóm yêu cầu này cần chọn đơn hàng liên quan.');
            abort_if(array_diff(array_keys($context), $group['fields']) !== [], 422, 'Thông tin bổ sung không thuộc nhóm yêu cầu đã chọn.');
            if (in_array($data['category'], ['order_change', 'delivery_change'], true)) {
                $changes = collect($context)->except('order_item_id')->filter(fn ($v) => $v !== null && $v !== '');
                abort_if($changes->isEmpty(), 422, 'Ghi ít nhất một thông tin muốn thay đổi.');
            }
        }
        $order = ! empty($data['order_id']) ? Order::findOrFail($data['order_id']) : null;
        abort_if($order && $customerId && (int) $order->customer_id !== $customerId, 404);
        $owner = $order?->customer_id ?? $customerId;
        if (! empty($context['order_item_id'])) {
            abort_unless($order && $order->items()->whereKey($context['order_item_id'])->exists(), 422, 'Sản phẩm phải thuộc đơn đã chọn.');
            $quantity = (int) $order->items()->findOrFail($context['order_item_id'])->quantity;
            abort_if(($context['affected_quantity'] ?? 0) > $quantity, 422, 'Số sản phẩm phản ánh vượt số lượng trong đơn.');
        }
        if (in_array($data['category'], ['order_change', 'item_claim'], true)) {
            abort_unless(! empty($context['order_item_id']), 422, 'Chọn sản phẩm/SKU liên quan.');
        }
        if ($data['category'] === 'item_claim') {
            abort_unless(! empty($context['affected_quantity']) && ! empty($context['issue_type']), 422, 'Ghi loại sai/thiếu/hỏng và số lượng bị ảnh hưởng.');
        }
        if (! empty($context['tracking_id'])) {
            abort_unless($order && $order->orderTrackings()->whereKey($context['tracking_id'])->exists(), 422, 'Vận đơn không thuộc đơn đã chọn.');
        }
        if (! empty($context['payment_voucher_id'])) {
            abort_unless($owner && DB::table('payment_vouchers')->where('id', $context['payment_voucher_id'])->where('customer_id', $owner)->when($order, fn ($q) => $q->where('order_id', $order->id))->exists(), 422, 'Phiếu thanh toán không thuộc khách/đơn đã chọn.');
        }
        if (! empty($context['requested_address_id'])) {
            abort_unless($owner && DB::table('customer_addresses')->where('id', $context['requested_address_id'])->where('customer_id', $owner)->exists(), 422, 'Địa chỉ phải thuộc khách hàng.');
        }
        if (! empty($context['previous_case_id'])) {
            abort_unless($owner && SupportCase::where('customer_id', $owner)->where(fn ($q) => $q->whereNull('source_key')->orWhere('source_key', 'not like', 'incident:%'))->whereKey($context['previous_case_id'])->exists(), 422, 'Hồ sơ trước không thuộc khách hàng.');
        }

        return $context;
    }

    public function options(Order $order, bool $finance): array
    {
        return [
            'order' => $order->only(['id', 'order_code', 'status']),
            'items' => $order->items()->get(['id', 'product_name', 'color', 'size', 'quantity', 'price_cny', 'unit_price_vnd']),
            'trackings' => $order->orderTrackings()->get(['id', 'tracking_number', 'status']),
            'vouchers' => $finance ? $order->paymentVouchers()->get(['id', 'voucher_code', 'status', 'total_amount', 'paid_amount']) : [],
            'addresses' => DB::table('customer_addresses')->where('customer_id', $order->customer_id)->get(['id', 'receiver_name', 'receiver_phone', 'full_address']),
        ];
    }

    public function customerOptions(int $customerId, bool $finance): array
    {
        return ['order' => null, 'items' => [], 'trackings' => [],
            'vouchers' => $finance ? DB::table('payment_vouchers')->where('customer_id', $customerId)->latest('id')->limit(100)->get(['id', 'voucher_code', 'status', 'total_amount', 'paid_amount']) : [],
            'addresses' => DB::table('customer_addresses')->where('customer_id', $customerId)->get(['id', 'receiver_name', 'receiver_phone', 'full_address']),
        ];
    }

    /** A bounded fingerprint of relevant source state; never writes business data. */
    public function fingerprint(SupportCase $case): string
    {
        $order = $case->order;
        $key = app(SupportCatalog::class)->key($case);
        $context = app(SupportCatalog::class)->context($case);
        $itemFields = ['id'];
        foreach (['requested_color' => 'color', 'requested_size' => 'size', 'requested_quantity' => 'quantity', 'purchase_note' => 'note'] as $requested => $field) {
            if (isset($context[$requested]) && $context[$requested] !== '') {
                $itemFields[] = $field;
            }
        }
        if (! empty($context['requested_sku'])) {
            $itemFields = [...$itemFields, 'color', 'size'];
        }
        $data = match ($key) {
            'order_change' => $order?->items()->when(! empty($context['order_item_id']), fn ($q) => $q->whereKey($context['order_item_id']))->get(array_unique($itemFields))->toArray(),
            'delivery_change' => $order?->deliveryRequest ? ['delivery' => $order->deliveryRequest->only(['id', 'delivery_method', 'delivery_note']), 'address' => $order->deliveryRequest->address?->only(['source_customer_address_id', 'receiver_phone', 'full_address'])] : null,
            'payment_issue', 'fee_dispute' => $this->financialState($case, $context),
            default => null,
        };

        return hash('sha256', json_encode($data));
    }

    private function financialState(SupportCase $case, array $context): array
    {
        abort_unless($case->order_id || ! empty($context['payment_voucher_id']), 422, 'Cần liên kết đơn hoặc phiếu thanh toán đã xác minh trước khi thực hiện sửa nguồn tài chính.');
        $query = PaymentVoucher::where('customer_id', $case->customer_id)->when($case->order_id, fn ($q) => $q->where('order_id', $case->order_id))->when(! empty($context['payment_voucher_id']), fn ($q) => $q->whereKey($context['payment_voucher_id']));

        return ['vouchers' => (clone $query)->with(['transactions' => fn ($q) => $q->select(['id', 'payment_voucher_id', 'status', 'amount', 'payment_method', 'transaction_code'])])->orderBy('id')->get(['id', 'status', 'total_amount', 'paid_amount'])->toArray(), 'ledger' => DB::table('customer_balance_ledgers')->where('customer_id', $case->customer_id)->whereIn('payment_voucher_id', (clone $query)->select('id'))->orderBy('id')->get(['id', 'type', 'amount', 'transaction_id'])->toArray()];
    }

    public function assertApplied(SupportCase $case, string $baseline): void
    {
        $currentPlan = app(SupportPublicPlan::class)->current($case);
        if (isset($currentPlan['vas_change'])) {
            app(ValueAddedChangePlan::class)->assertApplied($case);
            return;
        }
        if ($case->order?->service_order_kind === 'consignment' && $case->actions()->where('action', 'consignment_scope_change_executed')->exists()) {
            app(ConsignmentChangePlan::class)->assertApplied($case);
            return;
        }
        abort_if(hash_equals($baseline, $this->fingerprint($case)), 422, 'Nguồn chưa thay đổi; nhập kết quả hoặc đổi trạng thái công việc không thực hiện nghiệp vụ nguồn.');
        $context = app(SupportCatalog::class)->context($case);
        $key = app(SupportCatalog::class)->key($case);
        if ($key === 'order_change') {
            $item = $case->order?->items()->find($context['order_item_id'] ?? 0);
            abort_unless($item, 422, 'Không còn sản phẩm nguồn để xác minh.');
            foreach (['requested_color' => 'color', 'requested_size' => 'size', 'requested_quantity' => 'quantity', 'purchase_note' => 'note'] as $requested => $field) {
                if (isset($context[$requested]) && $context[$requested] !== '') {
                    abort_unless((string) $item->$field === (string) $context[$requested], 422, 'Nguồn chưa phản ánh đúng thay đổi khách đề nghị.');
                }
            }
            if (! empty($context['requested_sku'])) {
                abort_unless(str_contains(mb_strtolower($item->color.' '.$item->size), mb_strtolower($context['requested_sku'])), 422, 'Cần đối chiếu biến thể/màu/cỡ thực tại nguồn; ghi SKU vào ghi chú chưa chứng minh SKU đã thay đổi.');
            }
        }
        if ($key === 'delivery_change') {
            $delivery = $case->order?->deliveryRequest;
            abort_unless($delivery, 422, 'Chưa có phiếu giao nguồn.');
            if (! empty($context['requested_address_id'])) {
                abort_unless((int) $delivery->address?->source_customer_address_id === (int) $context['requested_address_id'], 422, 'Phiếu giao chưa dùng địa chỉ đã đề nghị.');
            }
            if (! empty($context['requested_phone'])) {
                abort_unless($delivery->address?->receiver_phone === $context['requested_phone'], 422, 'Số điện thoại nguồn chưa thay đổi đúng yêu cầu.');
            }
            if (! empty($context['delivery_method'])) {
                abort_unless($delivery->delivery_method === $context['delivery_method'], 422, 'Phương thức nhận tại nguồn chưa thay đổi.');
            }
        }
    }
}
