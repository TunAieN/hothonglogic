<?php

namespace App\Models;

use App\Domain\Payments\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $invoice) {
            if (! \App\Services\Finance\FinancialSchema::installed()) return;
            if ($invoice->voucher()->whereNotNull('financial_version')->exists()) {
                abort_if($invoice->isDirty(['payment_voucher_id', 'customer_id', 'order_id', 'total_amount', 'paid_amount', 'invoice_code', 'status']), 409,
                    'Hóa đơn có lịch sử tài chính được giữ nguyên; dùng chứng từ điều chỉnh hoặc đảo liên kết.');
            }
        });
        static::deleting(function (self $invoice) {
            if (! \App\Services\Finance\FinancialSchema::installed()) return;
            abort_if($invoice->voucher()->whereNotNull('financial_version')->exists(), 409, 'Không xóa hóa đơn có phân bổ tài chính.');
        });
    }

    public const STATUS_PENDING = InvoiceStatus::PENDING->value;

    public const STATUS_CONFIRMED = InvoiceStatus::CONFIRMED->value;

    public const STATUS_CANCELLED = InvoiceStatus::CANCELLED->value;

    public const STATUS_ISSUED = InvoiceStatus::ISSUED->value;

    public const STATUS_VOIDED = InvoiceStatus::VOIDED->value;

    protected $fillable = [
        'payment_voucher_id',
        'invoice_type',
        'order_id',
        'payment_transaction_id',
        'invoice_code',
        'customer_id',
        'created_by',
        'confirmed_by',
        'confirmed_at',
        'issued_by',
        'issued_at',
        'total_amount',
        'paid_amount',
        'status',
        'note',
    ];

    protected $casts = [
        'confirmed_at' => 'datetime',
        'issued_at' => 'datetime',
        'total_amount' => 'float',
        'paid_amount' => 'float',
    ];

    public function voucher()
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function paymentTransaction()
    {
        return $this->belongsTo(PaymentTransaction::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function issuer()
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
