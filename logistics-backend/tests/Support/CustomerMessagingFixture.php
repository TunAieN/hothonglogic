<?php

namespace Tests\Support;

use App\Models as M;
use Illuminate\Support\Str;

final class CustomerMessagingFixture
{
    /** Call only after physical QA3311 validation; all records use this unique tag. */
    public static function graph(M\User $actor, string $tag): array
    {
        $owner = M\User::create(['name' => 'QA091 other owner', 'email' => $tag.'-owner@example.test', 'password' => bcrypt('QA-only-messaging-2026!'), 'status' => 'active', 'role_id' => $actor->role_id]);
        $customers = [];
        $orders = [];
        foreach ([1, 2] as $i) {
            $customers[] = $customer = M\Customer::create(['code' => $tag.'-C'.$i, 'name' => 'QA091 khách '.$i, 'phone' => '+849'.random_int(10000000, 99999999), 'status' => 'active']);
            $orders[] = M\Order::create(['order_code' => $tag.'-O'.$i, 'customer_id' => $customer->id, 'created_by' => $owner->id, 'account_manager_id' => $owner->id, 'status' => 'pending', 'total_amount' => 1]);
        }
        $cn = M\CnWarehouse::create(['code' => $tag.'-CN', 'name' => $tag.' kho TQ', 'address' => 'QA only', 'status' => 'active']);
        $vn = M\VnWarehouse::create(['code' => $tag.'-VN', 'name' => $tag.' kho VN', 'address' => 'QA only', 'status' => 'active']);
        $tracking = M\OrderTracking::create(['order_id' => $orders[0]->id, 'tracking_number' => $tag.'-TRACK', 'carrier' => 'QA', 'status' => 'received']);
        $purchase = M\TaobaoPurchaseOrder::create(['order_id' => $orders[0]->id, 'platform' => 'Taobao', 'external_order_code' => $tag.'-BUY', 'status' => 'recorded', 'created_by' => $actor->id]);
        $purchase->trackings()->attach($tracking->id);
        M\OrderPurchaseAssignment::create(['order_id' => $orders[0]->id, 'owner_id' => $actor->id, 'assigned_by' => $owner->id, 'assigned_at' => now(), 'accepted_at' => now()]);
        $package = M\CnPackage::create(['warehouse_id' => $cn->id, 'order_id' => $orders[0]->id, 'order_tracking_id' => $tracking->id, 'tracking_number' => $tracking->tracking_number, 'status' => 'matched', 'weight' => 1, 'created_by' => $actor->id, 'received_at' => now()]);
        $batch = M\CnBatch::create(['batch_code' => $tag.'-BATCH', 'warehouse_id' => $cn->id, 'destination_warehouse_id' => $vn->id, 'status' => 'arrived_vn', 'total_packages' => 1, 'shipping_type' => 'road', 'departed_at' => now()->subDay(), 'arrived_at' => now()]);
        $batch->packages()->attach($package->id);
        $receipt = M\VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'vn_warehouse_id' => $vn->id, 'batch_code' => $batch->batch_code, 'status' => 'confirmed', 'received_at' => now(), 'confirmed_at' => now()]);
        $vp = M\VnPackage::create(['cn_batch_id' => $batch->id, 'vn_batch_receipt_id' => $receipt->id, 'cn_package_id' => $package->id, 'tracking_number_snapshot' => $tracking->tracking_number, 'actual_weight' => 1, 'inspection_status' => 'inspected', 'delivery_status' => 'ready_for_delivery', 'received_at' => now()]);
        $voucher = M\PaymentVoucher::create(['voucher_code' => $tag.'-PAY', 'voucher_type' => 'deposit', 'order_id' => $orders[0]->id, 'customer_id' => $customers[0]->id, 'subtotal' => 100000, 'total_amount' => 100000, 'paid_amount' => 0, 'status' => 'waiting_payment', 'created_by' => $actor->id]);
        $task = M\ShippingTask::create(['task_code' => $tag.'-TASK', 'carrier_code' => 'ghn', 'carrier_name' => 'QA', 'delivery_staff_id' => $actor->id, 'vn_warehouse_id' => $vn->id, 'scheduled_delivery_date' => now()->addDay(), 'delivery_method' => 'door_delivery', 'status' => 'created', 'created_by' => $actor->id]);
        foreach ($orders as $order) {
            $task->orders()->attach($order->id, ['package_count' => 1, 'total_weight' => 1, 'total_value' => 1]);
        }
        $slip = M\ExportSlip::create(['export_code' => $tag.'-SLIP', 'shipping_task_id' => $task->id, 'customer_id' => $customers[0]->id, 'scheduled_delivery_date' => now()->addDay(), 'created_by' => $actor->id, 'status' => 'draft']);
        M\ExportItem::create(['export_id' => $slip->id, 'vn_package_id' => $vp->id]);
        $case = M\SupportCase::create(['code' => $tag.'-CASE', 'type' => 'support', 'category' => 'tracking', 'customer_id' => $customers[0]->id, 'order_id' => $orders[0]->id, 'assigned_to' => $actor->id, 'title' => $tag.' hỗ trợ QA', 'description' => 'Isolated notification acceptance fixture', 'status' => 'assigned', 'department' => 'customer_service', 'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', $tag), 'created_by' => $owner->id]);

        return compact('owner', 'customers', 'orders', 'cn', 'vn', 'tracking', 'purchase', 'package', 'batch', 'receipt', 'vp', 'voucher', 'task', 'slip', 'case');
    }
}
