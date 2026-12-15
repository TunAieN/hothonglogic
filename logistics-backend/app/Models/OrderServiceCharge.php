<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderServiceCharge extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $charge) {
            abort_if($charge->isDirty(['order_id', 'service_id', 'rate_card_id', 'rate_detail_id', 'charge_key', 'base_amount_vnd', 'percentage', 'gross_amount_vnd', 'discount_amount_vnd', 'final_amount_vnd', 'calculation_snapshot', 'confirmed_by', 'confirmed_at']), 409,
                'Khoản phí đã khóa; chưa hỗ trợ điều chỉnh/miễn phí sau xác nhận. Cần quy trình phê duyệt và lịch sử tài chính.');
        });
        static::deleting(fn () => abort(409, 'Không xóa lịch sử khoản phí mua hộ.'));
    }

    protected $guarded = [];

    protected $casts = ['calculation_snapshot' => 'array', 'base_amount_vnd' => 'integer', 'percentage' => 'decimal:4', 'gross_amount_vnd' => 'integer', 'discount_amount_vnd' => 'integer', 'final_amount_vnd' => 'integer', 'confirmed_cost_vnd' => 'integer', 'confirmed_at' => 'datetime'];

    public function rateCard()
    {
        return $this->belongsTo(FeeRateCard::class, 'rate_card_id');
    }
}
