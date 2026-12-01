<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PartnerServiceOffering extends Model
{
    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(CrossBorderRoute::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(CrossBorderService::class);
    }

    public function rateCards(): HasMany
    {
        return $this->hasMany(PartnerRateCard::class);
    }
}
