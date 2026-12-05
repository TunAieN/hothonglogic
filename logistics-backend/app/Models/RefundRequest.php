<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundRequest extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['amount_vnd' => 'integer', 'deduction_vnd' => 'integer', 'reviewed_eligible_vnd' => 'integer', 'executed_at' => 'datetime', 'settlement_snapshot' => 'array'];

    public function supportCase()
    {
        return $this->belongsTo(SupportCase::class);
    }
}
