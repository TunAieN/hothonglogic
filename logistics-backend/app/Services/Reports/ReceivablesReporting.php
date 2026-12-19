<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

final class ReceivablesReporting
{
    public function query(FinancialReportScope $s, bool $includeOpening = false)
    {
        $now = now('UTC')->format('Y-m-d H:i:s');
        $net=\App\Models\PaymentVoucher::netPayableSql('v');$paid=\App\Models\PaymentVoucher::netPaidSql('v');$remaining=\App\Models\PaymentVoucher::remainingSql('v');
        $vouchers = $includeOpening ? $s->vouchers(false)->where('v.created_at', '<', $s->until) : $s->vouchers();
        $base = $vouchers->leftJoin('payment_collection_authorizations as a', 'a.payment_voucher_id', '=', 'v.id')
            ->selectRaw("v.id, v.voucher_code code, c.name customer, v.created_at date, v.status status,
                $net amount, $paid paid, GREATEST(0,$remaining) remaining,
                a.due_at dueAt, a.method method,
                CASE WHEN a.status='approved' AND a.returned_at IS NULL AND a.revoked_at IS NULL
                    AND (a.handed_over_at IS NOT NULL OR a.shipping_task_id IS NOT NULL OR a.approval_expires_at > ?)
                    THEN CASE WHEN a.method='postpaid' THEN CASE WHEN a.due_at IS NULL THEN 'postpaid_unknown_due' WHEN a.due_at < ? THEN 'postpaid_overdue' ELSE 'postpaid_not_due' END
                    WHEN a.method IN ('cod','deposit_cod') THEN CASE WHEN a.delivered_at IS NOT NULL THEN 'cod_waiting_transfer' WHEN a.handed_over_at IS NOT NULL THEN 'cod_waiting_collection' ELSE 'cod_approved_not_delivered' END
                    WHEN a.method='pickup' THEN 'pickup' ELSE 'unclassified' END
                WHEN v.status='partial_paid' THEN 'partial_paid' ELSE 'prepayment' END category", [$now, $now]);

        return DB::query()->fromSub($base, 'receivables')->where('remaining', '>', 0);
    }

    public function totals(FinancialReportScope $s): array
    {
        $r = $this->query($s)->selectRaw('category, SUM(remaining) amount')->groupBy('category')->pluck('amount', 'category');
        $out = ['remaining' => 0, 'postpaid' => 0, 'cod' => 0, 'overdue' => 0];
        foreach ($r as $key => $amount) {
            $v = FinancialReportScope::money($amount);
            $out['remaining'] += $v;
            if (str_starts_with($key, 'postpaid_')) {
                $out['postpaid'] += $v;
            }
            if (str_starts_with($key, 'cod_')) {
                $out['cod'] += $v;
            }
            if ($key === 'postpaid_overdue') {
                $out['overdue'] += $v;
            }
        }

        return $out;
    }

    public function rows(FinancialReportScope $s): array
    {
        return $s->page($this->query($s), ['date' => 'date', 'amount' => 'amount', 'remaining' => 'remaining']);
    }
}
