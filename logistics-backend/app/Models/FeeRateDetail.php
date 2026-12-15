<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeeRateDetail extends Model
{
    protected $guarded = [];

    protected $casts = ['amount_from_vnd' => 'integer', 'amount_to_vnd' => 'integer', 'percentage' => 'decimal:4'];
}
