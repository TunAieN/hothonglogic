<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerRateTier extends Model
{
    protected $casts = [
        'min_weight' => 'decimal:3',
        'max_weight' => 'decimal:3',
        'unit_price' => 'decimal:2',
    ];

    public function rateCard(): BelongsTo
    {
        return $this->belongsTo(PartnerRateCard::class);
    }
}
