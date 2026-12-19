<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected static function booted(): void
    {
        static::updated(function (Order $order) {
            if ($order->service_order_kind === 'consignment' && $order->wasChanged('status') && in_array($order->status, ['completed', 'delivered'], true)) {
                app(\App\Services\Orders\ConsignmentNotifications::class)->send($order, 'delivery-completed', 'Đã hoàn tất giao nhận '.$order->order_code,
                    'Đơn ký gửi đã được ghi nhận hoàn tất giao nhận. Xem lịch sử và chứng từ trong tài khoản.');
            }
        });
        static::saving(function (Order $order) {
            if ($order->exists && $order->isDirty('status') && in_array($order->status, ['purchasing', 'purchased', 'awaiting_tracking'], true)) {
                app(\App\Services\Support\WalletCancellationWorkflow::class)->assertPurchaseAllowed($order);
            }
            if ($order->exists && str_starts_with((string) $order->getOriginal('order_code'), \App\Services\Orders\ConsignmentPilot::PREFIX)) {
                abort_if($order->getOriginal('status') === 'cancelled' || $order->isDirty('order_code'),
                    409, \App\Services\Orders\ConsignmentPilot::MESSAGE);
            }
            if ($order->getOriginal('service_order_kind') === 'consignment') {
                abort_if($order->isDirty(['service_order_kind', 'customer_id', 'purchase_fee_eligible']), 409, 'Không đổi loại/chủ đơn ký gửi trực tiếp.');
            }
            if ($order->getOriginal('service_order_kind') === 'consignment') {
                abort_if($order->purchase_fee_eligible || (int) $order->product_total_vnd !== 0 || (float) $order->product_total_cny !== 0.0 || (float) $order->total_amount !== 0.0, 422, 'Đơn ký gửi không có nghĩa vụ tiền hàng/phí mua hộ.');
                abort_if($order->isDirty('status') && in_array($order->status, ['pending', 'awaiting_deposit', 'deposited', 'purchasing', 'awaiting_tracking'], true), 422, 'Trạng thái mua hộ không áp dụng cho ký gửi.');
            }
        });
        static::updating(function (Order $order) {
            if (! $order->purchase_fee_eligible && ! $order->getOriginal('purchase_fee_eligible')) return;
            if ($order->isDirty('status') && $order->status === 'cancelled') {
                app(\App\Services\Fees\PurchaseFeeService::class)->cancelOrder($order);
            }
            if ($order->isDirty(['product_total_vnd', 'product_total_cny', 'total_amount', 'exchange_rate', 'exchange_rate_locked_at', 'currency', 'customer_id', 'service_order_kind', 'purchase_fee_eligible', 'financial_policy_version'])
                && OrderServiceCharge::where('order_id', $order->id)->exists()) {
                abort(409, 'Đơn đã khóa phí mua hộ. Cần chứng từ điều chỉnh được phê duyệt; không thay đổi nghĩa vụ gốc.');
            }
        });
        static::deleting(function (Order $order) {
            if ($order->service_order_kind === 'consignment') abort(409, 'Không xóa lịch sử ký gửi; xử lý hủy qua hồ sơ hỗ trợ.');
            if ($order->purchase_fee_eligible) abort(409, 'Đơn áp dụng chính sách phí mua hộ cần hủy có đối soát; không xóa lịch sử.');
        });
    }

    public function getRefundCancellationAttribute(): ?array
    {
        return app(\App\Services\Support\WalletCancellationWorkflow::class)->publicStatus($this);
    }

    public const SOURCE_LEGACY = 'legacy';

    public const SOURCE_ADMIN_PORTAL = 'admin_portal';

    public const SOURCE_CUSTOMER_PORTAL = 'customer_portal';

    protected $fillable = [
        'order_code',
        'customer_id',
        'creation_source',
        'submitted_by_customer_account_id',
        'submitted_at',
        'note',
        'status',
        'total_amount', // Legacy CNY total kept for backwards compatibility. Use product_total_cny/product_total_vnd for new payment logic.
        'exchange_rate',
        'product_total_cny',
        'product_total_vnd',
        'currency', // Display currency for product snapshot fields only; total_amount is always legacy CNY.
        'exchange_rate_locked_at',
        'deposit_percent',
        'deposit_amount_vnd',
        'deposit_paid_amount_vnd',
        'deposit_remaining_amount_vnd',
        'deposit_status',
        'deposit_transfer_content',
        'deposit_requested_at',
        'deposit_paid_at',
        'deposit_confirmed_by',
        'deposit_manual_transaction_code',
        'deposit_note',
        'created_by',
        'account_manager_id',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'exchange_rate' => 'decimal:4',
        'product_total_cny' => 'decimal:2',
        'product_total_vnd' => 'integer',
        'exchange_rate_locked_at' => 'datetime',
        'deposit_percent' => 'decimal:2',
        'deposit_amount_vnd' => 'integer',
        'deposit_paid_amount_vnd' => 'integer',
        'deposit_remaining_amount_vnd' => 'integer',
        'deposit_requested_at' => 'datetime',
        'deposit_paid_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function crossBorderSelection(): HasOne
    {
        return $this->hasOne(OrderCrossBorderService::class, 'order_id');
    }

    public function purchaseAssignment(): HasOne
    {
        return $this->hasOne(OrderPurchaseAssignment::class, 'order_id');
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submittedByCustomerAccount()
    {
        return $this->belongsTo(CustomerAccount::class, 'submitted_by_customer_account_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function accountManager()
    {
        return $this->belongsTo(User::class, 'account_manager_id');
    }

    public function cnPackages()
    {
        return $this->hasMany(CnPackage::class);
    }

    public function paymentVouchers()
    {
        return $this->hasMany(PaymentVoucher::class);
    }

    public function depositVoucher()
    {
        return $this->hasOne(PaymentVoucher::class)
            ->where('voucher_type', 'deposit')
            ->whereIn('status', [
                PaymentVoucher::STATUS_WAITING_PAYMENT,
                PaymentVoucher::STATUS_PARTIAL_PAID,
                PaymentVoucher::STATUS_PAID,
            ])
            ->whereNull('cancelled_at')
            ->latestOfMany();
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function depositPolicySnapshot()
    {
        return $this->hasOne(OrderDepositPolicySnapshot::class);
    }

    public function deliveryRequest()
    {
        return $this->hasOne(DeliveryRequest::class)
            ->whereNull('payment_voucher_id')
            ->latestOfMany();
    }

    public function deliveryRequests()
    {
        return $this->hasMany(DeliveryRequest::class);
    }

    public function consignmentDetail()
    {
        return $this->hasOne(OrderConsignmentDetail::class);
    }

    public function orderTrackings()
    {
        return $this->hasMany(OrderTracking::class);
    }

    public function taobaoPurchaseOrders()
    {
        return $this->hasMany(TaobaoPurchaseOrder::class);
    }

    public function shippingTasks()
    {
        return $this->belongsToMany(ShippingTask::class, 'shipping_task_orders')
            ->withPivot(['package_count', 'total_weight', 'total_value'])
            ->withTimestamps();
    }
}
