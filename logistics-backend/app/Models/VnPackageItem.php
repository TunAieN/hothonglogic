<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VnPackageItem extends Model
{
    protected $fillable = [
        'vn_package_id',
        'order_item_id',
        'product_name_snapshot',
        'variant_snapshot',
        'expected_quantity',
        'received_quantity',
        'damaged_quantity',
        'discrepancy_type',
        'received_sku',
        'received_variant',
        'condition_status',
        'note',
    ];

    protected $casts = [
        'expected_quantity' => 'integer',
        'received_quantity' => 'integer',
        'damaged_quantity' => 'integer',
    ];

    protected $appends = ['missing_quantity', 'good_quantity'];

    public function getMissingQuantityAttribute(): int
    {
        return max(0, $this->expected_quantity - $this->received_quantity);
    }

    public function getGoodQuantityAttribute(): ?int
    {
        if (in_array($this->discrepancy_type, ['wrong_color', 'wrong_size', 'wrong_sku'], true)) {
            return 0;
        }

        return $this->damaged_quantity === null ? null : max(0, $this->received_quantity - $this->damaged_quantity);
    }

    public function package()
    {
        return $this->belongsTo(VnPackage::class, 'vn_package_id');
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }
}
