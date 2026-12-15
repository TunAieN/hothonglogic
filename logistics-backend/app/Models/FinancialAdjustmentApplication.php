<?php

namespace App\Models;

use App\Models\Concerns\ImmutableFinancialHistory;
use Illuminate\Database\Eloquent\Model;

class FinancialAdjustmentApplication extends Model
{
    use ImmutableFinancialHistory;
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['created_at' => 'datetime'];
}
