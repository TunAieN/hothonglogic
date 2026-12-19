<?php

namespace App\Services\Orders;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderConsignmentDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ConsignmentAmendment
{
    public function amend(Order $order, array $input, ?int $accountId, ?int $actorId, bool $approvedValuesOnly = false, ?int $preservedVoucherId = null): Order
    {
        \App\Support\BusinessWriteGuard::assertEnabled(__METHOD__);
        $data = Validator::make($input, [
            'idempotency_key' => 'required|uuid', 'expected_version' => 'required|integer|min:1',
            'reason' => 'required|string|min:10|max:2000', 'accept_change' => 'required|accepted',
            'items' => 'required|array|min:1|max:100', 'items.*.id' => 'nullable|integer|distinct',
            'items.*.product_name' => 'required|string|max:255', 'items.*.quantity' => 'required|integer|min:1|max:100000',
            'items.*.declared_value' => 'nullable|decimal:0,4|min:0|max:9999999999999',
            'items.*.declared_currency' => 'nullable|required_with:items.*.declared_value|in:CNY,VND,USD',
            'items.*.unit_cny' => 'sometimes|'.ConsignmentDeclaredMoney::CNY_RULE,
            'items.*.unit_vnd' => 'sometimes|'.ConsignmentDeclaredMoney::VND_RULE,
        ])->validate();
        return DB::transaction(function () use ($order, $data, $accountId, $actorId, $approvedValuesOnly, $preservedVoucherId) {
            \App\Models\Customer::lockForUpdate()->findOrFail($order->customer_id);
            $order = Order::lockForUpdate()->findOrFail($order->id);
            abort_unless($order->service_order_kind === 'consignment', 422);
            if ($accountId) abort_unless(DB::table('customer_accounts')->where('id', $accountId)->where('customer_id', $order->customer_id)->exists(), 404);
            else ConsignmentAccess::staff((int) $actorId, 'orders.update');
            $detail = OrderConsignmentDetail::where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            if ($actorId) ConsignmentAccess::staff($actorId, 'orders.update', (int) $detail->cn_warehouse_id);
            $hash = \App\Services\Finance\FinancialCommandService::hash($data);
            $prior = AuditLog::where('action', 'consignment_declaration_amended')->where('entity_type', 'Order')->where('entity_id', $order->id)
                ->where('after_data->idempotency_key', $data['idempotency_key'])->first();
            if ($prior) {
                abort_unless(($prior->after_data['request_hash'] ?? null) === $hash && (int) ($prior->after_data['customer_account_id'] ?? 0) === (int) $accountId && (int) $prior->user_id === (int) $actorId, 409, 'Mã thao tác đã dùng với nội dung khác.');
                return $order->load('items');
            }
            if ($preservedVoucherId) {
                abort_unless($approvedValuesOnly && $accountId && ! $actorId && $detail->shipping_deposit_voucher_id === $preservedVoucherId
                    && app(ConsignmentScope::class)->matchesConfirmed($detail), 409, 'Nguồn cọc bảo lưu không còn hợp lệ.');
            } else {
                ConsignmentScope::assertUnfunded($order->id);
            }
            abort_if(! $approvedValuesOnly && app(\App\Services\Fees\ValueAddedService::class)->hasRecordedWork($order->id),
                409, 'Đã ghi nhận công việc; cần xử lý điều chỉnh khai báo qua hỗ trợ.');
            abort_unless((int) $detail->declaration_version === (int) $data['expected_version'], 409, 'Khai báo đã thay đổi; tải lại trước khi sửa.');
            abort_if($order->cnPackages()->whereHas('batchPackages')->exists(), 409, 'Hàng đã vào lô; xử lý qua hỗ trợ.');
            abort_if($actorId && $order->cnPackages()->whereNotNull('received_at')->exists(), 409, 'Hàng đã tiếp nhận; cần khách hàng chấp thuận thay đổi.');
            $existing = $order->items()->where('quantity', '>', 0)->lockForUpdate()->get()->keyBy('id');
            $before = ['version' => $detail->declaration_version, 'items' => $existing->values()->toArray(),
                'declarations' => DB::table('consignment_item_declarations')->where('order_id', $order->id)->get()->toArray()];
            $retained = [];
            $invalidatedPackages = [];
            foreach ($data['items'] as $row) {
                $item = isset($row['id']) ? $existing->get($row['id']) : null;
                abort_if(isset($row['id']) && ! $item, 422, 'Sản phẩm không thuộc đơn.');
                $priorDeclaration = $item ? DB::table('consignment_item_declarations')->where('order_item_id', $item->id)->first() : null;
                $metadata = json_decode($priorDeclaration?->attributes ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $oldQuantity = (int) ($item?->quantity ?? 0);
                $hasDual = isset($metadata['declared_unit_vnd']);
                $newDual = isset($row['unit_cny']) || isset($row['unit_vnd']);
                abort_if(($newDual || ! $item) && (! isset($row['unit_cny'], $row['unit_vnd']) || $approvedValuesOnly),
                    422, 'Cần khai đồng thời đơn giá CNY và VND cho sản phẩm.');
                if ($hasDual && ! $newDual) {
                    $original = (string) \Brick\Math\BigDecimal::of($priorDeclaration->declared_value)->stripTrailingZeros();
                    $submitted = isset($row['declared_value'])
                        ? (string) \Brick\Math\BigDecimal::of($row['declared_value'])->stripTrailingZeros() : null;
                    abort_unless($submitted === $original && ($row['declared_currency'] ?? null) === 'CNY'
                        && (int) $row['quantity'] === $oldQuantity, 409,
                        'Khai báo đã có hai loại tiền. Cần gửi đủ đơn giá CNY và VND khi điều chỉnh.');
                }
                if ($approvedValuesOnly) {
                    abort_unless($item && $item->product_name === $row['product_name'] && (int) $item->quantity === (int) $row['quantity'],
                        409, 'Phương án sửa giá trị khai báo phải giữ nguyên tên và số lượng từng sản phẩm.');
                }
                if ($item && ! $approvedValuesOnly) {
                    if ($item->product_name !== $row['product_name']) {
                        $invalidatedPackages = [...$invalidatedPackages, ...DB::table('cn_package_items')->where('order_item_id', $item->id)->pluck('cn_package_id')->all()];
                    }
                    $received = (int) DB::table('cn_package_items')->where('order_item_id', $item->id)->sum('quantity');
                    $tracked = (int) DB::table('order_tracking_items')->where('order_item_id', $item->id)->sum('quantity');
                    abort_if($row['quantity'] < max($received, $tracked), 422, 'Số lượng mới nhỏ hơn hàng thực nhận hoặc đã phân bổ vận đơn.');
                    $item->fill(collect($row)->only(['product_name', 'quantity'])->all())->save();
                } elseif (! $item) {
                    $item = $order->items()->create(collect($row)->only(['product_name', 'quantity'])->all());
                }
                $declaration = ['declared_value' => $row['declared_value'] ?? null, 'declared_currency' => $row['declared_currency'] ?? null, 'updated_at' => now()];
                if ($newDual) {
                    $metadata['declared_unit_vnd'] = ConsignmentDeclaredMoney::multiply((string) $row['unit_vnd'], 1);
                    $declaration['declared_value'] = ConsignmentDeclaredMoney::multiply((string) $row['unit_cny'], (int) $row['quantity']);
                    $declaration['declared_currency'] = 'CNY';
                    $declaration['attributes'] = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
                DB::table('consignment_item_declarations')->updateOrInsert(['order_id' => $order->id, 'order_item_id' => $item->id], $declaration);
                $retained[] = $item->id;
            }
            abort_unless($existing->keys()->diff($retained)->isEmpty(), 422, 'Giữ lại dòng khai báo đã tồn tại để bảo toàn lịch sử; xử lý loại bỏ qua hỗ trợ.');
            $invalidatedPackages = array_values(array_unique($invalidatedPackages));
            if ($invalidatedPackages !== []) DB::table('consignment_receipt_verifications')->whereIn('cn_package_id', $invalidatedPackages)->update(['status' => 'needs_review', 'updated_at' => now()]);
            $detail->increment('declaration_version');
            if (! $approvedValuesOnly) {
                $detail->update(['assembled_at' => null]);
            }
            AuditLog::create(['user_id' => $actorId, 'action' => 'consignment_declaration_amended', 'entity_type' => 'Order', 'entity_id' => $order->id,
                'before_data' => $before, 'after_data' => ['idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                    'customer_account_id' => $accountId, 'reason' => $data['reason'], 'version' => $detail->fresh()->declaration_version,
                    'items' => $order->items()->get()->toArray(),
                    'declarations' => DB::table('consignment_item_declarations')->where('order_id', $order->id)->get()->toArray(),
                    'invalidated_verification_package_ids' => $invalidatedPackages], 'created_at' => now()]);
            return $order->load('items');
        }, 3);
    }
}
