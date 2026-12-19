<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentVoucherItem extends Model
{
    protected static function booted(): void
    {
        $guard=function (self $item) {
            if (! \App\Services\Finance\FinancialSchema::installed()) return;
            abort_if((bool) $item->voucher()->value('financial_version'), 409, 'Dòng phiếu đã có snapshot tài chính không được thêm/sửa/xóa trực tiếp.');
        };
        static::saving($guard);
        static::deleting($guard);
    }

    public const TYPE_DEPOSIT_APPLIED = 'deposit_applied';

    public const TYPE_CUSTOMER_CREDIT = 'customer_credit';

    public const ADJUSTMENT_TYPES = [self::TYPE_DEPOSIT_APPLIED, self::TYPE_CUSTOMER_CREDIT];

    protected $fillable = ['payment_voucher_id', 'service_charge_id', 'item_type', 'description', 'quantity', 'unit_price', 'amount', 'reference_type', 'reference_id', 'metadata'];

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'amount' => 'float', 'metadata' => 'array'];

    public function getCustomsBatchCodeAttribute(): ?string
    {
        if (! in_array($this->item_type, \App\Services\Payments\VoucherImportTax::TYPES, true)) return null;
        return $this->metadata['batch_code'] ?? null;
    }

    public function voucher()
    {
        return $this->belongsTo(PaymentVoucher::class, 'payment_voucher_id');
    }
}
