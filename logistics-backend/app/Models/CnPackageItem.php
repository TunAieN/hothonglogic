<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CnPackageItem extends Model
{
    protected static function booted(): void
    {
        $guard = function (self $item) {
            \App\Services\Orders\ConsignmentScope::assertPackageMutable((int) $item->cn_package_id);
            if (\Illuminate\Support\Facades\Schema::hasTable('order_service_tasks')) {
                abort_if(\App\Models\OrderServiceTask::where('cn_package_id', $item->cn_package_id)->whereIn('status', ['in_progress', 'completed'])->exists(), 409, 'Kiện đã thực hiện dịch vụ; thay đổi số lượng cần đối soát và lịch sử điều chỉnh.');
            }
            if ($item->exists && $item->getOriginal('cn_package_id') !== $item->cn_package_id) \App\Services\Orders\ConsignmentScope::assertPackageMutable((int) $item->getOriginal('cn_package_id'));
        };
        static::saving(function (self $item) use ($guard) {
            $guard($item);
            $excluded = OrderItem::whereKey($item->order_item_id)->where('quantity', 0)->first();
            abort_if($excluded?->order?->service_order_kind === 'consignment',
                409, 'Sản phẩm đã được loại khỏi phạm vi ký gửi; ghi nhận hàng phát sinh qua hỗ trợ.');
        });
        static::deleting($guard);
        static::saved(function (self $item) {
            if (! \Illuminate\Support\Facades\Schema::hasTable('order_service_requests')) return;
            $package = $item->package()->first();
            if (! $package?->order_id || ! $package->received_at) return;
            \Illuminate\Support\Facades\DB::transaction(function () use ($package) {
                Order::lockForUpdate()->findOrFail($package->order_id);
                app(\App\Services\Fees\ValueAddedService::class)->mapPackage($package);
            }, 3);
        });
    }

    protected $fillable = [
        'cn_package_id',
        'order_item_id',
        'quantity',
    ];

    public function package()
    {
        return $this->belongsTo(CnPackage::class, 'cn_package_id');
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }
}
