<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LogisticsPartner extends Model
{
    protected $casts = [
        'is_demo' => 'boolean',
    ];

    public function offerings(): HasMany
    {
        return $this->hasMany(PartnerServiceOffering::class, 'partner_id');
    }

    public function warehouseAssignments(): HasMany
    {
        return $this->hasMany(PartnerUserWarehouse::class, 'partner_id');
    }
}
