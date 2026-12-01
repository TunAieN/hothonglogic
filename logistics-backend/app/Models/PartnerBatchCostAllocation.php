<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerBatchCostAllocation extends Model
{
    protected $casts = [
        'allocated_weight' => 'decimal:3',
        'allocated_amount' => 'decimal:2',
    ];

    public function batchCost(): BelongsTo
    {
        return $this->belongsTo(PartnerBatchCost::class, 'partner_batch_cost_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(CnPackage::class, 'cn_package_id');
    }
}
