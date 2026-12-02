<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseAction extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['data' => 'array', 'internal' => 'boolean'];

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
