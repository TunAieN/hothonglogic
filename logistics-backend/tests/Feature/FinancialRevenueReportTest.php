<?php

namespace Tests\Feature;

use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentVoucherPackage;
use App\Models\Role;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Reports\CashCollectionReporting;
use App\Services\Reports\FinancialReconciliationReporting;
use App\Services\Reports\FinancialReportScope;
use App\Services\Reports\FinancialReportService;
use App\Services\Reports\FreightContributionReporting;
use App\Services\Reports\ReceivablesReporting;
use App\Services\Reports\RevenueReportService;
use App\Services\Reports\SalesReporting;
use Database\Seeders\CrossBorderFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancialRevenueReportTest extends TestCase
{
    use DatabaseTransactions;

    private int $customer;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $this->customer = Customer::create(['code' => 'REPORT-'.uniqid(), 'name' => 'Anonymous reporting fixture', 'phone' => '0900000000'])->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scope(array $input = []): FinancialReportScope
    {
        return new FinancialReportScope(array_replace(['dateFrom' => '2026-11-01', 'dateTo' => '2026-11-30', 'groupBy' => 'DAY',
            'customerId' => (string) $this->customer, 'includeDemo' => true, 'detailPageSize' => 200], $input));
    }

    private function voucher(array $overrides = []): int
    {
        return DB::table('payment_vouchers')->insertGetId(array_replace(['voucher_code' => 'REPORT-'.uniqid(),
            'customer_id' => $this->customer, 'voucher_type' => 'shipping', 'status' => 'waiting_payment', 'total_amount' => 1000, 'paid_amount' => 0,
            'created_at' => '2026-11-15 06:00:00', 'updated_at' => '2026-11-15 06:00:00'], $overrides));
    }

    private function item(int $voucher, string $type, int $amount, array $extra = []): int
    {
        return DB::table('payment_voucher_items')->insertGetId(array_replace(['payment_voucher_id' => $voucher, 'item_type' => $type,
            'description' => 'Anonymous reporting line', 'quantity' => 1, 'unit_price' => $amount, 'amount' => $amount, 'created_at' => '2026-11-15 06:00:00'], $extra));
    }

    private function payment(int $voucher, int $amount, array $extra = []): int
    {
        return DB::table('payment_transactions')->insertGetId(array_replace(['payment_voucher_id' => $voucher, 'transaction_code' => 'REPORT-TX-'.uniqid(),
            'amount' => $amount, 'status' => 'confirmed', 'payment_method' => 'bank_transfer', 'received_at' => '2026-11-20 06:00:00', 'created_at' => '2026-11-20 06:00:00'], $extra));
    }

    public function test_shipping_deposit_is_cash_advance_and_vas_is_service_revenue(): void
    {
        $advance = $this->voucher(['voucher_type' => 'shipping_deposit', 'total_amount' => 700]);
        $this->item($advance, 'shipping_deposit', 700);
        $this->payment($advance, 700);
        $final = $this->voucher(['total_amount' => 300]);
        $this->item($final, 'vas_fee', 300);
        $scope = $this->scope();
        $sales = app(SalesReporting::class)->totals($scope);
        $this->assertSame(300, $sales['sales']);
        $this->assertSame(300, $sales['services']);
        $cash = app(CashCollectionReporting::class)->totals($scope);
        $this->assertSame(700, $cash['deposit_received']);
        $this->assertSame(0, $cash['voucher_payment']);
        $vas = app(\App\Services\Reports\ValueAddedReporting::class)->totals($scope);
        $this->assertSame(300, $vas['vasRevenue']);
        $this->assertNull($vas['vasConfirmedCost']);
        $this->assertNull($vas['vasContribution']);
    }

    private function package(int $voucher, ?int $order = null, ?CnBatch $batch = null, ?string $service = null): array
    {
        $this->sequence++;
        $suffix = uniqid();
        $cn = DB::table('cn_warehouses')->where('code', 'QC')->value('id') ?: DB::table('cn_warehouses')->insertGetId(['code' => 'QC', 'name' => 'Anonymous CN', 'status' => 'active']);
        $vn = DB::table('vn_warehouses')->where('code', 'VN')->value('id') ?: DB::table('vn_warehouses')->insertGetId(['code' => 'VN', 'name' => 'Anonymous VN', 'status' => 'active']);
        $order ??= Order::create(['order_code' => 'REPORT-O-'.$suffix, 'customer_id' => $this->customer])->id;
        $batch ??= CnBatch::create(['batch_code' => 'REPORT-B-'.$suffix, 'warehouse_id' => $cn, 'destination_warehouse_id' => $vn, 'shipping_type' => 'normal', 'status' => 'arrived_vn']);
        $china = CnPackage::create(['warehouse_id' => $cn, 'order_id' => $order, 'tracking_number' => 'REPORT-CN-'.$suffix, 'weight' => 10, 'status' => 'matched']);
        DB::table('cn_batch_packages')->insert(['cn_batch_id' => $batch->id, 'cn_package_id' => $china->id]);
        $receipt = VnBatchReceipt::firstOrCreate(['cn_batch_id' => $batch->id], ['vn_warehouse_id' => $vn, 'batch_code' => 'REPORT-R-'.$suffix, 'status' => 'confirmed']);
        $vnPackage = VnPackage::create(['vn_batch_receipt_id' => $receipt->id, 'cn_batch_id' => $batch->id, 'cn_package_id' => $china->id, 'tracking_number_snapshot' => $china->tracking_number, 'actual_weight' => 10]);
        $row = PaymentVoucherPackage::create(['payment_voucher_id' => $voucher, 'vn_package_id' => $vnPackage->id, 'order_id' => $order,
            'chargeable_weight' => 10, 'unit_price' => 100, 'shipping_fee' => 1000, 'service_code_snapshot' => $service, 'service_name_snapshot' => $service ? 'Fixture '.$service : null]);
        $this->item($voucher, 'weight_fee', 1000, ['reference_type' => 'PaymentVoucherPackage', 'reference_id' => $row->id]);

        return compact('row', 'batch', 'china', 'vnPackage', 'order');
    }

    public static function paymentStates(): array
    {
        return [['waiting_payment', 0, 1000], ['partial_paid', 400, 600], ['paid', 1000, 0]];
    }

    /** @dataProvider paymentStates */
    public function test_uninvoiced_vouchers_have_correct_current_receivable(string $status, int $paid, int $remaining): void
    {
        $v = $this->voucher(['status' => $status, 'paid_amount' => $paid]);
        $this->item($v, 'weight_fee', 1000);
        $sales = app(SalesReporting::class)->totals($this->scope());
        $this->assertSame(1000, $sales['payable']);
        $this->assertSame($remaining, app(ReceivablesReporting::class)->totals($this->scope())['remaining']);
        $this->assertSame(1, $sales['vouchers']);
    }

    public function test_deposit_and_applied_credit_are_not_new_service_revenue(): void
    {
        $deposit = $this->voucher(['voucher_type' => 'deposit', 'status' => 'paid', 'total_amount' => 300, 'paid_amount' => 300]);
        $this->item($deposit, 'deposit', 300);
        $this->payment($deposit, 300);
        $shipping = $this->voucher(['total_amount' => 600]);
        $this->item($shipping, 'weight_fee', 1000);
        $this->item($shipping, 'deposit_applied', -300);
        $this->item($shipping, 'customer_credit', -100);
        $totals = app(SalesReporting::class)->totals($this->scope());
        $this->assertSame(1000, $totals['services']);
        $this->assertSame(-400, $totals['adjustments']);
        $this->assertSame(900, $totals['payable']);
        $this->assertSame(300, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
    }

    public function test_sepay_intent_webhook_and_transaction_count_once(): void
    {
        $v = $this->voucher();
        $t = $this->payment($v, 1000, ['provider' => 'sepay', 'provider_transaction_id' => 'REPORT-PROVIDER-'.uniqid()]);
        $intent = DB::table('customer_payment_intents')->insertGetId(['customer_id' => $this->customer, 'payment_voucher_id' => $v, 'payment_transaction_id' => $t,
            'type' => 'voucher_payment', 'provider' => 'sepay', 'reference' => 'REPORT-I-'.uniqid(), 'amount_vnd' => 1000, 'idempotency_key' => uniqid(),
            'status' => 'completed', 'expires_at' => '2026-11-21', 'completed_at' => '2026-11-20']);
        DB::table('sepay_webhook_events')->insert(['provider_transaction_id' => 'REPORT-E-'.uniqid(), 'payment_intent_id' => $intent, 'payload_hash' => str_repeat('a', 64),
            'amount_vnd' => 1000, 'status' => 'processed', 'occurred_at' => '2026-11-20 06:00:00', 'payload' => '{}']);
        $this->assertSame(1000, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
    }

    public function test_wallet_topup_then_wallet_use_does_not_repeat_bank_cash(): void
    {
        $ledger = DB::table('customer_balance_ledgers')->insertGetId(['customer_id' => $this->customer, 'type' => 'deposit', 'amount' => 1000, 'balance_after' => 1000, 'description' => 'Anonymous topup']);
        $i = DB::table('customer_payment_intents')->insertGetId(['customer_id' => $this->customer, 'ledger_id' => $ledger, 'type' => 'wallet_topup', 'provider' => 'sepay',
            'reference' => 'REPORT-I-'.uniqid(), 'amount_vnd' => 1000, 'idempotency_key' => uniqid(), 'status' => 'completed', 'expires_at' => '2026-11-21']);
        for ($n = 0; $n < 2; $n++) {
            DB::table('sepay_webhook_events')->insert(['provider_transaction_id' => 'REPORT-E-'.uniqid(), 'payment_intent_id' => $i, 'payload_hash' => str_repeat('b', 64),
                'amount_vnd' => 1000, 'status' => 'processed', 'occurred_at' => '2026-11-20 06:00:00', 'payload' => '{}']);
        }
        $v = $this->voucher(['status' => 'paid', 'paid_amount' => 1000]);
        $this->payment($v, 1000, ['payment_method' => 'customer_balance']);
        $totals = app(CashCollectionReporting::class)->totals($this->scope());
        $this->assertSame(1000, $totals['cash']);
        $this->assertSame(1000, $totals['wallet_used']);
        $this->assertSame(0, app(CashCollectionReporting::class)->totals($this->scope(['warehouseId' => '0']))['wallet_topup']);
    }

    public function test_cod_approval_and_staging_do_not_become_bank_receipts(): void
    {
        $v = $this->voucher();
        $this->authorization($v, 'cod');
        $this->assertSame(1000, app(ReceivablesReporting::class)->totals($this->scope())['cod']);
        $this->assertSame(0, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
        $this->payment($v, 1000, ['payment_method' => 'ghn_cod_qa', 'provider' => 'ghn_cod_qa', 'verification_details' => '{"qa_only":true}']);
        $this->assertSame(0, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
        $this->assertSame(1000, app(CashCollectionReporting::class)->totals($this->scope())['qa_cod']);
    }

    public function test_cod_paid_only_by_confirmed_receipt_and_closed_balance(): void
    {
        $v = $this->voucher(['status' => 'paid', 'paid_amount' => 1000]);
        $this->authorization($v, 'cod', ['delivered_at' => '2026-11-20']);
        $this->payment($v, 1000, ['payment_method' => 'cash']);
        $this->assertSame(1000, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
        $this->assertSame(0, app(ReceivablesReporting::class)->totals($this->scope())['cod']);
    }

    private function authorization(int $voucher, string $method, array $extra = []): void
    {
        DB::table('payment_collection_authorizations')->insert(array_replace(['payment_voucher_id' => $voucher, 'customer_id' => $this->customer, 'method' => $method,
            'status' => 'approved', 'requested_vnd' => 1000, 'approved_vnd' => 1000, 'approved_at' => '2026-11-15', 'approval_expires_at' => '2026-12-15'], $extra));
    }

    public static function dueStates(): array
    {
        return [[null, 'postpaid_unknown_due', 0], ['2026-12-05', 'postpaid_not_due', 0], ['2026-12-01', 'postpaid_overdue', 1000]];
    }

    /** @dataProvider dueStates */
    public function test_postpaid_due_dates_are_never_invented(?string $due, string $category, int $overdue): void
    {
        $v = $this->voucher();
        $this->authorization($v, 'postpaid', ['due_at' => $due]);
        $rows = app(ReceivablesReporting::class)->rows($this->scope());
        $this->assertSame($category, $rows['rows'][0]['category']);
        $this->assertSame($overdue, app(ReceivablesReporting::class)->totals($this->scope())['overdue']);
    }

    public function test_expired_and_returned_authorizations_are_not_approved_credit(): void
    {
        $v = $this->voucher();
        $this->authorization($v, 'postpaid', ['due_at' => '2026-11-01', 'approval_expires_at' => '2026-11-01']);
        $this->assertSame(0, app(ReceivablesReporting::class)->totals($this->scope())['overdue']);
        DB::table('payment_collection_authorizations')->where('payment_voucher_id', $v)->update(['handed_over_at' => '2026-11-05']);
        $this->assertSame(1000, app(ReceivablesReporting::class)->totals($this->scope())['overdue']);
        DB::table('payment_collection_authorizations')->where('payment_voucher_id', $v)->update(['returned_at' => '2026-11-06']);
        $this->assertSame(0, app(ReceivablesReporting::class)->totals($this->scope())['overdue']);
    }

    public function test_one_order_many_packages_and_voucher_many_orders_do_not_multiply_money(): void
    {
        $v = $this->voucher(['total_amount' => 3000]);
        $a = $this->package($v);
        $this->package($v, $a['order']);
        $this->package($v);
        $r = app(SalesReporting::class)->totals($this->scope());
        $this->assertSame(2, $r['orders']);
        $this->assertSame(3, $r['packages']);
        $this->assertSame(1, $r['vouchers']);
        $this->assertSame(3000, $r['payable']);
    }

    public function test_invoice_package_and_header_lines_do_not_add_fake_orders_and_mismatch_is_visible(): void
    {
        $v = $this->voucher(['status' => 'paid', 'paid_amount' => 1000]);
        $p = $this->package($v);
        $invoice = DB::table('invoices')->insertGetId(['invoice_code' => 'REPORT-HD-'.uniqid(), 'payment_voucher_id' => $v, 'customer_id' => $this->customer,
            'status' => 'issued', 'total_amount' => 1000, 'paid_amount' => 1000, 'issued_at' => '2026-11-20']);
        DB::table('invoice_items')->insert([
            ['invoice_id' => $invoice, 'payment_voucher_package_id' => $p['row']->id, 'item_type' => 'weight_fee', 'description' => 'Anonymous freight', 'amount' => 1000],
            ['invoice_id' => $invoice, 'payment_voucher_package_id' => null, 'item_type' => 'surcharge', 'description' => 'Anonymous header line', 'amount' => 20],
        ]);
        $this->assertSame(1, app(SalesReporting::class)->totals($this->scope())['orders']);
        $quality = app(FinancialReconciliationReporting::class)->rows($this->scope());
        $row = collect($quality['rows'])->firstWhere('category', 'invoice_mismatch');
        $this->assertSame(20, FinancialReportScope::money($row['difference']));
        $trace = app(FinancialReconciliationReporting::class)->trace($this->scope(), $v);
        $this->assertCount(1, array_filter($trace['documents']['rows'], fn ($r) => $r['category'] === 'invoice'));
        $legacy = app(RevenueReportService::class)->drilldown($this->scope()->input, '2026-11-20');
        $this->assertCount(1, $legacy);
        $this->assertSame(1000, $legacy[0]['revenue']);
    }

    private function costFixture(string $status = 'confirmed', string $currency = 'VND'): array
    {
        DB::table('cn_warehouses')->updateOrInsert(['code' => 'QC'], ['name' => 'Quang Chau', 'address' => 'Guangzhou', 'status' => 'active']);
        DB::table('vn_warehouses')->updateOrInsert(['code' => 'VN'], ['name' => 'Ha Noi', 'address' => 'Ha Noi', 'status' => 'active']);
        $this->seed(CrossBorderFoundationSeeder::class);
        $v = $this->voucher(['total_amount' => 2000]);
        $p = $this->package($v, null, null, 'normal');
        $second = $this->package($v, null, $p['batch'], 'normal');
        $card = DB::table('partner_rate_cards')->where('code', 'VT-DEMO-QC-HN-NORMAL')->first();
        $offering = DB::table('partner_service_offerings')->where('id', $card->partner_service_offering_id)->first();
        DB::table('cn_batches')->where('id', $p['batch']->id)->update(['logistics_partner_id' => $card->partner_id, 'cross_border_route_id' => $offering->route_id, 'cross_border_service_id' => $offering->service_id]);
        $cost = DB::table('partner_batch_costs')->insertGetId(['cn_batch_id' => $p['batch']->id, 'partner_id' => $card->partner_id, 'rate_card_id' => $card->id,
            'currency' => $currency, 'chargeable_weight' => 20, 'estimated_total' => 1200, 'confirmed_total' => $status === 'confirmed' ? 1400 : null, 'status' => $status]);
        if ($status === 'confirmed') {
            foreach ([$p, $second] as $package) {
                DB::table('partner_batch_cost_allocations')->insert(['partner_batch_cost_id' => $cost, 'cn_package_id' => $package['china']->id, 'allocated_weight' => 10, 'allocated_amount' => 700]);
            }
        }

        return compact('v', 'p', 'second', 'cost');
    }

    public function test_estimated_cost_is_not_confirmed_contribution(): void
    {
        $this->costFixture('estimated');
        $r = app(FreightContributionReporting::class)->totals($this->scope());
        $this->assertNull($r['confirmedCost']);
        $this->assertNull($r['contribution']);
        $this->assertEquals(0, $r['coverage']);
    }

    public function test_confirmed_allocations_are_summed_once_not_batch_total_per_package(): void
    {
        $this->costFixture();
        $r = app(FreightContributionReporting::class)->totals($this->scope());
        $this->assertSame(1400, $r['confirmedCost']);
        $this->assertSame(600, $r['contribution']);
        $this->assertEquals(100, $r['coverage']);
    }

    public function test_cny_without_snapshot_is_unknown_instead_of_using_current_rate(): void
    {
        $this->costFixture('confirmed', 'CNY');
        $r = app(FreightContributionReporting::class)->totals($this->scope());
        $this->assertNull($r['confirmedCost']);
        $this->assertNull($r['contribution']);
    }

    public function test_demo_flags_follow_relationships_and_legacy_is_unclassified(): void
    {
        $this->costFixture();
        $legacy = $this->voucher();
        $this->package($legacy);
        $r = app(SalesReporting::class)->totals($this->scope(['includeDemo' => false]));
        $this->assertSame(1, $r['vouchers']);
        $groups = app(SalesReporting::class)->groups($this->scope(['includeDemo' => false]));
        $this->assertSame('Chưa phân loại', collect($groups)->firstWhere('dimension', 'service')['label']);
    }

    public function test_null_warehouse_remains_in_totals_and_can_be_filtered(): void
    {
        $v = $this->voucher();
        $this->item($v, 'weight_fee', 1000);
        $groups = app(SalesReporting::class)->groups($this->scope());
        $warehouse = collect($groups)->firstWhere('dimension', 'warehouse');
        $this->assertSame('Chưa xác định', $warehouse['label']);
        $this->assertSame(1000, $warehouse['amount']);
        $this->assertSame(1000, app(SalesReporting::class)->totals($this->scope(['warehouseId' => '0']))['payable']);
    }

    public function test_cancelled_voucher_and_invoice_do_not_become_sales_but_confirmed_cash_is_preserved(): void
    {
        $v = $this->voucher(['status' => 'cancelled']);
        $this->item($v, 'weight_fee', 1000);
        $this->payment($v, 1000);
        $this->assertSame(0, app(SalesReporting::class)->totals($this->scope())['payable']);
        $this->assertSame(0, app(ReceivablesReporting::class)->totals($this->scope())['remaining']);
        $this->assertSame(1000, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
    }

    public function test_business_timezone_boundaries_receipt_cohort_and_previous_period(): void
    {
        $v = $this->voucher(['created_at' => '2026-10-01']);
        $this->payment($v, 100, ['received_at' => '2026-10-31 16:59:59']);
        $this->payment($v, 200, ['received_at' => '2026-10-31 17:00:00']);
        $this->payment($v, 300, ['received_at' => '2026-11-30 16:59:59']);
        $this->payment($v, 400, ['received_at' => '2026-11-30 17:00:00']);
        $this->assertSame(500, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
        $this->assertSame(0, app(SalesReporting::class)->totals($this->scope())['vouchers']);
        $prev = $this->scope()->previous();
        $this->assertSame('2026-10-02', $prev->from->copy()->setTimezone('+07:00')->toDateString());
        $this->assertSame('2026-11-01', $prev->until->copy()->setTimezone('+07:00')->toDateString());
    }

    public function test_pagination_returns_more_than_100_records_without_export_truncation(): void
    {
        for ($i = 0; $i < 205; $i++) {
            $this->voucher();
        }
        $first = app(SalesReporting::class)->rows($this->scope(['detailPageSize' => 200]));
        $second = app(SalesReporting::class)->rows($this->scope(['detailPageSize' => 200, 'detailPage' => 2]));
        $this->assertCount(200, $first['rows']);
        $this->assertCount(5, $second['rows']);
        $this->assertSame(205, $first['pagination']['total']);
        $ids = array_column([...$first['rows'], ...$second['rows']], 'id');
        $this->assertCount(205, array_unique($ids));
    }

    public function test_report_queries_have_no_side_effect_and_paid_deposit_missing_invoice_is_visible(): void
    {
        $v = $this->voucher(['voucher_type' => 'deposit', 'status' => 'paid', 'total_amount' => 300, 'paid_amount' => 300]);
        $this->item($v, 'deposit', 300);
        $this->payment($v, 300);
        $before = DB::table('payment_vouchers')->where('id', $v)->first();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $r = app(FinancialReportService::class)->report($this->scope()->input);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE)\b/i', $query['query']);
        }
        $this->assertSame($before->updated_at, DB::table('payment_vouchers')->where('id', $v)->value('updated_at'));
        $this->assertTrue(collect($r['quality']['rows'])->contains('category', 'missing_invoice'));
    }

    public function test_missing_components_are_unknown_and_voided_invoice_is_not_a_valid_invoice(): void
    {
        $v = $this->voucher(['status' => 'paid', 'paid_amount' => 1000]);
        DB::table('invoices')->insert(['invoice_code' => 'REPORT-VOID-'.uniqid(), 'payment_voucher_id' => $v, 'customer_id' => $this->customer,
            'status' => 'cancelled', 'total_amount' => 1000, 'paid_amount' => 1000, 'issued_at' => '2026-11-20']);
        $totals = app(SalesReporting::class)->totals($this->scope());
        $this->assertNull($totals['sales']);
        $this->assertNull($totals['services']);
        $this->assertSame(1000, $totals['payable']);
        $rows = app(FinancialReconciliationReporting::class)->rows($this->scope());
        $this->assertTrue(collect($rows['rows'])->contains('category', 'missing_invoice'));
        $this->assertFalse(collect($rows['rows'])->contains('category', 'invoice_mismatch'));
    }

    public function test_period_groups_fill_empty_months_without_january_overflow(): void
    {
        $s = $this->scope(['dateFrom' => '2026-01-31', 'dateTo' => '2026-03-01', 'groupBy' => 'MONTH']);
        $this->assertSame(['2026-01', '2026-02', '2026-03'], $s->periodKeys());
        $carbonInput = $this->scope(['dateFrom' => Carbon::parse('2026-11-01 00:00:00', 'UTC'), 'dateTo' => Carbon::parse('2026-11-30 23:59:59', 'UTC')]);
        $this->assertSame('2026-11-30 17:00:00', $carbonInput->until->format('Y-m-d H:i:s'));
    }

    public function test_graphql_contract_serializes_nullable_metrics_and_requires_permission(): void
    {
        $query = 'query($input: RevenueReportInput!) { revenueFinancialReport(input:$input) { version metrics { key value } sales { pagination { total } } } }';
        $variables = ['input' => array_replace($this->scope()->input, ['dateFrom' => '2026-11-01 00:00:00', 'dateTo' => '2026-11-30 23:59:59'])];
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonStructure(['errors']);
        $role = Role::create(['name' => 'Report reader '.uniqid(), 'permissions' => ['revenue_report.read']]);
        $user = User::create(['name' => 'Anonymous report reader', 'email' => uniqid().'@example.test', 'password' => 'password', 'role_id' => $role->id, 'status' => 'active']);
        $this->actingAs($user, 'api');
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonPath('data.revenueFinancialReport.version', 2)->assertJsonMissingPath('errors');
    }

    public function test_detail_search_and_type_do_not_change_dashboard_money(): void
    {
        $v = $this->voucher(['voucher_type' => 'deposit']);
        $this->item($v, 'deposit', 1000);
        $other = $this->voucher(['total_amount' => 2000]);
        $this->item($other, 'weight_fee', 2000);
        $code = DB::table('payment_vouchers')->where('id', $v)->value('voucher_code');
        $scope = $this->scope(['detailSearch' => $code]);
        $rows = app(SalesReporting::class)->rows($scope);
        $this->assertSame(1, $rows['pagination']['total']);
        $this->assertSame('deposit', $rows['rows'][0]['voucherType']);
        $this->assertSame(3000, app(SalesReporting::class)->totals($scope)['payable']);
    }

    public function test_drawer_totals_and_signed_component_groups_use_all_lines(): void
    {
        $v = $this->voucher(['total_amount' => 700, 'paid_amount' => 200, 'status' => 'partial_paid']);
        $this->item($v, 'weight_fee', 1000);
        $this->item($v, 'deposit_applied', -300);
        $this->payment($v, 200);
        $trace = app(FinancialReconciliationReporting::class)->trace($this->scope(['detailPageSize' => 1]), $v);
        $this->assertSame(1000, FinancialReportScope::money($trace['voucher']['positiveAmount']));
        $this->assertSame(-300, FinancialReportScope::money($trace['voucher']['adjustments']));
        $this->assertSame(700, FinancialReportScope::money($trace['voucher']['amount']));
        $this->assertSame(500, FinancialReportScope::money($trace['voucher']['remaining']));
        $this->assertCount(2, $trace['components']);
        $this->assertCount(1, $trace['items']['rows']);
        $this->assertSame('transaction:', substr($trace['documents']['rows'][0]['id'], 0, 12));
        $this->assertSame(1, $trace['payments']['pagination']['total']);
        $this->assertSame(1, $trace['related']['pagination']['total']);
    }

    public function test_cash_receipt_can_open_its_source_voucher_created_outside_the_period(): void
    {
        $v = $this->voucher(['created_at' => '2026-10-15 06:00:00']);
        $this->item($v, 'weight_fee', 1000);
        $this->payment($v, 200);
        $this->assertSame(200, app(CashCollectionReporting::class)->totals($this->scope())['cash']);
        $trace = app(FinancialReconciliationReporting::class)->trace($this->scope(), $v);
        $this->assertSame((string) $v, (string) $trace['voucher']['id']);
    }
}
