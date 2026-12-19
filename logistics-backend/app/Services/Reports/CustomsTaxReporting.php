<?php

namespace App\Services\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CustomsTaxReporting
{
    private function source(array $filters): Builder
    {
        $query = DB::table('batch_customs_tax_calculations as calc')
            ->join('batch_customs_tax_items as tax', 'tax.calculation_id', '=', 'calc.id')
            ->join('cn_batches as batch', 'batch.id', '=', 'calc.cn_batch_id')
            ->where('calc.status', 'confirmed')->whereNotNull('calc.confirmed_at')
            ->whereNotNull('tax.duty')->whereNotNull('tax.vat')->where('tax.unsupported', false);
        $this->batchFilters($query, $filters);
        foreach (['customerId' => 'customer_id', 'orderId' => 'order_id'] as $key => $field) {
            if (! empty($filters[$key])) $query->where('tax.goods_snapshot->'.$field, $filters[$key]);
        }
        if (! empty($filters['orderKind'])) {
            $query->join('orders as taxOrder', 'taxOrder.id', '=', DB::raw("JSON_UNQUOTE(JSON_EXTRACT(tax.goods_snapshot, '$.order_id'))"))
                ->whereRaw("COALESCE(taxOrder.service_order_kind,'purchase') = ?", [$filters['orderKind']]);
        }
        return $query;
    }

    private function batchFilters(Builder $query, array $filters): void
    {
        foreach (['batchId'=>'batch.id', 'partnerId'=>'batch.logistics_partner_id'] as $key => $field) {
            if (! empty($filters[$key])) $query->where($field, $filters[$key]);
        }
    }

    private function withVoucher(Builder $query): Builder
    {
        $active = DB::table('voucher_customs_tax_allocations as source')
            ->join('payment_vouchers as m', 'm.id', '=', 'source.payment_voucher_id')
            ->whereNotNull('source.reserved_tax_item_id')->whereNull('m.cancelled_at')
            ->whereIn('m.status', ['waiting_payment', 'partial_paid', 'paid'])
            ->select(['source.reserved_tax_item_id', 'source.duty_item_id', 'source.vat_item_id',
                'm.id', 'm.voucher_code', 'm.financial_version', 'm.paid_amount', 'm.created_at']);
        return $query->leftJoinSub($active, 'voucher', 'voucher.reserved_tax_item_id', '=', 'tax.id');
    }

    private function cohort(FinancialReportScope $scope): Builder
    {
        $query = $scope->dates($this->withVoucher($this->source($scope->input)), 'calc.confirmed_at');
        $allocations = $this->collectionEntries()->whereColumn('entry.payment_voucher_id', 'voucher.id')
            ->whereRaw('entry.payment_voucher_item_id IN (voucher.duty_item_id, voucher.vat_item_id)')
            ->selectRaw('COALESCE(SUM(entry.amount_vnd),0)');
        $rows = $query->selectRaw("tax.id, calc.cn_batch_id batch_id, batch.batch_code, batch.logistics_partner_id partner_id,
            calc.confirmed_at, calc.customs_record_id, tax.duty, tax.vat, tax.duty + tax.vat obligation,
            voucher.id voucher_id, voucher.voucher_code, voucher.created_at issued_at,
            tax.goods_snapshot->>'$.customer_id' customer_id, tax.goods_snapshot->>'$.order_id' order_id,
            tax.goods_snapshot->>'$.product_id' product_id, tax.goods_snapshot->>'$.package_id' package_id,
            CASE WHEN voucher.id IS NOT NULL AND voucher.financial_version IS NULL AND voucher.paid_amount > 0 THEN 1 ELSE 0 END allocation_unknown")
            ->selectSub($allocations, 'net_allocations');
        return DB::query()->fromSub($rows, 'line')->selectRaw('line.*,
            LEAST(obligation, GREATEST(0, net_allocations)) collected,
            CASE WHEN voucher_id IS NOT NULL THEN obligation ELSE 0 END billed,
            CASE WHEN voucher_id IS NULL THEN obligation ELSE 0 END unbilled,
            CASE WHEN voucher_id IS NOT NULL AND allocation_unknown = 0 THEN obligation - LEAST(obligation, GREATEST(0, net_allocations)) ELSE 0 END billed_open,
            CASE WHEN allocation_unknown = 1 THEN obligation ELSE 0 END unallocated');
    }

    private const METRICS = 'COALESCE(SUM(duty),0) duty, COALESCE(SUM(vat),0) vat, COALESCE(SUM(obligation),0) obligation,
        COALESCE(SUM(collected),0) collected, COALESCE(SUM(billed),0) billed, COALESCE(SUM(unbilled),0) unbilled,
        COALESCE(SUM(billed_open),0) billed_open, COALESCE(SUM(unallocated),0) unallocated,
        COALESCE(SUM(unbilled + billed_open),0) receivable, COUNT(*) line_count, COALESCE(SUM(obligation = 0),0) zero_lines';

    public function report(array $input): array
    {
        $scope = new FinancialReportScope($input);
        $balances = DB::query()->fromSub($this->cohort($scope), 'tax');
        $totals = (array) (clone $balances)->selectRaw(self::METRICS)->first();
        $grouped = (clone $balances)->groupBy('batch_id', 'batch_code', 'partner_id', 'confirmed_at', 'customs_record_id')
            ->selectRaw('batch_id, batch_code, partner_id, confirmed_at, customs_record_id, '.self::METRICS);
        $pending = $this->pending($scope);
        $rows = DB::query()->fromSub($grouped, 'amounts')
            ->leftJoin('logistics_partners as p', 'p.id', '=', 'amounts.partner_id')
            ->select('amounts.*', 'p.name as partner')->orderByDesc('confirmed_at')->orderByDesc('batch_id');
        $pageSize = (int) ($input['perPage'] ?? 20);
        $page = $rows->paginate($pageSize, ['*'], 'page', (int) ($input['page'] ?? 1));
        $settlementScope = $this->partnerEntries($input);
        $partner = (array) (clone $settlementScope)->selectRaw("
            COALESCE(SUM(CASE WHEN entry.kind='advance' THEN entry.amount_vnd ELSE 0 END),0) advanced,
            COALESCE(SUM(CASE WHEN entry.kind='settlement' THEN entry.amount_vnd ELSE 0 END),0) settled")->first();
        $partner['payable'] = (int) $partner['advanced'] - (int) $partner['settled'];

        return ['totals' => $totals, 'partner' => $partner, 'activity' => $this->activity($scope),
            'pending' => ['count' => (clone $pending)->count(), 'rows' => $pending->orderByDesc('batch.departed_at')->limit(20)
                ->get(['batch.id', 'batch.batch_code', 'batch.departed_at', 'calc.status'])],
            'batches' => ['rows' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()]];
    }

    public function details(array $input, int $batch): array
    {
        $scope = new FinancialReportScope(array_replace($input, ['batchId' => $batch]));
        $page = DB::query()->fromSub($this->cohort($scope), 'tax')
            ->leftJoin('orders as sale', 'sale.id', '=', 'tax.order_id')->leftJoin('customers as c', 'c.id', '=', 'tax.customer_id')
            ->leftJoin('order_items as product', 'product.id', '=', 'tax.product_id')
            ->leftJoin('cn_packages as parcel', 'parcel.id', '=', 'tax.package_id')
            ->select('tax.*', 'sale.order_code', 'c.name as customer', 'product.product_name', 'parcel.tracking_number')
            ->orderBy('tax.id')->paginate((int) ($input['perPage'] ?? 20), ['*'], 'page', (int) ($input['page'] ?? 1));

        return ['rows' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()];
    }

    public function collectionEntries(): Builder
    {
        return DB::table('payment_allocations as entry')
            ->leftJoin('payment_transactions as receipt', 'receipt.id', '=', 'entry.payment_transaction_id')
            ->whereIn('entry.component_type', ['import_duty', 'import_vat'])
            ->where(fn ($q) => $q->whereNull('receipt.id')->orWhere(fn ($r) => $r->where('receipt.status', 'confirmed')
                ->whereRaw('NOT COALESCE('.FinancialReportScope::qaSql('receipt').', 0)')));
    }

    public const COLLECTED_AT = "CASE WHEN entry.allocation_type='receipt' THEN COALESCE(receipt.received_at,entry.created_at) ELSE entry.created_at END";

    public function management(FinancialReportScope $scope): array
    {
        if (! Schema::hasTable('partner_customs_tax_entries')) {
            return ['taxBilled' => null, 'taxRecovered' => null, 'partnerTaxSettled' => null];
        }
        $billed = $this->withVoucher($this->source($scope->input))->whereIn('voucher.id', $scope->vouchers()->select('v.id'));
        $authorized = $this->withVoucher($this->source($scope->input))->whereIn('voucher.id', $scope->vouchers(false)->select('v.id'))
            ->select('voucher.id', 'voucher.duty_item_id', 'voucher.vat_item_id');
        $paid = $this->collectionEntries()->joinSub($authorized, 'tax', fn ($join) => $join->on('tax.id', '=', 'entry.payment_voucher_id')
            ->whereRaw('entry.payment_voucher_item_id IN (tax.duty_item_id, tax.vat_item_id)'))
            ->whereRaw(self::COLLECTED_AT.' >= ?', [$scope->from])->whereRaw(self::COLLECTED_AT.' < ?', [$scope->until]);
        if (! empty($scope->input['paymentMethod'])) $paid->where('receipt.payment_method', $scope->input['paymentMethod']);
        $unsupported = array_filter(Arr::only($scope->input, ['customerId', 'customerGroup', 'orderKind', 'warehouseId',
            'cnWarehouseId', 'routeId', 'serviceCode', 'paymentMethod', 'paymentStatus', 'costStatus', 'vasServiceCode']));
        $partner = $this->partnerEntries($scope->input)->where('entry.kind', 'settlement');
        if (empty($scope->input['includeDemo'])) $partner->whereNotExists(fn ($q) => $q->selectRaw('1')->from('logistics_partners as partner')
            ->whereColumn('partner.id', 'entry.partner_id')->where('partner.is_demo', true));
        return ['taxBilled' => (int) $billed->selectRaw('COALESCE(SUM(tax.duty+tax.vat),0) amount')->first()->amount,
            'taxRecovered' => (int) $paid->sum('entry.amount_vnd'),
            'partnerTaxSettled' => $unsupported ? null : (int) $scope->dates($partner, 'entry.occurred_at')->sum('entry.amount_vnd')];
    }

    private function activity(FinancialReportScope $scope): array
    {
        $issued = $scope->dates($this->withVoucher($this->source($scope->input)), 'voucher.created_at');
        // Signed entries keep refunds and reversals on their own posting dates.
        $source = $this->withVoucher($this->source($scope->input))->select('voucher.id', 'voucher.duty_item_id', 'voucher.vat_item_id');
        $paid = $this->collectionEntries()->joinSub($source, 'tax', fn ($join) => $join->on('tax.id', '=', 'entry.payment_voucher_id')
            ->whereRaw('entry.payment_voucher_item_id IN (tax.duty_item_id, tax.vat_item_id)'))
            ->whereRaw(self::COLLECTED_AT.' >= ?', [$scope->from])->whereRaw(self::COLLECTED_AT.' < ?', [$scope->until]);
        $settled = $this->partnerEntries($scope->input)->where('entry.kind', 'settlement');
        return ['issued' => (int) $issued->selectRaw('COALESCE(SUM(tax.duty + tax.vat),0) amount')->first()->amount,
            'collected' => (int) $paid->sum('entry.amount_vnd'), 'partner_settled' => (int) $scope->dates($settled, 'entry.occurred_at')->sum('entry.amount_vnd')];
    }

    private function partnerEntries(array $filters): Builder
    {
        $query = DB::table('partner_customs_tax_entries as entry')->join('cn_batches as batch', 'batch.id', '=', 'entry.cn_batch_id');
        // A partner balance is a whole-batch obligation and has no customer/order breakdown.
        $this->batchFilters($query, Arr::only($filters, ['batchId']));
        if (! empty($filters['partnerId'])) $query->where('entry.partner_id', $filters['partnerId']);
        if (array_filter(Arr::only($filters, ['customerId', 'orderId', 'orderKind']))) $query->whereRaw('1=0');
        return $query;
    }

    private function pending(FinancialReportScope $scope): Builder
    {
        $filters = $scope->input;
        $query = DB::table('cn_batches as batch')->leftJoin('batch_customs_tax_calculations as calc', 'calc.cn_batch_id', '=', 'batch.id')
            ->where('batch.tax_confirmation_required', true)->where('batch.status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereNull('calc.id')->orWhere('calc.status', '!=', 'confirmed'));
        $this->batchFilters($query, $filters);
        if (array_filter(Arr::only($filters, ['customerId', 'orderId', 'orderKind']))) {
            $query->whereExists(function ($q) use ($filters) {
                $q->selectRaw('1')->from('cn_batch_packages as link')->join('cn_packages as parcel', 'parcel.id', '=', 'link.cn_package_id')
                    ->leftJoin('cn_package_items as item', 'item.cn_package_id', '=', 'parcel.id')
                    ->leftJoin('order_items as product', 'product.id', '=', 'item.order_item_id')
                    ->join('orders as sale', 'sale.id', '=', DB::raw('COALESCE(product.order_id,parcel.order_id)'))
                    ->whereColumn('link.cn_batch_id', 'batch.id');
                if (! empty($filters['customerId'])) $q->where('sale.customer_id', $filters['customerId']);
                if (! empty($filters['orderId'])) $q->where('sale.id', $filters['orderId']);
                if (! empty($filters['orderKind'])) $q->whereRaw("COALESCE(sale.service_order_kind,'purchase') = ?", [$filters['orderKind']]);
            });
        }
        return $scope->dates($query, 'batch.departed_at');
    }
}
