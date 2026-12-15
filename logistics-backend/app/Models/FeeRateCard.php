<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeRateCard extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $card) {
            abort_if(str_starts_with((string) $card->getOriginal('name'), \App\Services\Orders\ConsignmentPilot::RATE_PREFIX),
                409, 'Bảng giá thử ký gửi được khóa riêng và không thể công bố.');
            if ($card->getOriginal('status') !== 'draft') {
                abort_if(array_diff(array_keys($card->getDirty()), ['status', 'updated_at']) !== [] || ($card->isDirty('status') && $card->status !== 'retired'), 409, 'Bảng giá đã công bố bất biến; cần tạo phiên bản mới.');
            }
        });
        static::deleting(fn () => abort(409, 'Giữ lịch sử phiên bản bảng giá.'));
    }

    protected $guarded = [];

    protected $casts = ['effective_from' => 'datetime', 'effective_to' => 'datetime', 'approved_at' => 'datetime'];

    public function details()
    {
        return $this->hasMany(FeeRateDetail::class, 'rate_card_id')->orderBy('sort_order');
    }
}
