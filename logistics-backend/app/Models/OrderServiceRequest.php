<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderServiceRequest extends Model
{
    protected $guarded = [];

    protected $casts = ['item_ids' => 'array', 'price_snapshot' => 'array', 'accepted_at' => 'datetime', 'cancelled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $request) {
            \App\Services\Orders\ValueAddedCatalogue::assertOffered((int) $request->service_id);
        });
        static::saving(function (self $request) {
            $request->active_slot = $request->status === 'cancelled' ? null : 1;
            abort_if($request->exists && $request->getOriginal('status') === 'cancelled' && $request->isDirty(), 409, 'Không sửa lịch sử đăng ký đã hủy; tạo yêu cầu dịch vụ mới.');
        });
        static::deleting(fn () => abort(409, 'Không xóa lịch sử đăng ký dịch vụ.'));
    }

    public function tasks()
    {
        return $this->hasMany(OrderServiceTask::class, 'request_id');
    }
}
