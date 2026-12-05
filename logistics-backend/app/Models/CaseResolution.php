<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseResolution extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['compensation_limit_vnd' => 'integer', 'version' => 'integer', 'approved_at' => 'datetime'];

    public function supportCase()
    {
        return $this->belongsTo(SupportCase::class);
    }
}
