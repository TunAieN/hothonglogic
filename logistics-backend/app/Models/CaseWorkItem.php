<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseWorkItem extends Model
{
    public function supportCase()
    {
        return $this->belongsTo(SupportCase::class, 'support_case_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    protected $attributes = ['version' => 1, 'status' => 'pending', 'required' => true];

    protected $guarded = ['id'];

    protected $casts = ['required' => 'boolean', 'details' => 'array', 'due_at' => 'datetime', 'version' => 'integer'];
}
