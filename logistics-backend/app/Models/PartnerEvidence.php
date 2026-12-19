<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerEvidence extends Model
{
    protected $table = 'partner_evidences';

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CnBatch::class, 'cn_batch_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(CnPackage::class, 'cn_package_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(LogisticsPartner::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
