<?php

namespace App\Services\Finance;

use App\Models\{Order, PurchaseExecutionItem, TaobaoPurchaseOrder};
use App\Services\Payments\CustomerLedgerService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

final class PurchaseExecutionService
{
    public function capture(TaobaoPurchaseOrder $purchase): void
    {
        $order=$purchase->order;
        if (! $order->financial_policy_version) {
            return;
        }
        abort_unless(DB::transactionLevel() && FinancialSchema::installed(), 409, 'Ghi công mua cần transaction và cấu trúc tài chính.');
        abort_unless($purchase->status === 'confirmed' && $purchase->confirmed_at && $purchase->confirmed_by, 422, 'Chưa xác nhận mua thành công.');
        $evidence=$purchase->evidence()->orderBy('id')->get();
        abort_if($evidence->isEmpty(), 422, 'Cần chứng từ mua hàng hợp lệ để xác nhận công mua.');
        $money=app(CustomerLedgerService::class);
        $facts=PurchaseExecutionItem::where('order_id', $order->id)->get();
        $captured=array_fill_keys($facts->pluck('purchase_order_item_id')->all(), true);
        $quantities=$facts->groupBy('order_item_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
        foreach ($purchase->items()->with('orderItem')->orderBy('id')->get() as $line) {
            if (isset($captured[$line->id])) {
                continue;
            }
            $item=$line->orderItem;
            abort_unless($item && (int) $item->order_id === (int) $order->id && $item->quantity > 0 && $line->quantity > 0, 422, 'Chi tiết công mua không khớp đơn.');
            $before=$quantities[$item->id] ?? 0;
            $after=$before+(int) $line->quantity;
            abort_if($after > $item->quantity, 409, 'Công mua vượt số lượng sản phẩm đã khóa.');
            $total=$money->vnd($item->subtotal_vnd);
            abort_if($total <= 0, 422, 'Thiếu giá trị sản phẩm đã khóa.');
            $value=BigDecimal::of($total)->multipliedBy($after)->dividedBy($item->quantity, 0, RoundingMode::HALF_UP)->toInt()
                - BigDecimal::of($total)->multipliedBy($before)->dividedBy($item->quantity, 0, RoundingMode::HALF_UP)->toInt();
            PurchaseExecutionItem::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'purchase_order_id' => $purchase->id,
                'purchase_order_item_id' => $line->id, 'quantity' => (int) $line->quantity, 'goods_value_vnd' => $value,
                'confirmed_by' => $purchase->confirmed_by, 'confirmed_at' => $purchase->confirmed_at, 'created_at' => now(),
                'execution_snapshot' => ['purchase_code' => $purchase->external_order_code, 'shop_id' => $purchase->shop_id,
                    'order_item_total_vnd' => $total, 'order_item_quantity' => $item->quantity, 'unit_range_before' => $before, 'unit_range_after' => $after,
                    'exchange_rate' => (string) $order->exchange_rate, 'evidence' => $evidence->map(fn ($proof) => $proof->only(['id', 'original_filename', 'mime_type', 'file_size']))->all()]]);
            $quantities[$item->id]=$after;
            $captured[$line->id]=true;
        }
    }

    public function inspect(Order $order): array
    {
        if (! FinancialSchema::installed()) {
            return [];
        }
        $facts=PurchaseExecutionItem::where('order_id', $order->id)->orderBy('id')->get();
        // A legacy/missing capture is unknown, never proof that no work happened.
        $missing=$order->taobaoPurchaseOrders()->whereNotNull('confirmed_at')->where(fn ($q) => $q->whereDoesntHave('items')
            ->orWhereHas('items', fn ($items) => $items->whereNotIn('id', $facts->pluck('purchase_order_item_id'))))->exists();
        abort_if($missing, 409, 'Có lịch sử mua hàng chưa được xác minh/phân bổ công mua; cần đối soát trước khi điều chỉnh phí.');

        return $facts->groupBy('order_item_id')->map(fn ($rows) => ['quantity' => $rows->sum('quantity'), 'goods_value_vnd' => $rows->sum('goods_value_vnd'), 'execution_ids' => $rows->pluck('id')->all()])->all();
    }
}
