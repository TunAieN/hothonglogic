<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrossBorderRoute extends Model
{
    protected $casts = [
        'is_demo' => 'boolean',
    ];

    public function cnWarehouse(): BelongsTo
    {
        return $this->belongsTo(CnWarehouse::class);
    }

    public function vnWarehouse(): BelongsTo
    {
        return $this->belongsTo(VnWarehouse::class);
    }

    public function offerings(): HasMany
    {
        return $this->hasMany(PartnerServiceOffering::class, 'route_id');
    }
}
