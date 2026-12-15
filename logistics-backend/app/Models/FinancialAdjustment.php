<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialAdjustment extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['total_amount_vnd' => 'integer', 'version' => 'integer', 'metadata' => 'array', 'approved_at' => 'datetime', 'posted_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $record) {
            abort_if($record->getOriginal('status') === 'posted', 409, 'Chứng từ đã ghi sổ không được sửa. Lập chứng từ đảo có liên kết.');
        });
        static::deleting(fn () => abort(409, 'Không xóa chứng từ điều chỉnh tài chính.'));
    }

    public function items() { return $this->hasMany(FinancialAdjustmentItem::class, 'adjustment_id'); }
    public function supportCase() { return $this->belongsTo(SupportCase::class); }
    public function customer() { return $this->belongsTo(Customer::class); }
    public function reversalOf() { return $this->belongsTo(self::class, 'reversal_of_id'); }
}
