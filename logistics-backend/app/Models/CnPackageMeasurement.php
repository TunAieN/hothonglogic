<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CnPackageMeasurement extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['measured_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => abort(409, 'Cân đo bất biến; tạo lần cân mới kèm lý do.'));
        static::deleting(fn () => abort(409, 'Không xóa lịch sử cân đo.'));
    }
}
