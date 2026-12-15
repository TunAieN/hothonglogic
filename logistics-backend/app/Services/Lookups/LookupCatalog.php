<?php

namespace App\Services\Lookups;

use App\Models as M;

/** Explicit persisted identifiers only; no scraper, fuzzy joins or inferred codes. */
final class LookupCatalog
{
    public static function all(): array
    {
        return [
            'customers'=>['Khách hàng','customers',M\Customer::class,'customers.read',['code','name','phone','email'],'code', ['orders']],
            'orders'=>['Đơn hàng','orders',M\Order::class,'orders.read',['order_code'],'order_code',[]],
            'purchases'=>['Đơn mua Trung Quốc','purchases',M\TaobaoPurchaseOrder::class,'orders.read',['external_order_code'],'external_order_code',['order']],
            'cn_tracking'=>['Vận đơn Trung Quốc','tracking',M\OrderTracking::class,'orders.read',['tracking_number'],'tracking_number',['order']],
            'vn_tracking'=>['Vận đơn giao hàng Việt Nam','tracking',M\Shipment::class,'shipping_tasks.read',['tracking_number','carrier_order_id'],'tracking_number',['deliveryRequest.order']],
            'cn_packages'=>['Kiện tại kho Trung Quốc','packages',M\CnPackage::class,'cn_packages.read',['tracking_number'],'id',['order']],
            'vn_packages'=>['Kiện tại kho Việt Nam','packages',M\VnPackage::class,'vn_warehouse.read',['tracking_number_snapshot'],'id',['cnPackage.order']],
            'batches'=>['Lô vận chuyển','batches',M\CnBatch::class,'cn_batches.read',['batch_code','transport_code'],'batch_code',['packages.order']],
            'vouchers'=>['Phiếu thanh toán & đặt cọc','finance',M\PaymentVoucher::class,'payment_vouchers.read',['voucher_code','transfer_content'],'voucher_code',['order','packages.order']],
            'transactions'=>['Giao dịch tài chính','finance',M\PaymentTransaction::class,'payments.read',['transaction_code','provider_transaction_id','bank_transaction_code'],'transaction_code',['voucher.order','voucher.packages.order']],
            'sepay'=>['Giao dịch SePay','finance',M\SepayWebhookEvent::class,'payments.read',['provider_transaction_id','reference'],'provider_transaction_id',['intent.voucher.order','intent.voucher.packages.order']],
            'tasks'=>['Nhiệm vụ giao hàng','delivery',M\ShippingTask::class,'shipping_tasks.read',['task_code'],'task_code',['orders']],
            'slips'=>['Phiếu xuất hàng','delivery',M\ExportSlip::class,'export_slips.read',['export_code'],'export_code',['task.orders']],
            'support'=>['Yêu cầu hỗ trợ & sự cố','support',M\SupportCase::class,'support_cases.read',['code'],'code',['order']],
        ];
    }

    public static function columns(string $kind): array
    {
        return match($kind) {
            'customers'=>['id','code','name','phone','email','status','vip_tier_id','created_at'],
            'orders'=>['id','order_code','customer_id','status','creation_source','account_manager_id','created_by','product_total_cny','product_total_vnd','created_at'],
            'purchases'=>['id','order_id','external_order_code','platform','shop_name','created_by','status','purchased_at','created_at'],
            'cn_tracking'=>['id','order_id','tracking_number','carrier','status','dispatched_at','created_at'],
            'vn_tracking'=>['id','delivery_request_id','tracking_number','carrier_order_id','carrier_code','status','created_at'],
            'cn_packages'=>['id','order_id','order_tracking_id','tracking_number','warehouse_id','status','weight','actual_length','actual_width','actual_height','received_at','created_at'],
            'vn_packages'=>['id','cn_package_id','cn_batch_id','vn_batch_receipt_id','tracking_number_snapshot','actual_weight','actual_length','actual_width','actual_height','inspection_status','delivery_status','received_at','created_at'],
            'batches'=>['id','batch_code','transport_code','warehouse_id','destination_warehouse_id','destination_warehouse_name','logistics_partner_id','cross_border_service_id','shipping_type','total_packages','status','departed_at','arrived_at','created_at','created_by'],
            'vouchers'=>['id','order_id','customer_id','voucher_code','voucher_type','status','total_amount','paid_amount','financial_version','financial_position','transfer_content','cancelled_at','created_at'],
            'transactions'=>['id','transaction_code','payment_voucher_id','provider','provider_transaction_id','bank_transaction_code','amount','payment_method','status','received_at','created_at'],
            'sepay'=>['id','provider_transaction_id','payment_intent_id','reference','amount_vnd','transfer_type','status','occurred_at','created_at'],
            'tasks'=>['id','task_code','vn_warehouse_id','delivery_staff_id','delivery_method','carrier_name','status','scheduled_delivery_date','created_at'],
            'slips'=>['id','export_code','shipping_task_id','customer_id','delivery_staff_id','status','scheduled_delivery_date','created_at'],
            'support'=>['id','code','type','title','order_id','customer_id','cn_package_id','vn_package_id','source_key','priority','assigned_to','status','created_at'],
        };
    }
}
