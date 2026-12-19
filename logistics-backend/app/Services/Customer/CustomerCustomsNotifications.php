<?php

namespace App\Services\Customer;

use App\Models\{CnBatch, Order};
use App\Services\Payments\CustomerNotificationService;
use Illuminate\Support\Facades\{DB, Schema};

final class CustomerCustomsNotifications
{
    public function batchCleared(CnBatch $batch): void
    {
        if (! Schema::hasTable('customer_notifications')) return;

        $parcels = DB::table('cn_batch_packages')->where('cn_batch_id', $batch->id)->pluck('cn_package_id');
        $orders = Order::whereNotNull('customer_id')->where(function ($query) use ($parcels) {
            $query->whereIn('id', DB::table('cn_packages')->whereIn('id', $parcels)->select('order_id'))
                ->orWhereIn('id', DB::table('cn_packages as parcel')->join('order_trackings as tracking', 'tracking.id', '=', 'parcel.order_tracking_id')
                    ->whereIn('parcel.id', $parcels)->select('tracking.order_id'))
                ->orWhereIn('id', DB::table('cn_package_items as allocation')->join('order_items as item', 'item.id', '=', 'allocation.order_item_id')
                    ->whereIn('allocation.cn_package_id', $parcels)->select('item.order_id'));
        })->get(['id', 'customer_id', 'order_code', 'service_order_kind']);

        foreach ($orders as $order) {
            $path = $order->service_order_kind === 'consignment' ? '/tai-khoan/ky-gui?order=' : '/tai-khoan/don-mua-ho/chi-tiet?id=';
            app(CustomerNotificationService::class)->create([
                'customer_id' => $order->customer_id, 'order_id' => $order->id,
                'type' => 'customs_import_cleared', 'title' => 'Cập nhật thông quan nhập khẩu',
                'body' => 'Hàng trong một lô của đơn '.$order->order_code.' đã có mốc thông quan nhập khẩu. Xem tiến độ từng kiện trong đơn.',
                'action_url' => $path.$order->id, 'idempotency_key' => 'customs-cleared:'.$batch->id.':order:'.$order->id,
                'metadata' => [],
            ]);
        }
    }
}
