<?php

namespace App\Models\Concerns;

trait ImmutableFinancialHistory
{
    protected static function bootImmutableFinancialHistory(): void
    {
        static::updating(fn () => abort(409, 'Lịch sử tài chính chỉ được bổ sung chứng từ đảo, không sửa trực tiếp.'));
        static::deleting(fn () => abort(409, 'Không xóa lịch sử tài chính.'));
    }
}
