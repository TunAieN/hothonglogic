<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderConsignmentDetail extends Model
{
    protected $guarded = [];

    protected $casts = ['warehouse_snapshot' => 'array', 'shipping_policy_snapshot' => 'array', 'accepted_at' => 'datetime', 'assembled_at' => 'datetime'];

    public function deliveryAddress(): ?array
    {
        return $this->warehouse_snapshot['vn_delivery_address'] ?? null;
    }

    public function cnWarehouse()
    {
        return $this->belongsTo(CnWarehouse::class);
    }
}
