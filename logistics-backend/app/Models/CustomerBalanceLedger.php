<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerBalanceLedger extends Model
{
    public function voucher()
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }

    protected $fillable = [
        'customer_id',
        'payment_voucher_id',
        'transaction_id',
        'type',
        'amount',
        'balance_after',
        'description',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'balance_after' => 'decimal:2',
    ];
}
