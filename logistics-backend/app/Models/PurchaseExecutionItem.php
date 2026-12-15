<?php

namespace App\Models;

use App\Models\Concerns\ImmutableFinancialHistory;
use Illuminate\Database\Eloquent\Model;

class PurchaseExecutionItem extends Model
{
    use ImmutableFinancialHistory;
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['quantity' => 'integer', 'goods_value_vnd' => 'integer', 'execution_snapshot' => 'array', 'confirmed_at' => 'datetime', 'created_at' => 'datetime'];
}
