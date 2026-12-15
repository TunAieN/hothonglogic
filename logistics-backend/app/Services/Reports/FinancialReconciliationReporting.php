<?php

namespace App\Services\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FinancialReconciliationReporting
{
    public function query(FinancialReportScope $s)
    {
        $invoiceItems = DB::table('invoice_items')->selectRaw('invoice_id, SUM(amount) actual, COUNT(*) lineCount')->groupBy('invoice_id');
        $invoices = DB::table('invoices as i')->joinSub($s->vouchers()->select('v.id', 'v.voucher_code', 'c.name'), 'v', 'v.id', '=', 'i.payment_voucher_id')
            ->leftJoinSub($invoiceItems, 'd', 'd.invoice_id', '=', 'i.id')->whereIn('i.status', ['issued', 'confirmed'])
            ->where(fn ($q) => $q->whereNull('d.invoice_id')->orWhereRaw('d.actual <> i.total_amount'))
            ->selectRaw("CONCAT('invoice:',i.id) id, i.invoice_code code, v.id voucherId, v.voucher_code voucherCode, i.issued_at date,
                i.total_amount expected, d.actual actual, d.actual-i.total_amount difference, 'invoice_mismatch' category,
                'Tổng dòng hóa đơn khác tổng chứng từ; kiểm tra cấn trừ cọc và dòng phí cấp phiếu. Không tự điều chỉnh.' reason, v.name customer");
        $items = DB::table('payment_voucher_items')->selectRaw("payment_voucher_id, SUM(amount) actual,
            SUM(CASE WHEN item_type='deposit_applied' THEN 1 ELSE 0 END) deposits,
            SUM(CASE WHEN item_type='customer_credit' THEN 1 ELSE 0 END) credits,
            SUM(CASE WHEN item_type='legacy_reconciliation' THEN 1 ELSE 0 END) legacy")->groupBy('payment_voucher_id');
        $v = $s->vouchers()->leftJoinSub($items, 'd', 'd.payment_voucher_id', '=', 'v.id');
        $missingLegacy = [];
        // Some installations still retain legacy columns; others have completed the contract migration.
        if (Schema::hasColumn('payment_vouchers', 'deposit_applied')) {
            $missingLegacy[] = '(v.deposit_applied > 0 AND COALESCE(d.deposits,0)=0)';
        }
        if (Schema::hasColumn('payment_vouchers', 'customer_credit_applied')) {
            $missingLegacy[] = '(v.customer_credit_applied > 0 AND COALESCE(d.credits,0)=0)';
        }
        $condition = 'd.actual IS NULL OR d.actual <> v.total_amount OR d.legacy>0';
        if ($missingLegacy) {
            $condition .= ' OR '.implode(' OR ', $missingLegacy);
        }
        $v->whereRaw('('.$condition.')')->selectRaw("CONCAT('voucher:',v.id) id, v.voucher_code code, v.id voucherId, v.voucher_code voucherCode, v.created_at date,
            v.total_amount expected, d.actual actual, d.actual-v.total_amount difference, 'voucher_reconciliation' category,
            'Thiếu cấu phần, điều chỉnh legacy hoặc khoản cọc/ví chưa có dòng cấn trừ; cần đối soát chứng từ gốc.' reason, c.name customer");
        $missing = $s->vouchers()->where('v.status', 'paid')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('invoices as i')->whereColumn('i.payment_voucher_id', 'v.id')->whereIn('i.status', ['issued', 'confirmed']))
            ->selectRaw("CONCAT('missing-invoice:',v.id) id, v.voucher_code code, v.id voucherId, v.voucher_code voucherCode, v.created_at date,
                v.total_amount expected, NULL actual, NULL difference, 'missing_invoice' category,
                'Phiếu đã thanh toán chưa có hóa đơn hợp lệ; tiền thu vẫn lấy từ giao dịch confirmed.' reason, c.name customer");
        $undated = DB::table('payment_transactions as t')->joinSub($s->vouchers()->select('v.id', 'v.voucher_code', 'c.name'), 'v', 'v.id', '=', 't.payment_voucher_id')
            ->where('t.status', 'confirmed')->whereNull('t.received_at')->selectRaw("CONCAT('undated:',t.id) id, t.transaction_code code,
                v.id voucherId, v.voucher_code voucherCode, t.created_at date, t.amount expected, NULL actual, NULL difference,
                'missing_received_at' category, 'Giao dịch thiếu ngày thực nhận; chưa đưa vào dòng tiền theo kỳ.' reason, v.name customer");

        return DB::query()->fromSub($invoices->unionAll($v)->unionAll($missing)->unionAll($undated), 'quality');
    }

    public function rows(FinancialReportScope $s): array
    {
        return $s->page($this->query($s), ['date' => 'date', 'amount' => 'expected']);
    }

    public function trace(FinancialReportScope $s, int $voucherId): array
    {
        // Receipts in this period may belong to a voucher created in an earlier period.
        // Keep the financial permissions/dimensions while tracing the source document.
        $source = $s->vouchers(false, true)->where('v.id', $voucherId)->select('v.created_at')->first();
        abort_unless($source, 404);
        $invoices = DB::table('invoices')->where('payment_voucher_id', $voucherId)->selectRaw("CONCAT('invoice:',id) id, invoice_code code, issued_at date, 'invoice' category, status, total_amount amount, paid_amount paid, NULL reason");
        $transactions = DB::table('payment_transactions')->where('payment_voucher_id', $voucherId)
            ->selectRaw("CONCAT('transaction:',id) id, transaction_code code, received_at date, 'transaction' category, status, amount, NULL paid, CONCAT(payment_method,' / ',COALESCE(provider,'manual')) reason");
        $items = DB::table('payment_voucher_items')->where('payment_voucher_id', $voucherId)
            ->selectRaw("CONCAT('item:',id) id, item_type code, created_at date, 'voucher_item' category, NULL status, amount, NULL paid, description reason");
        $invoiceItems = DB::table('invoice_items as d')->join('invoices as i', 'i.id', '=', 'd.invoice_id')->where('i.payment_voucher_id', $voucherId)
            ->selectRaw("CONCAT('invoice-item:',d.id) id, CONCAT(i.invoice_code,' / ',COALESCE(d.item_type,'legacy')) code, i.issued_at date,
                'invoice_item' category, NULL status, d.amount amount, NULL paid,
                CONCAT(COALESCE(d.description,''),' / voucher_package=',COALESCE(d.payment_voucher_package_id,'NULL')) reason");
        $voucher = DB::table('payment_vouchers')->where('id', $voucherId)->selectRaw("CONCAT('voucher:',id) id, voucher_code code, created_at date,
            'voucher' category, status, total_amount amount, paid_amount paid, 'Tổng phiếu; cấn trừ xem các dòng cấu phần, không cộng lại dòng tổng.' reason");
        $orders = DB::table('orders as o')->where(function ($q) use ($voucherId) {
            $q->whereExists(fn ($p) => $p->selectRaw('1')->from('payment_voucher_packages as p')->where('p.payment_voucher_id', $voucherId)->whereColumn('p.order_id', 'o.id'))
                ->orWhereExists(fn ($v) => $v->selectRaw('1')->from('payment_vouchers as v')->where('v.id', $voucherId)->whereColumn('v.order_id', 'o.id'));
        })->selectRaw("CONCAT('order:',o.id) id, o.order_code code, o.created_at date, 'order' category, o.status status, NULL amount, NULL paid,
            'Liên kết đơn hàng; tiền tổng chỉ hiển thị ở cấp chứng từ để tránh đếm trùng.' reason");
        $trace=$invoices->unionAll($transactions)->unionAll($items)->unionAll($invoiceItems)->unionAll($voucher)->unionAll($orders);
        if(\App\Services\Finance\FinancialSchema::installed()){
            $adjustments=DB::table('financial_adjustments as a')->where('a.status','posted')->where(fn($q)=>$q->where('a.original_voucher_id',$voucherId)
                ->orWhereExists(fn($link)=>$link->selectRaw('1')->from('financial_adjustment_applications as ap')->join('financial_adjustment_items as d','d.id','=','ap.adjustment_item_id')
                    ->whereColumn('d.adjustment_id','a.id')->where('ap.payment_voucher_id',$voucherId)))
                ->selectRaw("CONCAT('adjustment:',a.id) id,a.adjustment_code code,a.posted_at date,'financial_adjustment' category,a.status,
                    CASE WHEN a.adjustment_type='credit' THEN -a.total_amount_vnd ELSE a.total_amount_vnd END amount,NULL paid,a.reason reason");
            $refunds=DB::table('refund_allocations as r')->join('payment_allocations as p','p.id','=','r.payment_allocation_id')->where('p.payment_voucher_id',$voucherId)
                ->selectRaw("CONCAT('refund-allocation:',r.id) id,CONCAT('Hoàn #',r.refund_request_id) code,r.executed_at date,'refund_allocation' category,r.status,
                    r.amount_vnd amount,NULL paid,CONCAT(r.settlement_method,' / nguồn phân bổ #',p.id) reason");
            $trace->unionAll($adjustments)->unionAll($refunds);
        }
        $result = $s->page(DB::query()->fromSub($trace, 'trace'), ['date' => 'date', 'amount' => 'amount']);
        // Fetch only the selected voucher's package rows, using the same contribution definition.
        $sourceDate = Carbon::parse($source->created_at, 'UTC')->setTimezone($s->timezone)->toDateString();
        $packageScope = new FinancialReportScope(array_replace($s->input, ['dateFrom' => $sourceDate, 'dateTo' => $sourceDate]));
        $packages = $s->page((new FreightContributionReporting)->query($packageScope)->where('voucherId', $voucherId), ['date' => 'date', 'amount' => 'amount']);

        $net=\App\Models\PaymentVoucher::netObligationSql('v');$paid=\App\Models\PaymentVoucher::settledSql('v');$remaining=\App\Models\PaymentVoucher::remainingSql('v');
        $header = $s->vouchers(false, true)->where('v.id', $voucherId)
            ->leftJoin('vn_warehouses as w', 'w.id', '=', 'v.vn_warehouse_id')
            ->leftJoin('payment_collection_authorizations as a', 'a.payment_voucher_id', '=', 'v.id')
            ->selectRaw("v.id, v.voucher_code code, v.voucher_type voucherType, v.status status, v.created_at date, c.name customer,
                $net amount, $paid paid, GREATEST(0,$remaining) remaining, w.name vnWarehouse, a.due_at dueAt, a.method method")->first();
        $totals = DB::table('payment_voucher_items')->where('payment_voucher_id', $voucherId)
            ->selectRaw('SUM(CASE WHEN amount>0 THEN amount ELSE 0 END) positiveAmount, SUM(CASE WHEN amount<0 THEN amount ELSE 0 END) adjustments, SUM(amount) actual')->first();
        $services = DB::table('payment_voucher_packages')->where('payment_voucher_id', $voucherId)->whereNotNull('service_name_snapshot')->distinct()->pluck('service_name_snapshot');
        $itemRows = DB::table('payment_voucher_items')->where('payment_voucher_id', $voucherId)
            ->selectRaw('id, item_type code, item_type category, created_at date, amount');
        $paymentRows = DB::table('payment_transactions')->where('payment_voucher_id', $voucherId)
            ->selectRaw('id, transaction_code code, received_at date, amount, status, payment_method method, provider');
        $signedItems = DB::table('payment_voucher_items')->where('payment_voucher_id', $voucherId)
            ->selectRaw("item_type, amount, CASE WHEN amount<0 THEN 'negative' ELSE 'positive' END direction");
        $componentTotals = DB::query()->fromSub($signedItems, 'signed_items')
            ->selectRaw("CONCAT(item_type,':',direction) id, item_type code, SUM(amount) amount")
            ->groupBy('item_type', 'direction')->get()->map(fn ($row) => (array) $row)->all();
        $related = DB::query()->fromSub(clone $invoices, 'related')->whereIn('category', ['invoice', 'order', 'voucher']);

        return ['voucher' => (array) $header + (array) $totals + ['service' => $services->count() === 1 ? $services->first() : ($services->count() > 1 ? 'Nhiều dịch vụ' : null)],
            'components' => $componentTotals,
            'related' => $s->page($related, ['date' => 'date', 'amount' => 'amount']),
            'items' => $s->page($itemRows, ['date' => 'date', 'amount' => 'amount']),
            'payments' => $s->page($paymentRows, ['date' => 'date', 'amount' => 'amount']),
            'documents' => $result, 'freight' => $packages];
    }
}
