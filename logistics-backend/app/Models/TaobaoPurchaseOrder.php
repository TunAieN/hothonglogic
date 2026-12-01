<?php

namespace App\Models;

use App\Services\Orders\ChinaPurchaseShipping;
use Illuminate\Database\Eloquent\Model;

class TaobaoPurchaseOrder extends Model
{
    protected $fillable = ['order_id', 'platform', 'external_order_code', 'shop_id', 'shop_name', 'purchased_at', 'note', 'shop_exception_reason', 'status', 'created_by', 'updated_by', 'confirmed_by', 'confirmed_at'];

    protected $casts = [
        'purchased_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'china_shipping_cny' => 'decimal:2',
        'china_shipping_refund_cny' => 'decimal:2',
        'china_shipping_rate' => 'decimal:6',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function items()
    {
        return $this->hasMany(TaobaoPurchaseOrderItem::class);
    }

    public function evidence()
    {
        return $this->hasMany(ChinaPurchaseEvidence::class);
    }

    public function getChinaShippingVersionAttribute(): string
    {
        return ChinaPurchaseShipping::version($this);
    }

    public function trackings()
    {
        return $this->belongsToMany(OrderTracking::class, 'taobao_purchase_order_trackings')->withPivot('linked_by')->withTimestamps();
    }

    public function getDomesticReceiptRemainingAttribute(): ?int
    {
        return app(\App\Services\Orders\DomesticTrackingPurchase::class)->remainingToReceive($this);
    }

    public function getDomesticTrackingQuotaAttribute(): array
    {
        return app(\App\Services\Orders\DomesticTrackingPurchase::class)->quota($this);
    }
}
