<?php

namespace App\Models;

use App\Domain\Payments\Enums\PaymentTransactionStatus;
use Illuminate\Database\Eloquent\Model;

class PaymentTransaction extends Model
{
    protected static function booted(): void
    {
        $guard=function (self $transaction) {
            if (! \App\Services\Finance\FinancialSchema::installed()) return;
            abort_if(PaymentAllocation::where('payment_transaction_id', $transaction->id)->exists(), 409,
                'Giao dịch đã phân bổ không được sửa/xóa. Ghi nhận hoàn hoặc đảo bằng chứng từ liên kết.');
        };
        static::updating($guard);
        static::deleting($guard);
    }

    public const STATUS_CONFIRMED = PaymentTransactionStatus::CONFIRMED->value;

    public const STATUS_CANCELLED = PaymentTransactionStatus::CANCELLED->value;

    protected $fillable = [
        'manual_idempotency_key',
        'manual_request_hash',
        'transaction_code',
        'payment_voucher_id',
        'amount',
        'payment_method',
        'bank_name',
        'bank_transaction_code',
        'received_at',
        'confirmed_by',
        'confirmation_source',
        'provider',
        'provider_transaction_id',
        'verification_details',
        'status',
        'note',
        'proof_image_path',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'received_at' => 'datetime',
        'verification_details' => 'array',
    ];

    public function voucher()
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class);
    }

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
