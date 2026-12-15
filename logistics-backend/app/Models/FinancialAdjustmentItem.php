<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialAdjustmentItem extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['affected_quantity' => 'integer', 'eligible_goods_vnd' => 'integer', 'amount_vnd' => 'integer', 'calculation_snapshot' => 'array'];

    protected static function booted(): void
    {
        $immutable = function (self $item) {
            abort_if($item->adjustment()->whereIn('status', ['approved', 'posted'])->exists(), 409, 'Chi tiết chứng từ đã duyệt không được sửa hoặc xóa.');
        };
        static::updating($immutable);
        static::deleting($immutable);
    }

    public function adjustment() { return $this->belongsTo(FinancialAdjustment::class, 'adjustment_id'); }
    public function order() { return $this->belongsTo(Order::class); }
    public function orderItem() { return $this->belongsTo(OrderItem::class); }
    public function application() { return $this->hasOne(FinancialAdjustmentApplication::class, 'adjustment_item_id'); }
}
