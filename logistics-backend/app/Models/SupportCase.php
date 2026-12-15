<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportCase extends Model
{
    public function resolution() { return $this->hasOne(CaseResolution::class); }
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'open', 'priority' => 'normal', 'version' => 1];

    protected $casts = ['due_at' => 'datetime', 'resolved_at' => 'datetime', 'version' => 'integer'];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function cnPackage()
    {
        return $this->belongsTo(CnPackage::class);
    }

    public function vnPackage()
    {
        return $this->belongsTo(VnPackage::class);
    }

    public function vnBatchReceipt()
    {
        return $this->belongsTo(VnBatchReceipt::class);
    }

    public function messages()
    {
        return $this->hasMany(CaseMessage::class);
    }

    public function attachments()
    {
        return $this->hasMany(CaseAttachment::class);
    }

    public function actions()
    {
        return $this->hasMany(CaseAction::class);
    }

    public function refunds()
    {
        return $this->hasMany(RefundRequest::class);
    }

    public function workItems()
    {
        return $this->hasMany(CaseWorkItem::class);
    }
}
