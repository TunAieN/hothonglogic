<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PartnerBatchCost extends Model
{
    protected $casts = [
        'chargeable_weight' => 'decimal:3',
        'estimated_total' => 'decimal:2',
        'confirmed_total' => 'decimal:2',
        'surcharge_total' => 'decimal:2',
        'rate_snapshot' => 'array',
        'confirmed_at' => 'datetime',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CnBatch::class, 'cn_batch_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    public function rateCard(): BelongsTo
    {
        return $this->belongsTo(PartnerRateCard::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PartnerBatchCostAllocation::class);
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
