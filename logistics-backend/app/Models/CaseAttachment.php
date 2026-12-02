<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaseAttachment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path'];

    protected $casts = ['internal' => 'boolean'];
}
