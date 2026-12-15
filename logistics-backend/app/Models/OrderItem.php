<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected static function booted(): void
    {
        $guard = function (OrderItem $item) {
            $order = $item->order;
            if ($order?->purchase_fee_eligible && OrderServiceCharge::where('order_id', $order->id)->exists()) {
                abort(409, 'Sản phẩm đã khóa phí mua hộ; cần chứng từ điều chỉnh được phê duyệt, không sửa giá trị gốc.');
            }
        };
        static::saving(function (OrderItem $item) use ($guard) {
            if ($item->order?->service_order_kind === 'consignment') {
                if ($item->exists && $item->isDirty('order_id')) \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $item->getOriginal('order_id'));
                \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $item->order_id);
                abort_if((float) $item->price_cny !== 0.0 || (int) $item->unit_price_vnd !== 0 || (int) $item->subtotal_vnd !== 0 || (float) $item->subtotal_cny !== 0.0, 422, 'Giá trị khai báo ký gửi không phải tiền hàng.');
            }
            if ($item->isDirty(['price_cny','quantity','order_id','subtotal_vnd','subtotal_cny','unit_price_vnd','exchange_rate'])) $guard($item);
        });
        static::deleting(function (OrderItem $item) use ($guard) {
            abort_if($item->order?->service_order_kind === 'consignment', 409, 'Giữ lịch sử khai báo ký gửi; xử lý thay đổi phạm vi qua hỗ trợ.');
            $guard($item);
        });
    }

    protected $fillable = [
        'order_id',
        'product_name',
        'product_link',
        'price_cny',
        'exchange_rate',
        'unit_price_vnd',
        'quantity',
        'subtotal_cny',
        'subtotal_vnd',
        'note',
        'product_image',
        'seller',
        'shop_id',
        'shop_name',
        'size',
        'color',
    ];

    protected $casts = [
        'price_cny' => 'decimal:2',
        'exchange_rate' => 'decimal:4',
        'unit_price_vnd' => 'integer',
        'quantity' => 'integer',
        'subtotal_cny' => 'decimal:2',
        'subtotal_vnd' => 'integer',
    ];

    public function getNoteAttribute($value): ?string
    {
        return \App\Services\Orders\ShopSourceSnapshot::humanNote($value, $this->attributes['product_link'] ?? null);
    }

    public function setNoteAttribute($value): void
    {
        $url=$this->attributes['product_link'] ?? null;
        $incoming=\App\Services\Orders\ShopSourceSnapshot::authenticated($value);
        if (\App\Services\Orders\ShopSourceSnapshot::read($value,$url)
            || ($incoming && isset($incoming['order_edit']) && ($incoming['product_url'] ?? '') === ($url ?? ''))) {
            $this->attributes['note']=$value; return;
        }
        $profile=\App\Services\Orders\ShopSourceSnapshot::authenticated($this->attributes['note'] ?? null);
        $this->attributes['note']=$profile ? \App\Services\Orders\ShopSourceSnapshot::append($value,$profile) : $value;
    }

    public function getShopSourceAttribute(): ?array
    {
        $profile=\App\Services\Orders\ShopSourceSnapshot::authenticated($this->attributes['note'] ?? null);
        if ($profile && !\App\Services\Orders\ShopSourceSnapshot::sameProduct($profile['product_url'] ?? null,$this->attributes['product_link'] ?? null)) return [...$profile,'shop_id'=>null,'verification_status'=>'conflict'];
        return $profile;
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function packageItems()
    {
        return $this->hasMany(CnPackageItem::class);
    }

    public function trackingItems()
    {
        return $this->hasMany(OrderTrackingItem::class);
    }

    public function taobaoPurchaseItems()
    {
        return $this->hasMany(TaobaoPurchaseOrderItem::class);
    }
}
