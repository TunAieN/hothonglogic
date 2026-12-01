<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerBalanceLedger;
use App\Models\GhnStagingDispatch;
use App\Models\Order;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\User;
use App\Models\VipTier;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\PaymentCollectionService;
use App\Services\Payments\VipCodPolicy;
use App\Services\Shipping\GhnClient;
use App\Services\Shipping\GhnCodQaReconciliation;
use App\Services\Shipping\GhnStagingDispatchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class GhnCodQaReconciliationTest extends TestCase
{
    use DatabaseTransactions;

    public static function vietnamMidnight(): array
    {
        return [
            'one second before midnight' => ['2026-11-28 16:59:59', '2026-11-28'],
            'midnight while UTC is still the previous day' => ['2026-11-28 17:00:00', '2026-11-29'],
        ];
    }

    #[DataProvider('vietnamMidnight')]
    public function test_bronze_shortfall_is_paid_by_wallet_exactly_once_before_cod_approval(string $utc, string $expectedLocalDay): void
    {
        $this->assertApprovedMysqlTestConnection();
        if (! Schema::hasColumn('ghn_cod_qa_settlement_lines', 'payment_transaction_id')) {
            $this->markTestSkipped('Migration 065 must be installed on QA.');
        }
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        $this->assertSame($expectedLocalDay, now('Asia/Ho_Chi_Minh')->toDateString());
        Http::preventStrayRequests();
        config([
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_create_order_enabled' => true,
            'payment_collection.cod' => true, 'payment_collection.vip_cod' => true,
            'payment_collection.ghn_cod_qa_reconciliation' => true, 'payment_collection.ghn_cod_qa_post_payments' => true,
            'payment_collection.cod_limit_vnd' => 5_000_000, 'payment_collection.vip_cod_staging_limit_vnd' => 5_000_000,
        ]);
        $suffix = Str::lower(Str::random(8));
        $tier = VipTier::query()->where('code', 'bronze')->firstOrFail();
        $tier->forceFill(['cod_enabled' => true, 'cod_effective_at' => now()->subDay()])->save();
        $customer = Customer::query()->create(['code' => 'COD-'.$suffix, 'name' => 'COD QA', 'phone' => '100000000',
            'status' => 'active', 'vip_tier_id' => $tier->id]);
        $account = CustomerAccount::query()->forceCreate(['customer_id' => $customer->id, 'email' => $suffix.'@example.test',
            'password' => 'fixture-only', 'status' => 'active', 'phone_verified_at' => now()]);
        DB::table('customer_collection_policies')->insert(['customer_id' => $customer->id, 'cod_allowed' => true]);
        $order = Order::query()->create(['customer_id' => $customer->id, 'order_code' => 'COD-'.$suffix,
            'status' => 'deposited', 'total_amount' => 0, 'deposit_amount_vnd' => 1_000_000, 'deposit_paid_amount_vnd' => 1_000_000,
            'deposit_remaining_amount_vnd' => 0]);
        $collection = app(PaymentCollectionService::class);
        $policy = app(VipCodPolicy::class);
        $vouchers = [];
        foreach ([3_000_000, 4_000_000] as $amount) {
            $voucher = PaymentVoucher::query()->create(['customer_id' => $customer->id, 'order_id' => $order->id,
                'voucher_code' => 'COD-'.$suffix.'-'.$amount, 'voucher_type' => 'shipping', 'status' => PaymentVoucher::STATUS_WAITING_PAYMENT,
                'subtotal' => $amount, 'total_amount' => $amount, 'paid_amount' => 0]);
            $request = DB::table('delivery_requests')->insertGetId(['customer_id' => $customer->id, 'payment_voucher_id' => $voucher->id,
                'delivery_method' => 'delivery', 'preferred_carrier' => 'ghn', 'status' => 'awaiting_payment',
                'checkout_selection' => json_encode(['collection_method' => 'cod'], JSON_THROW_ON_ERROR)]);
            DB::table('delivery_addresses')->insert(['delivery_request_id' => $request, 'receiver_name' => 'Fixture QA',
                'receiver_phone' => '0900000000', 'district_code' => '1442', 'ward_code' => '20101']);
            DB::table('vn_packages')->insert(['payment_voucher_id' => $voucher->id, 'received_at' => now(),
                'inspection_status' => 'inspected', 'delivery_status' => 'waiting_payment', 'payment_status' => 'unpaid']);
            $collection->inheritCheckout($voucher, 'cod');
            $vouchers[] = $voucher;
        }
        [$first, $second] = $vouchers;
        $this->assertSame(3_000_000, (int) $first->collectionAuthorization->approved_vnd);
        $this->assertSame('requested', $second->collectionAuthorization->status);
        $this->assertSame(2_000_000, $policy->prepaymentAmount($second));
        $finance = app(CustomerFinanceService::class);
        Auth::setUser($account);
        $this->reject(fn () => $finance->payVoucherFromWallet($customer->id, $second->id, 'qa-'.$suffix, 2_000_000), 422);
        $this->assertSame(0, $second->transactions()->count());
        CustomerBalanceLedger::query()->create(['customer_id' => $customer->id, 'type' => 'credit',
            'amount' => 2_500_000, 'balance_after' => 2_500_000, 'description' => 'QA fixture only']);
        $paid = $finance->payVoucherFromWallet($customer->id, $second->id, 'qa-'.$suffix, 2_000_000);
        $this->assertSame($paid->id, $finance->payVoucherFromWallet($customer->id, $second->id, 'qa-'.$suffix, 2_000_000)->id);
        $this->assertSame(1, $second->transactions()->count());
        $this->assertSame(500_000, $finance->balance($customer->id));
        $role = Role::query()->create(['name' => 'COD reviewer '.$suffix, 'permissions' => ['payment_collection.approve_cod', 'payments.confirm']]);
        $reviewer = $this->actor($role, 'wallet-'.$suffix);
        $operator = $this->actor($role, 'input-'.$suffix);
        Auth::setUser($reviewer);
        $approved = $collection->decide($second->id, 'approve', 'Reviewed confirmed QA wallet payment');
        $this->assertSame(2_000_000, (int) $approved->approved_vnd);
        $this->assertSame(0, $policy->assess($customer->id)['available_vnd']);
        $warehouse = DB::table('vn_warehouses')->insertGetId(['code' => 'COD-'.$suffix, 'name' => 'Kho QA']);
        $dispatch = $this->attachDispatch($second, $approved, $operator, $warehouse, $suffix.'-wallet', 2_000_000);
        DB::table('vn_packages')->where('payment_voucher_id', $second->id)->update(['delivery_status' => 'delivered']);
        $this->reject(fn () => $finance->payVoucherFromWallet($customer->id, $second->id, 'duplicate-'.$suffix), 409);
        $this->settleSingle($dispatch, $operator, $reviewer, $suffix);
        $this->assertSettled($dispatch, 4_000_000);
        $this->assertDatabaseHas('vn_packages', ['payment_voucher_id' => $second->id, 'delivery_status' => 'delivered', 'payment_status' => 'paid']);
        $this->assertSame([2_000_000, 2_000_000], $second->transactions()->orderBy('id')->pluck('amount')->map(fn ($value) => (int) $value)->all());
        $this->assertSame(500_000, $finance->balance($customer->id));
        $this->assertSame(2_000_000, $policy->assess($customer->id)['available_vnd']);
        $this->assertSame(3_000_000, (int) $first->fresh()->remaining_amount);
    }

    public function test_grouped_bank_evidence_and_independent_review_release_exposure_once(): void
    {
        $this->assertApprovedMysqlTestConnection();
        if (! Schema::hasColumn('ghn_cod_qa_settlement_lines', 'payment_transaction_id')) {
            $this->markTestSkipped('Migration 065 must be installed on MySQL QA.');
        }
        Http::preventStrayRequests();
        config([
            'services.ghn.mode' => 'test', 'services.ghn.test_base_url' => GhnClient::STAGING_URL,
            'services.ghn.staging_credentials_confirmed' => true, 'services.ghn.staging_create_order_enabled' => true,
            'services.ghn.token' => 'qa-fixture-only', 'services.ghn.shop_id' => 242498,
            'payment_collection.cod_limit_vnd' => 5_000_000, 'payment_collection.vip_cod_staging_limit_vnd' => 5_000_000,
        ]);
        $service = app(GhnCodQaReconciliation::class);
        $this->assertFalse($service->enabled());
        config(['payment_collection.ghn_cod_qa_reconciliation' => true, 'payment_collection.ghn_cod_qa_post_payments' => true]);
        $this->assertTrue($service->enabled());
        $suffix = Str::lower(Str::random(8));
        $role = Role::query()->create(['name' => 'COD QA '.$suffix, 'permissions' => ['payments.confirm', 'payments.read']]);
        $operator = $this->actor($role, 'input-'.$suffix);
        $reviewer = $this->actor($role, 'review-'.$suffix);
        $tier = VipTier::query()->where('code', 'bronze')->firstOrFail();
        $tier->forceFill(['cod_enabled' => true, 'cod_effective_at' => now()->subDay()])->save();
        $customer = Customer::query()->create(['code' => 'COD-'.$suffix, 'name' => 'COD reconciliation QA',
            'phone' => '100000000', 'status' => 'active', 'vip_tier_id' => $tier->id]);
        CustomerAccount::query()->forceCreate(['customer_id' => $customer->id, 'email' => $suffix.'@example.test',
            'password' => 'fixture-only', 'status' => 'active', 'phone_verified_at' => now()]);
        DB::table('customer_collection_policies')->insert(['customer_id' => $customer->id, 'cod_allowed' => true]);
        $order = Order::query()->create(['customer_id' => $customer->id, 'order_code' => 'COD-'.$suffix, 'status' => 'pending', 'total_amount' => 0]);
        $warehouse = DB::table('vn_warehouses')->insertGetId(['code' => 'COD-'.$suffix, 'name' => 'Kho QA']);
        $reservePolicy = app(VipCodPolicy::class);
        DB::beginTransaction();
        try {
            $single = $this->dispatch($customer, $order, $operator, $warehouse, $suffix.'-solo', 4_000_000);
            $this->assertDatabaseHas('payment_collection_authorizations', ['payment_voucher_id' => $single->payment_voucher_id,
                'status' => 'approved', 'approved_vnd' => 4_000_000]);
            $this->assertSame(1_000_000, $reservePolicy->assess($customer->id)['available_vnd']);
            $this->settleSingle($single, $operator, $reviewer, 'solo-'.$suffix);
            $this->assertSettled($single, 4_000_000);
            $this->assertSame(5_000_000, $reservePolicy->assess($customer->id)['available_vnd']);
        } finally {
            DB::rollBack();
        }
        $first = $this->dispatch($customer, $order, $operator, $warehouse, $suffix.'-a', 2_000_000);
        $second = $this->dispatch($customer, $order, $operator, $warehouse, $suffix.'-b', 2_000_000);
        $carrierStage = 'delivered';
        Http::fake(function (Request $request) use ($first, $second, &$carrierStage) {
            $this->assertStringStartsWith(GhnClient::STAGING_URL.'/', $request->url());
            abort_unless(str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/detail'), 404);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $dispatch = ($query['order_code'] ?? null) === $first->order_code ? $first : $second;
            $this->assertSame($dispatch->order_code, $query['order_code'] ?? null);

            return Http::response(['code' => 200, 'data' => [
                'order_code' => $dispatch->order_code, 'client_order_code' => $dispatch->client_order_code,
                'shop_id' => 242498, 'payment_type_id' => 1, 'cod_amount' => $dispatch->cod_vnd, 'status' => 'delivered',
                'updated_date' => now()->subHours(3)->toIso8601String(),
                'is_cod_collected' => $carrierStage !== 'delivered', 'cod_collect_date' => now()->subHours(6)->toIso8601String(),
                'is_cod_transferred' => $carrierStage === 'transferred', 'cod_transfer_date' => now()->subHours(4)->toIso8601String(),
            ]]);
        });
        $tracker = app(GhnStagingDispatchService::class);
        $this->assertSame(4_000_000, $reservePolicy->assess($customer->id)['exposure_vnd']);
        $this->assertSame(1_000_000, $reservePolicy->assess($customer->id)['available_vnd']);
        $statement = [
            'shop_id' => 242498, 'statement_reference' => 'QA-STMT-'.$suffix,
            'statement_evidence' => 'QA fixture: GHN payout statement', 'period_from' => now('Asia/Ho_Chi_Minh')->subDays(3)->toDateString(),
            'period_to' => now('Asia/Ho_Chi_Minh')->toDateString(), 'lines' => [
                ['dispatch_id' => $first->id, 'gross_vnd' => 2_000_000, 'fee_vnd' => 20_000, 'adjustment_vnd' => -5000, 'adjustment_reason' => 'QA adjustment'],
                ['dispatch_id' => $second->id, 'gross_vnd' => 2_000_000, 'fee_vnd' => 25_000, 'adjustment_vnd' => 0],
            ],
        ];
        $tracker->synchronize($first->shipping_task_id);
        $this->reject(fn () => $service->recordStatement($operator, $statement), 422);
        $carrierStage = 'collected';
        $tracker->synchronize($first->shipping_task_id);
        $this->assertSame('collected', $first->fresh()->carrier_cod_state);
        $this->reject(fn () => $service->recordStatement($operator, $statement), 422);
        $carrierStage = 'transferred';
        foreach ([$first, $second] as $row) {
            $tracker->synchronize($row->shipping_task_id);
            $this->assertSame('transferred', $row->fresh()->carrier_cod_state);
        }
        $batch = $service->recordStatement($operator, $statement);
        $this->assertSame('awaiting_bank', $batch->status);
        $this->assertSame(3_950_000, (int) $batch->expected_vnd);
        $this->reject(fn () => $service->recordStatement($operator, array_replace($statement, ['statement_reference' => 'QA-DUP-'.$suffix])), 409);
        $this->assertDatabaseMissing('ghn_cod_qa_settlements', ['statement_reference' => 'QA-DUP-'.strtoupper($suffix)]);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA independent review'), 422);
        $bank = ['bank_reference' => 'QA-BANK-'.$suffix, 'bank_evidence' => 'QA fixture: posted bank credit',
            'bank_received_at' => now()->subHour()->toIso8601String(), 'received_vnd' => 3_940_000];
        $this->assertSame('disputed', $service->recordBank($operator, $batch->id, $bank)->status);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA independent review'), 422);
        $this->assertSame('disputed', $service->recordBank($operator, $batch->id, array_replace($bank, ['received_vnd' => 3_960_000]))->status);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA surplus not approved'), 422);
        $this->assertSame(4_000_000, $reservePolicy->assess($customer->id)['exposure_vnd']);
        $this->assertSame('awaiting_review', $service->recordBank($operator, $batch->id, array_replace($bank, ['received_vnd' => 3_950_000]))->status);
        $this->reject(fn () => $service->approve($operator, $batch->id, 'QA self approval'), 403);
        config(['payment_collection.ghn_cod_qa_post_payments' => false]);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA posting disabled'), 403);
        config(['payment_collection.ghn_cod_qa_post_payments' => true]);
        $lastHold = PaymentCollectionAuthorization::query()->where('payment_voucher_id', $second->payment_voucher_id)->firstOrFail();
        $lastHold->update(['approved_vnd' => 1_900_000]);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA second hold changed'), 409);
        $this->assertSame(0, DB::table('audit_logs')->where('entity_id', $batch->id)
            ->where('entity_type', 'GhnCodQaSettlement')->where('action', 'qa_exposure_released')->count());
        $this->assertDatabaseHas('payment_collection_authorizations', ['payment_voucher_id' => $first->payment_voucher_id, 'vip_cod_released_at' => null]);
        $this->assertDatabaseMissing('payment_transactions', ['payment_voucher_id' => $first->payment_voucher_id]);
        $this->assertDatabaseHas('payment_vouchers', ['id' => $first->payment_voucher_id, 'paid_amount' => 0]);
        $lastHold->update(['approved_vnd' => 2_000_000]);
        $lastHold->update(['returned_at' => now()]);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA returned shipment'), 409);
        $this->assertDatabaseMissing('payment_transactions', ['payment_voucher_id' => $second->payment_voucher_id]);
        $lastHold->update(['returned_at' => null]);
        $pendingId = DB::table('customer_payment_intents')->insertGetId([
            'customer_id' => $customer->id, 'payment_voucher_id' => $second->payment_voucher_id,
            'type' => 'voucher_payment', 'provider' => 'sepay', 'reference' => 'QA-PENDING-'.$suffix,
            'amount_vnd' => 2_000_000, 'idempotency_key' => 'qa-pending-'.$suffix, 'status' => 'pending',
            'expires_at' => now()->addHour(),
        ]);
        $this->reject(fn () => $service->approve($reviewer, $batch->id, 'QA pending SePay intent'), 409);
        $this->assertDatabaseMissing('payment_transactions', ['payment_voucher_id' => $first->payment_voucher_id]);
        DB::table('customer_payment_intents')->where('id', $pendingId)->update(['status' => 'cancelled']);
        Sanctum::actingAs($reviewer, ['*'], 'api');
        $this->postJson('/graphql', [
            'query' => 'mutation ($id: ID!) { approveGhnCodQaSettlement(id: $id, reason: "QA independent check matched") { status lines { payment_transaction_id } } }',
            'variables' => ['id' => (string) $batch->id],
        ])->assertJsonMissingPath('errors')->assertJsonPath('data.approveGhnCodQaSettlement.status', 'settled')
            ->assertJsonCount(2, 'data.approveGhnCodQaSettlement.lines');
        $this->assertSame('settled', $service->approve($reviewer, $batch->id, 'QA independent check replay')->status);
        $this->assertSame(5_000_000, $reservePolicy->assess($customer->id)['available_vnd']);
        $this->assertSame(2, DB::table('audit_logs')->where('entity_type', 'GhnCodQaSettlement')
            ->where('entity_id', $batch->id)->where('action', 'qa_exposure_released')->count());
        $this->assertSettled($first, 2_000_000);
        $this->assertSettled($second, 2_000_000);
        $this->assertSame(0, DB::table('customer_balance_ledgers')->where('customer_id', $customer->id)->count());
        $this->assertSame('settled', $first->fresh()->reconciliationState());
        $this->assertSame('settled', $service->overview()['dispatches']->firstWhere('id', $first->id)->settlement_status);
        $third = $this->dispatch($customer, $order, $operator, $warehouse, $suffix.'-c', 1_000_000);
        $third->update(['carrier_cod_state' => 'transferred', 'cod_collected_at' => now()->subHours(6), 'cod_transferred_at' => now()->subHours(4)]);
        $another = $service->recordStatement($operator, array_replace($statement, ['statement_reference' => 'QA-OTHER-'.$suffix,
            'lines' => [['dispatch_id' => $third->id, 'gross_vnd' => 1_000_000, 'fee_vnd' => 0, 'adjustment_vnd' => 0]]]));
        $this->reject(fn () => $service->recordBank($operator, $another->id, array_replace($bank, ['received_vnd' => 1_000_000])), 409);
        DB::table('ghn_cod_qa_settlements')->where('id', $another->id)->update(['status' => 'reconciled']);
        $this->assertSame('reconciled', $service->approve($reviewer, $another->id, 'Historical release-only batch')->status);
        $this->assertDatabaseMissing('payment_transactions', ['payment_voucher_id' => $third->payment_voucher_id]);
        $this->postJson('/graphql', ['query' => '{ ghnCodQaReconciliation { enabled batches { id status lines { net_vnd } } } }'])
            ->assertJsonMissingPath('errors')->assertJsonPath('data.ghnCodQaReconciliation.enabled', true)
            ->assertJsonFragment(['id' => (string) $batch->id, 'status' => 'settled']);
        Http::assertNotSent(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/create'));
    }

    private function actor(Role $role, string $suffix): User
    {
        return User::query()->create(['name' => 'QA COD', 'email' => $suffix.'@example.test',
            'password' => 'fixture-only', 'status' => 'active', 'role_id' => $role->id]);
    }

    private function dispatch(Customer $customer, Order $order, User $operator, int $warehouse, string $suffix, int $amount): GhnStagingDispatch
    {
        $voucher = PaymentVoucher::query()->create(['customer_id' => $customer->id, 'order_id' => $order->id,
            'voucher_code' => 'COD-'.$suffix, 'voucher_type' => 'shipping', 'status' => PaymentVoucher::STATUS_WAITING_PAYMENT,
            'subtotal' => $amount, 'total_amount' => $amount, 'paid_amount' => 0]);
        $snapshot = app(VipCodPolicy::class)->authorize($voucher, $amount, lock: true);
        $case = PaymentCollectionAuthorization::query()->forceCreate(['payment_voucher_id' => $voucher->id, 'customer_id' => $customer->id,
            'method' => 'cod', 'status' => 'approved', 'requested_vnd' => $amount, 'approved_vnd' => $amount,
            'vip_cod_snapshot' => $snapshot]);

        return $this->attachDispatch($voucher, $case, $operator, $warehouse, $suffix, $amount);
    }

    private function attachDispatch(PaymentVoucher $voucher, PaymentCollectionAuthorization $case, User $operator, int $warehouse, string $suffix, int $amount): GhnStagingDispatch
    {
        $task = DB::table('shipping_tasks')->insertGetId(['task_code' => 'COD-'.$suffix, 'delivery_staff_id' => $operator->id,
            'vn_warehouse_id' => $warehouse, 'carrier_code' => 'ghn', 'carrier_name' => 'GHN QA', 'scheduled_delivery_date' => now()->toDateString(), 'status' => 'completed']);
        $request = DB::table('delivery_requests')->where('payment_voucher_id', $voucher->id)->value('id');
        if ($request) {
            DB::table('delivery_requests')->where('id', $request)->update(['shipping_task_id' => $task, 'status' => 'delivered']);
        } else {
            $request = DB::table('delivery_requests')->insertGetId(['customer_id' => $voucher->customer_id,
                'payment_voucher_id' => $voucher->id, 'shipping_task_id' => $task, 'delivery_method' => 'delivery', 'status' => 'delivered']);
        }
        $shipment = DB::table('shipments')->insertGetId(['delivery_request_id' => $request, 'carrier_code' => 'ghn', 'status' => 'delivered']);
        $case->update(['shipping_task_id' => $task, 'delivered_at' => now()->subHours(6)]);

        return GhnStagingDispatch::query()->create(['shipping_task_id' => $task, 'payment_voucher_id' => $voucher->id,
            'shipment_id' => $shipment, 'shop_id' => 242498, 'client_order_code' => 'QA-'.$suffix, 'order_code' => 'QA-'.$suffix,
            'state' => 'created', 'payload' => [], 'cod_vnd' => $amount, 'carrier_status' => 'delivered']);
    }

    private function settleSingle(GhnStagingDispatch $dispatch, User $operator, User $reviewer, string $suffix): void
    {
        $service = app(GhnCodQaReconciliation::class);
        $dispatch->update(['carrier_cod_state' => 'transferred', 'cod_collected_at' => now()->subHours(5), 'cod_transferred_at' => now()->subHours(3)]);
        $statement = [
            'shop_id' => 242498, 'statement_reference' => 'QA-'.$suffix, 'statement_evidence' => 'QA fixture statement',
            'period_from' => now('Asia/Ho_Chi_Minh')->subDay()->toDateString(), 'period_to' => now('Asia/Ho_Chi_Minh')->toDateString(),
            'lines' => [['dispatch_id' => $dispatch->id, 'gross_vnd' => $dispatch->cod_vnd, 'fee_vnd' => 10_000, 'adjustment_vnd' => 0]],
        ];
        try {
            $service->recordStatement($operator, [...$statement, 'period_to' => now('Asia/Ho_Chi_Minh')->addDay()->toDateString()]);
            $this->fail('The statement accepted a future Vietnamese business date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('period_to', $exception->errors());
        }
        $batch = $service->recordStatement($operator, $statement);
        $this->assertSame($statement['period_to'], $batch->period_to);
        $service->recordBank($operator, $batch->id, ['bank_reference' => 'QA-'.$suffix, 'bank_evidence' => 'QA fixture bank credit',
            'bank_received_at' => now()->subHour()->toIso8601String(), 'received_vnd' => $dispatch->cod_vnd - 10_000]);
        $this->assertSame('settled', $service->approve($reviewer, $batch->id, 'QA independent check matched')->status);
    }

    private function assertSettled(GhnStagingDispatch $dispatch, int $voucherTotal): void
    {
        $voucher = PaymentVoucher::query()->findOrFail($dispatch->payment_voucher_id);
        $payment = $voucher->transactions()->where('payment_method', GhnCodQaReconciliation::PAYMENT_METHOD)->sole();
        $this->assertSame(PaymentTransaction::STATUS_CONFIRMED, $payment->status);
        $this->assertSame($dispatch->cod_vnd, (int) $payment->amount);
        $this->assertSame(PaymentVoucher::STATUS_PAID, $voucher->status);
        $this->assertSame($voucherTotal, (int) $voucher->paid_amount);
        $this->assertSame(0, (int) $voucher->remaining_amount);
        $this->assertSame('delivered', $voucher->deliveryRequest->status);
        $this->assertDatabaseHas('ghn_cod_qa_settlement_lines', ['dispatch_id' => $dispatch->id, 'payment_transaction_id' => $payment->id]);
    }

    private function reject(callable $operation, int $status): void
    {
        try {
            $operation();
            $this->fail('Expected the unsafe transition to be rejected.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
