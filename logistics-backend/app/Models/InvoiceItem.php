<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceItem extends Model
{
    protected static function booted(): void
    {
        $guard=function (self $item) {
            if (! \App\Services\Finance\FinancialSchema::installed()) return;
            abort_if(Invoice::whereKey($item->invoice_id)->whereHas('voucher', fn ($q) => $q->whereNotNull('financial_version'))->exists(), 409,
                'Giữ nguyên dòng hóa đơn gốc; dùng chứng từ điều chỉnh liên kết.');
        };
        static::updating($guard);
        static::deleting($guard);
    }

    protected $fillable = [
        'invoice_id',
        'vn_package_id',
        'weight',
        'volume',
        'shipping_fee',
        'payment_voucher_package_id',
        'item_type',
        'description',
        'quantity',
        'unit_price',
        'amount',
        'metadata',
    ];

    protected $casts = [
        'weight' => 'float',
        'volume' => 'float',
        'shipping_fee' => 'float',
        'quantity' => 'float',
        'unit_price' => 'float',
        'amount' => 'float',
        'metadata' => 'array',
    ];
}
