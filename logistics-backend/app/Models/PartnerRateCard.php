<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PartnerRateCard extends Model
{
    protected $casts = [
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_demo' => 'boolean',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    public function offering(): BelongsTo
    {
        return $this->belongsTo(PartnerServiceOffering::class, 'partner_service_offering_id');
    }

    public function tiers(): HasMany
    {
        return $this->hasMany(PartnerRateTier::class, 'rate_card_id');
    }
}
