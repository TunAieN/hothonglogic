<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerTransportEvent extends Model
{
    protected $casts = [
        'occurred_at' => 'datetime',
        'recorded_at' => 'datetime',
    ];

    public const RECORDED_TIME_KEY_PREFIX = 'recorded:';

    public function usesRecordedTime(): bool
    {
        return $this->request_key !== null
            && $this->event_key === self::RECORDED_TIME_KEY_PREFIX.$this->request_key;
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CnBatch::class, 'cn_batch_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
