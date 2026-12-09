<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderPurchaseAssignment extends Model
{
    protected $primaryKey = 'order_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['assigned_at' => 'datetime', 'accepted_at' => 'datetime', 'started_at' => 'datetime', 'version' => 'integer'];

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
