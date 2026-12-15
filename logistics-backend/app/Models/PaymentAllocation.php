<?php

namespace App\Models;

use App\Models\Concerns\ImmutableFinancialHistory;
use Illuminate\Database\Eloquent\Model;

class PaymentAllocation extends Model
{
    use ImmutableFinancialHistory;
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['amount_vnd' => 'integer', 'allocation_snapshot' => 'array', 'created_at' => 'datetime'];
    public function transaction() { return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id'); }
    public function voucher() { return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id'); }
}
