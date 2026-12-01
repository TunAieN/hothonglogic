<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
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
        if (\App\Services\Orders\ShopSourceSnapshot::read($value,$url)) { $this->attributes['note']=$value; return; }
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
