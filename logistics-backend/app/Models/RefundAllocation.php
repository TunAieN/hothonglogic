<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundAllocation extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['amount_vnd' => 'integer', 'settlement_snapshot' => 'array', 'reservation_at' => 'datetime', 'executed_at' => 'datetime', 'reconciled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $record) {
            abort_if($record->isDirty(['refund_request_id', 'financial_adjustment_item_id', 'payment_allocation_id', 'amount_vnd', 'settlement_method', 'idempotency_key', 'reversal_of_id']), 409, 'Không sửa nguồn hoặc số tiền đã giữ để hoàn.');
        });
        static::deleting(fn () => abort(409, 'Không xóa lịch sử phân bổ hoàn tiền.'));
    }

    public function refund() { return $this->belongsTo(RefundRequest::class, 'refund_request_id'); }
    public function adjustmentItem() { return $this->belongsTo(FinancialAdjustmentItem::class, 'financial_adjustment_item_id'); }
    public function paymentAllocation() { return $this->belongsTo(PaymentAllocation::class); }
}
