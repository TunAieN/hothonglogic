<?php

namespace App\Models;

use App\Models\Concerns\ImmutableFinancialHistory;
use Illuminate\Database\Eloquent\Model;

class FinancialActionReceipt extends Model
{
    use ImmutableFinancialHistory;
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['response_snapshot' => 'array', 'created_at' => 'datetime'];
}
