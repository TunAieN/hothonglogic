<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ChinaPurchaseEvidence extends Model
{
    public const DEMO_COPY_DIRECTORY = 'private/china-purchase-evidence/demo/';

    protected $table = 'china_purchase_evidence';

    protected $fillable = ['original_path', 'original_filename', 'published_path', 'published_at', 'uploaded_by', 'evidence_type', 'mime_type', 'file_size', 'reviewed_by'];

    protected $hidden = ['original_path', 'published_path', 'uploaded_by', 'reviewed_by'];

    protected $casts = ['published_at' => 'datetime'];

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_path')->whereNotNull('published_at')
            ->whereColumn('published_path', '!=', 'original_path');
    }

    public function isWithdrawn(): bool
    {
        return $this->reviewed_by !== null && $this->published_path === null && $this->published_at === null;
    }

    public function isDemoCopy(): bool
    {
        return str_starts_with($this->published_path ?? '', self::DEMO_COPY_DIRECTORY);
    }
}
