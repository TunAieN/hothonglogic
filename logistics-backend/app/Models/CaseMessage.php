<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseMessage extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['internal' => false];

    protected $casts = ['internal' => 'boolean'];

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
