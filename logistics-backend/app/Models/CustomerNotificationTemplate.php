<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerNotificationTemplate extends Model
{
    protected $fillable = ['type', 'title', 'body', 'created_by'];
}
