<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PaymentCollectionAuthorization extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['pickup_code'];

    protected $casts = [
        'vip_cod_snapshot' => 'array',
        'vip_cod_released_at' => 'datetime',
        'approved_at' => 'datetime',
        'approval_expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'handed_over_at' => 'datetime',
        'delivered_at' => 'datetime',
        'failed_at' => 'datetime',
        'returned_at' => 'datetime',
        'receipt_confirmed_at' => 'datetime',
        'due_at' => 'datetime',
        'pickup_code' => 'encrypted',
    ];

    public function voucher()
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }
}
