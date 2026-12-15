<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderServiceChargeLine extends Model
{
    protected $guarded = [];

    protected $casts = ['amount_vnd' => 'integer', 'confirmed_cost_vnd' => 'integer', 'calculation_snapshot' => 'array', 'confirmed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn (self $line) => abort_if($line->isDirty(['service_charge_id', 'service_task_id', 'cn_package_id', 'amount_vnd', 'calculation_snapshot', 'confirmed_at']), 409, 'Phí thực hiện đã khóa; điều chỉnh qua chứng từ tài chính.'));
        static::deleting(fn () => abort(409, 'Không xóa lịch sử phí dịch vụ.'));
    }

    public function charge()
    {
        return $this->belongsTo(OrderServiceCharge::class, 'service_charge_id');
    }
}
