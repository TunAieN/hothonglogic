<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;

final class CashCollectionReporting
{
    public function query(FinancialReportScope $s)
    {
        // No voucher creation-date restriction on cash received in this period.
        $t = DB::table('payment_transactions as t')->joinSub($s->vouchers(false, true)->select('v.id', 'v.voucher_code', 'v.voucher_type', 'c.name'), 'v', 'v.id', '=', 't.payment_voucher_id')
            ->where('t.status', 'confirmed');
        $s->dates($t, 't.received_at');
        if (! empty($s->input['paymentMethod'])) {
            $t->where('t.payment_method', $s->input['paymentMethod']);
        }
        $t->selectRaw("CONCAT('transaction:',t.id) id, t.transaction_code code, t.payment_voucher_id voucherId, v.voucher_code voucherCode, v.name customer,
            t.received_at date, t.amount amount, t.payment_method method, t.provider provider,
            CASE WHEN ".FinancialReportScope::qaSql('t')." THEN 'qa_cod' WHEN t.payment_method='customer_balance' THEN 'wallet_used'
            WHEN v.voucher_type IN ('deposit','shipping_deposit') THEN 'deposit_received' ELSE 'voucher_payment' END category");
        // Wallet topups have no payment_transaction. Use the single processed webhook linked to its ledger+intent.
        $topup = DB::table('customer_payment_intents as i')->join('customer_balance_ledgers as l', 'l.id', '=', 'i.ledger_id')
            ->join('customers as c', 'c.id', '=', 'i.customer_id')->where('i.type', 'wallet_topup')->where('i.status', 'completed')
            ->whereNull('i.payment_transaction_id')
            ->joinSub(DB::table('sepay_webhook_events')->where('status', 'processed')->selectRaw('payment_intent_id, MIN(id) event_id')->groupBy('payment_intent_id'), 'one_event', 'one_event.payment_intent_id', '=', 'i.id')
            ->join('sepay_webhook_events as e', 'e.id', '=', 'one_event.event_id');
        $s->filterCustomers($topup);
        $s->dates($topup, 'e.occurred_at');
        foreach (['customerId' => 'i.customer_id', 'customerGroup' => 'c.vip_group'] as $key => $column) {
            if (! empty($s->input[$key])) {
                $topup->where($column, $s->input[$key]);
            }
        }
        // A topup cannot be assigned to a warehouse, route, freight service or voucher status.
        foreach (['warehouseId', 'routeId', 'cnWarehouseId', 'serviceCode', 'partnerId', 'costStatus', 'paymentStatus', 'orderKind', 'vasServiceCode'] as $key) {
            if (isset($s->input[$key]) && $s->input[$key] !== '') {
                $topup->whereRaw('1=0');
            }
        }
        if (! empty($s->input['paymentMethod']) && $s->input['paymentMethod'] !== 'bank_transfer') {
            $topup->whereRaw('1=0');
        }
        $topup->selectRaw("CONCAT('topup:',i.id) id, i.reference code, NULL voucherId, NULL voucherCode, c.name customer,
            e.occurred_at date, e.amount_vnd amount, 'bank_transfer' method, 'sepay' provider, 'wallet_topup' category");

        return DB::query()->fromSub($t->unionAll($topup), 'cash');
    }

    public function totals(FinancialReportScope $s): array
    {
        $rows = $this->query($s)->selectRaw('category, SUM(amount) amount')->groupBy('category')->pluck('amount', 'category');
        $result = [];
        foreach (['deposit_received', 'voucher_payment', 'wallet_topup', 'wallet_used', 'qa_cod'] as $key) {
            $result[$key] = FinancialReportScope::money($rows[$key] ?? 0);
        }
        $result['cash'] = $result['deposit_received'] + $result['voucher_payment'] + $result['wallet_topup'];

        return $result;
    }

    public function rows(FinancialReportScope $s): array
    {
        return $s->page($this->query($s), ['date' => 'date', 'amount' => 'amount']);
    }

    public function timeline(FinancialReportScope $s): array
    {
        return $this->query($s)->whereNotIn('category', ['wallet_used', 'qa_cod'])->selectRaw($s->period('date').' period, SUM(amount) amount')
            ->groupBy('period')->pluck('amount', 'period')->map(fn ($v) => FinancialReportScope::money($v))->all();
    }

    public function groups(FinancialReportScope $s): array
    {
        return $this->query($s)->selectRaw("'method' dimension, CONCAT(method, ' / ', COALESCE(provider,'manual'), ' / ', category) label, SUM(amount) amount, COUNT(*) count, MAX(date) latestAt")
            ->groupBy('method', 'provider', 'category')->get()->map(fn ($r) => (array) $r)->all();
    }
}
