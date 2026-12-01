<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CrossBorderService extends Model
{
    protected $casts = [
        'is_active' => 'boolean',
        'is_demo' => 'boolean',
    ];

    public function offerings(): HasMany
    {
        return $this->hasMany(PartnerServiceOffering::class, 'service_id');
    }
}
