<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundRequest extends Model
{
    protected static function booted(): void
    {
        static::updating(function(self $refund){
            if(!$refund->getOriginal('financial_adjustment_id'))return;
            abort_if($refund->isDirty(['support_case_id','financial_adjustment_id','payment_transaction_id','source_ledger_id','source_type','settlement_method',
                'amount_vnd','deduction_vnd','resolution_id','idempotency_key','proposed_by']),409,'Không sửa nguồn, ý định hoặc số tiền của yêu cầu hoàn đã phân bổ.');
        });
        static::deleting(fn(self $refund)=>abort_if((bool)$refund->financial_adjustment_id,409,'Không xóa yêu cầu hoàn có lịch sử phân bổ.'));
    }
    protected $guarded = ['id'];

    protected $casts = ['amount_vnd' => 'integer', 'deduction_vnd' => 'integer', 'reviewed_eligible_vnd' => 'integer', 'executed_at' => 'datetime', 'settlement_snapshot' => 'array'];

    public function supportCase()
    {
        return $this->belongsTo(SupportCase::class);
    }
}
