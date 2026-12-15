<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderServiceTask extends Model
{
    protected $guarded = [];

    protected $casts = ['calculation_snapshot' => 'array', 'evidence' => 'array', 'actual_quantity' => 'decimal:6', 'amount_vnd' => 'integer', 'confirmed_cost_vnd' => 'integer', 'completed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn (self $task) => abort_if(in_array($task->getOriginal('status'), ['completed', 'cancelled'], true) && $task->isDirty(), 409, 'Kết quả đã hoàn thành hoặc hủy bất biến; giữ lịch sử và tạo yêu cầu mới nếu cần.'));
        static::deleting(fn () => abort(409, 'Không xóa lịch sử thực hiện dịch vụ.'));
    }
}
