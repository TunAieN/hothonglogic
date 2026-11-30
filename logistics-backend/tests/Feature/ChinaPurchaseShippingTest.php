<?php

namespace Tests\Feature;

use App\Exceptions\TaobaoPurchaseValidationException;
use App\Models\ChinaPurchaseEvidence;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\Role;
use App\Models\TaobaoPurchaseOrder;
use App\Models\User;
use App\Services\Orders\ChinaPurchaseShipping;
use App\Services\Orders\TaobaoPurchaseOrderService;
use App\Services\Payments\PaymentVoucherService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ChinaPurchaseShippingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->string('status')->default('purchasing');
            $table->timestamps();
        });
        Schema::create('payment_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default(PaymentVoucher::STATUS_WAITING_PAYMENT);
            $table->decimal('subtotal')->nullable();
            $table->decimal('discount_amount')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_voucher_packages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_voucher_id');
            $table->unsignedBigInteger('order_id')->nullable();
        });
        Schema::create('payment_voucher_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('payment_voucher_id');
            $table->string('item_type');
            $table->string('description');
            $table->decimal('quantity');
            $table->decimal('unit_price');
            $table->decimal('amount');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedInteger('quantity');
        });
        Schema::create('order_trackings', fn (Blueprint $table) => $table->id());
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->string('from_currency');
            $table->string('to_currency');
            $table->decimal('rate', 18, 6);
            $table->boolean('is_active');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            foreach (['action', 'entity_type', 'entity_id', 'ip', 'user_agent', 'before_data', 'after_data'] as $key) {
                $table->text($key)->nullable();
            }
            $table->timestamp('created_at');
        });
        (require database_path('migrations/2026_11_27_000057_create_taobao_purchase_order_domain.php'))->up();
        (require database_path('migrations/2026_11_30_000066_add_china_purchase_shipping_and_evidence.php'))->up();
        DB::table('orders')->insert([['id' => 1, 'customer_id' => 11], ['id' => 2, 'customer_id' => 12]]);
        DB::table('exchange_rates')->insert(['from_currency' => 'CNY', 'to_currency' => 'VND', 'rate' => 3600, 'is_active' => true]);
    }

    public function test_shipping_snapshots_rate_and_applies_net_fee_once_across_order_packages(): void
    {
        $service = app(ChinaPurchaseShipping::class);
        $paid = $this->purchase('TAO-8');
        $free = $this->purchase('TAO-FREE');
        $legacy = $this->purchase('TAO-LEGACY');
        $service->apply($paid, 'confirmed', '8', null);
        $paid->save();
        $service->apply($free, 'free', null, null);
        $free->save();
        DB::table('exchange_rates')->update(['rate' => 4000]);
        $service->apply($paid->refresh(), 'confirmed', '8.00', '1.25');
        $paid->save();

        $preview = $service->forVoucher([1, 1, 2], false);
        $this->assertSame(24300, $preview['china_domestic_shipping_total']);
        $this->assertSame(28800, $preview['china_domestic_shipping_items'][0]['gross_vnd']);
        $this->assertSame('3600.000000', (string) $paid->refresh()->china_shipping_rate);
        $this->assertSame(['TAO-8', 'TAO-FREE'], array_column($preview['china_domestic_shipping_items'], 'purchase_code'));
        $this->assertNull($legacy->refresh()->china_shipping_status);

        $voucher = PaymentVoucher::query()->create([]);
        $voucherService = app(PaymentVoucherService::class);
        $writeItems = new \ReflectionMethod($voucherService, 'persistVoucherItems');
        DB::transaction(fn () => $writeItems->invoke($voucherService, $voucher, [
            ...$service->forVoucher([1], true),
            'product_total' => 720000, 'product_total_cny' => 200,
            'packages' => [], 'surcharges' => [], 'delivery_fee_total' => 0,
            'deposit_applied' => 100000, 'customer_credit_applied' => 0,
        ]));
        $voucher->refresh();
        $this->assertSame(744300, $voucher->componentSubtotal());
        $this->assertSame(644300.0, $voucherService->calculateVoucherTotal($voucher));
        $this->assertSame($voucher->id, (int) $paid->refresh()->china_shipping_voucher_id);
        $fee = $voucher->items()->where('item_type', ChinaPurchaseShipping::ITEM_TYPE)->orderBy('id')->firstOrFail();
        $this->assertSame($paid->id, (int) $fee->reference_id);
        $this->assertSame('8.00', $fee->metadata['amount_cny']);
        DB::table('payment_voucher_packages')->insert(['payment_voucher_id' => $voucher->id, 'order_id' => 1]);
        foreach ([false, true] as $issue) {
            try {
                $service->forVoucher([1], $issue);
                $this->fail('The same order could enter a second voucher');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        try {
            $service->apply($paid->refresh(), 'confirmed', '8.00', '2.00');
            $this->fail('Issued fee accepted a correction');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        DB::transaction(function () use ($service, $voucher) {
            $voucher->update(['status' => PaymentVoucher::STATUS_CANCELLED]);
            $service->releaseCancelledVoucher($voucher);
        });
        $this->assertSame(24300, $service->forVoucher([1], true)['china_domestic_shipping_total']);
        $this->assertSame(24300.0, $fee->refresh()->amount);
        $this->assertSame(744300, $voucher->refresh()->componentSubtotal());
    }

    public function test_new_purchase_can_save_pending_draft_but_needs_evidence_to_confirm(): void
    {
        DB::table('users')->insert(['id' => 7]);
        DB::table('order_items')->insert(['id' => 81, 'order_id' => 1, 'quantity' => 2]);
        $input = ['purchases' => [[
            'platform' => '1688', 'external_order_code' => '1688-PROOF', 'shop_name' => 'Shop QA',
            'purchased_at' => now()->toDateTimeString(), 'items' => [['order_item_id' => 81, 'quantity' => 2]],
        ]]];
        $workflow = app(TaobaoPurchaseOrderService::class);
        $draft = $workflow->save(1, $input, 7)['purchases'][0];
        $this->assertSame('pending', $draft->china_shipping_status);
        $this->assertSame('1688', $draft->platform);
        $input['purchases'][0]['id'] = $draft->id;
        try {
            $workflow->save(1, $input, 7, true);
            $this->fail('Purchase confirmed without evidence');
        } catch (TaobaoPurchaseValidationException $exception) {
            $this->assertStringContainsString('minh chứng', $exception->getMessage());
        }
        $draft->evidence()->create([
            'original_path' => 'private/test.png', 'original_filename' => 'test.png',
            'evidence_type' => 'purchase_confirmation', 'mime_type' => 'image/png', 'file_size' => 10, 'uploaded_by' => 7,
        ]);
        $progress = Order::withoutEvents(fn () => $workflow->save(1, $input, 7, true));
        $this->assertSame('awaiting_tracking', $progress['order_status']);
        $this->assertSame('confirmed', $progress['purchases'][0]->status);
        $this->assertSame('pending', $progress['purchases'][0]->china_shipping_status);
    }

    public function test_multipart_confirm_creates_purchases_fees_and_private_images_in_one_submission_and_replays_safely(): void
    {
        $this->preparePurchaseForm();
        $paid = $this->formPurchase('ONE-CLICK-8', 81, 'confirmed', '8.00');
        $free = $this->formPurchase('ONE-CLICK-FREE', 82, 'free', null);
        $send = [
            'request_id' => (string) Str::uuid(), 'confirm' => '1', 'purchases_json' => json_encode([$paid, $free]),
            'images' => [[UploadedFile::fake()->image('paid.png', 12, 12)], [UploadedFile::fake()->image('free.png', 13, 13)]],
        ];
        $response = Order::withoutEvents(fn () => $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json']));
        $response->assertOk()->assertJsonPath('order_status', 'awaiting_tracking')->assertJsonPath('purchases.0.evidence_count', 1)
            ->assertJsonPath('purchases.0.china_shipping_cny', '8.00')->assertJsonPath('purchases.1.china_shipping_cny', '0.00');
        $this->assertDatabaseHas('taobao_purchase_orders', ['external_order_code' => 'ONE-CLICK-8', 'china_shipping_vnd' => 28800, 'confirmed_by' => 7]);
        $savedEvidence = DB::table('china_purchase_evidence')->where('taobao_purchase_order_id', $response->json('purchases.1.id'))->sole();
        $this->assertNotNull($savedEvidence->published_path);
        $this->assertNull($savedEvidence->reviewed_by);
        $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('purchases.0.id', $response->json('purchases.0.id'));
        $this->post('/api/orders/1/china-purchases', [...$send, 'confirm' => '0'], ['Accept' => 'application/json'])->assertConflict();
        $this->assertDatabaseCount('taobao_purchase_orders', 2);
        $this->assertDatabaseCount('china_purchase_evidence', 2);
        $this->assertCount(4, Storage::disk('local')->allFiles('private/china-purchase-evidence'));
    }

    public function test_failed_multipart_confirm_rolls_back_every_purchase_and_can_retry_after_fixing_fee(): void
    {
        $this->preparePurchaseForm();
        $first = $this->formPurchase('ROLLBACK-1', 81, 'free', null);
        $second = $this->formPurchase('ROLLBACK-2', 82, 'confirmed', '0.00');
        $send = [
            'request_id' => (string) Str::uuid(), 'confirm' => '1', 'purchases_json' => json_encode([$first, $second]),
            'images' => [[UploadedFile::fake()->image('first.png')], [UploadedFile::fake()->image('second.png')]],
        ];
        $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'purchasing']);
        $this->assertDatabaseCount('taobao_purchase_orders', 0);
        $this->assertDatabaseCount('china_purchase_evidence', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('private/china-purchase-evidence'));
        $send['purchases_json'] = json_encode([$first, $this->formPurchase('ROLLBACK-2', 82, 'pending', null)]);
        Order::withoutEvents(fn () => $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json']))
            ->assertOk()->assertJsonPath('purchases.1.china_shipping_cny', null);
        $this->assertDatabaseCount('taobao_purchase_orders', 2);
    }

    public function test_optional_draft_can_be_saved_without_images_then_updated_with_same_purchase_id(): void
    {
        $this->preparePurchaseForm();
        $row = $this->formPurchase('DRAFT-1', 81, 'pending', null);
        $row['evidence_types'] = [];
        $send = ['request_id' => (string) Str::uuid(), 'confirm' => '0', 'purchases_json' => json_encode([$row])];
        $draft = $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('order_status', 'purchasing')->assertJsonPath('purchases.0.evidence_count', 0)->json('purchases.0');
        $this->postJson('/graphql', ['query' => '{ taobaoPurchaseProgress(order_id:1) { china_purchase_shipping_available purchases { id evidence_count china_shipping_status china_shipping_version } } }'])
            ->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.taobaoPurchaseProgress.purchases.0.china_shipping_version', $draft['china_shipping_version']);
        $row['id'] = $draft['id'];
        $row['items'][] = ['order_item_id' => 82, 'quantity' => 1];
        $row['shipping'] = ['status' => 'confirmed', 'amount_cny' => '8.00', 'reason' => 'QA', 'version' => $draft['china_shipping_version']];
        $send = ['request_id' => (string) Str::uuid(), 'confirm' => '1', 'purchases_json' => json_encode([$row])];
        $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseHas('taobao_purchase_orders', ['id' => $draft['id'], 'china_shipping_status' => 'pending']);
        $row['evidence_types'] = ['purchase_confirmation'];
        $send['purchases_json'] = json_encode([$row]);
        $send['images'] = [[UploadedFile::fake()->image('proof.png')]];
        Order::withoutEvents(fn () => $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json']))
            ->assertOk()->assertJsonPath('purchases.0.id', $draft['id'])->assertJsonPath('purchases.0.evidence_count', 1);
        $this->assertDatabaseCount('taobao_purchase_orders', 1);
    }

    public function test_multipart_submit_rejects_an_invalid_image_or_a_truncated_upload_before_creating_purchases(): void
    {
        $this->preparePurchaseForm();
        $row = $this->formPurchase('BAD-IMAGE', 81, 'free', null);
        $send = ['request_id' => (string) Str::uuid(), 'confirm' => '0', 'purchases_json' => json_encode([$row])];
        $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json'])->assertUnprocessable();
        $send['images'] = [[UploadedFile::fake()->create('image.svg', 1, 'image/svg+xml')]];
        $this->post('/api/orders/1/china-purchases', $send, ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('images.0.0');
        $this->assertDatabaseCount('taobao_purchase_orders', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('private/china-purchase-evidence'));
    }

    private function preparePurchaseForm(): void
    {
        Storage::fake('local');
        DB::table('users')->insert(['id' => 7]);
        DB::table('order_items')->insert([['id' => 81, 'order_id' => 1, 'quantity' => 1], ['id' => 82, 'order_id' => 1, 'quantity' => 1]]);
        $user = new User(['status' => 'active']);
        $user->id = 7;
        $user->setRelation('role', new Role(['permissions' => ['orders.read', 'orders.update']]));
        $this->actingAs($user, 'api');
    }

    private function formPurchase(string $code, int $item, string $status, ?string $amount): array
    {
        return [
            'platform' => 'taobao', 'external_order_code' => $code, 'shop_name' => 'Shop QA',
            'purchased_at' => now()->toDateTimeString(), 'items' => [['order_item_id' => $item, 'quantity' => 1]],
            'shipping' => ['status' => $status, 'amount_cny' => $amount, 'reason' => 'QA'],
            'evidence_types' => ['purchase_confirmation'],
        ];
    }

    public function test_pending_fees_warn_on_preview_and_block_issue(): void
    {
        $service = app(ChinaPurchaseShipping::class);
        $purchase = $this->purchase('TAO-PENDING');
        $service->apply($purchase, 'pending', null, null);
        $purchase->save();

        $preview = $service->forVoucher([1], false);
        $this->assertSame(['TAO-PENDING'], $preview['china_domestic_shipping_pending']);
        $this->assertSame([], $preview['china_domestic_shipping_items']);
        $this->assertNull($purchase->refresh()->china_shipping_cny);
        $this->expectException(HttpException::class);
        $service->forVoucher([1], true);
    }

    public function test_invalid_cny_and_refunds_over_the_original_fee_are_rejected(): void
    {
        $service = app(ChinaPurchaseShipping::class);
        $purchase = $this->purchase('TAO-INVALID');
        foreach ([['-1.00', '0'], ['8.001', '0'], ['8.00', '8.01'], ['0', '0']] as [$amount, $refund]) {
            try {
                $service->apply($purchase, 'confirmed', $amount, $refund);
                $this->fail('Invalid CNY accepted');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
    }

    public function test_fee_correction_is_audited_and_rejects_stale_edit(): void
    {
        $purchase = $this->purchase('TAO-AUDIT');
        $user = new User(['status' => 'active']);
        $user->id = 7;
        $user->setRelation('role', new Role(['permissions' => ['orders.read', 'orders.update']]));
        $this->actingAs($user, 'api');
        $endpoint = "/api/china-purchases/{$purchase->id}";
        $version = $this->getJson($endpoint)->assertOk()->json('shipping_version');
        $this->putJson("$endpoint/shipping", ['status' => 'confirmed', 'amount_cny' => '8', 'reason' => 'Confirmed fee', 'version' => $version])->assertOk();
        $this->putJson("$endpoint/shipping", ['status' => 'confirmed', 'amount_cny' => '8', 'refund_cny' => '1', 'reason' => 'Partial refund', 'version' => $version])->assertConflict();
        $version = $this->getJson($endpoint)->assertOk()->json('shipping_version');
        $this->putJson("$endpoint/shipping", ['status' => 'confirmed', 'amount_cny' => '8', 'refund_cny' => '1', 'reason' => 'Partial refund', 'version' => $version])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'china_shipping_changed', 'entity_id' => $purchase->id, 'user_id' => 7]);
        $this->getJson($endpoint)->assertOk()->assertJsonPath('net_shipping_cny', '7.00')->assertJsonPath('net_shipping_vnd', 25200);
    }

    public function test_saved_evidence_is_available_immediately_only_to_the_owner_until_withdrawn(): void
    {
        Storage::fake('local');
        Schema::create('customers', fn (Blueprint $table) => $table->id());
        Schema::table('order_trackings', fn (Blueprint $table) => $table->unsignedBigInteger('order_id')->nullable());
        Schema::table('payment_vouchers', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('voucher_type')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });
        foreach (['cn_packages', 'invoices'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id');
            });
        }
        Schema::create('delivery_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('payment_voucher_id')->nullable();
            $table->softDeletes();
        });
        $purchase = $this->purchase('TAO-PROOF');
        $purchase->update(['status' => 'recorded']);
        $confirmed = $this->purchase('TAO-LEGACY');
        $legacy = $confirmed->evidence()->create([
            'original_path' => 'private/china-purchase-evidence/historical.png', 'uploaded_by' => 7,
            'original_filename' => 'historical.png', 'evidence_type' => 'shipping_fee', 'mime_type' => 'image/png', 'file_size' => 10,
        ]);
        $detailUrl = '/customer-portal/orders/1';
        $staffUrl = "/api/china-purchases/{$purchase->id}";
        $user = new User(['status' => 'active']);
        $user->id = 7;
        $user->setRelation('role', new Role(['permissions' => ['orders.read', 'orders.update']]));
        $this->withoutExceptionHandling()->asCustomer(11)->getJson($detailUrl)->assertOk()
            ->assertJsonCount(1, 'order.purchases')->assertJsonPath('order.purchases.0.id', $confirmed->id)
            ->assertJsonCount(0, 'order.purchases.0.evidence');
        $this->withExceptionHandling();
        $this->actingAs($user, 'api')->postJson("$staffUrl/evidence", [
            'image' => UploadedFile::fake()->create('fake.svg'), 'evidence_type' => 'purchase_confirmation',
        ])->assertUnprocessable();
        $evidence = $this->postJson("$staffUrl/evidence", [
            'image' => UploadedFile::fake()->image('proof.png', 12, 12), 'evidence_type' => 'purchase_confirmation',
        ])->assertCreated()->assertJsonMissingPath('original_path')->assertJsonMissingPath('published_path')
            ->assertJsonPath('withdrawn', false)->json('id');
        $row = $purchase->evidence()->findOrFail($evidence);
        $this->assertNull($row->reviewed_by);
        $this->assertNotNull($row->published_at);
        $this->assertNotSame($row->original_path, $row->published_path);
        $this->get("$staffUrl/evidence/$evidence")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get("$staffUrl/evidence/$evidence?thumbnail=1")->assertOk()->assertHeader('Content-Type', 'image/webp');
        $customerUrl = "/customer-portal/orders/1/purchase-evidence/$evidence";
        $this->asCustomer(12)->getJson($customerUrl)->assertNotFound();
        $this->getJson($detailUrl)->assertNotFound();
        $public = $this->asCustomer(11)->get($customerUrl)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame(12, getimagesizefromstring($public->streamedContent())[0]);
        $this->getJson($detailUrl)->assertOk()->assertJsonCount(2, 'order.purchases')
            ->assertJsonPath('order.purchases.0.status', 'recorded')
            ->assertJsonPath('order.purchases.0.evidence.0.id', $evidence)
            ->assertJsonPath('order.purchases.0.evidence.0.evidence_type', 'purchase_confirmation')
            ->assertJsonPath('order.purchases.0.evidence.0.is_demo', false)
            ->assertJsonMissingPath('order.purchases.0.evidence.0.original_path')
            ->assertJsonMissingPath('order.purchases.0.evidence.0.original_filename')
            ->assertJsonMissingPath('order.purchases.0.evidence.0.published_path')
            ->assertJsonMissingPath('order.purchases.0.goods_cny')
            ->assertJsonCount(0, 'order.purchases.1.evidence');
        $purchase->update(['status' => 'confirmed']);
        $this->getJson($detailUrl)->assertOk()->assertJsonPath('order.purchases.0.evidence.0.id', $evidence);
        $disk = Storage::disk('local');
        $contents = $disk->get($row->published_path);
        $disk->delete($row->published_path);
        $this->getJson($customerUrl)->assertNotFound();
        $disk->put($row->published_path, $contents);
        $withdrawUrl = "$staffUrl/evidence/$evidence/withdraw";
        $user->setRelation('role', new Role(['permissions' => ['orders.read']]));
        $this->actingAs($user, 'api')->getJson($staffUrl)->assertOk()->assertJsonPath('can_withdraw_evidence', false);
        $this->postJson($withdrawUrl, ['reason' => 'Read-only user'])->assertForbidden();
        $user->setRelation('role', new Role(['permissions' => ['orders.read', 'orders.update']]));
        $this->actingAs($user, 'api')->postJson($withdrawUrl, ['reason' => 'Withdrawn'])->assertOk()->assertJsonPath('withdrawn', true);
        $this->asCustomer(11)->getJson($customerUrl)->assertNotFound();
        $this->getJson($detailUrl)->assertOk()->assertJsonCount(0, 'order.purchases.0.evidence');
        $this->assertDatabaseHas('audit_logs', ['action' => 'china_purchase_evidence_uploaded', 'entity_id' => $evidence]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'china_purchase_evidence_withdraw', 'entity_id' => $evidence]);
        $this->assertCount(2, $disk->allFiles('private/china-purchase-evidence'));

        $legacyUrl = "/customer-portal/orders/1/purchase-evidence/{$legacy->id}";
        $disk->put($legacy->original_path, $disk->get($row->original_path));
        $legacy->update(['published_path' => $legacy->original_path, 'published_at' => now(), 'reviewed_by' => 7]);
        $this->getJson($legacyUrl)->assertNotFound();
        $legacyCopy = ChinaPurchaseEvidence::DEMO_COPY_DIRECTORY.'historical-customer.webp';
        $disk->put($legacyCopy, $contents);
        $legacy->update(['published_path' => $legacyCopy]);
        $this->get($legacyUrl)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('order.purchases.1.evidence.0.id', $legacy->id)
            ->assertJsonPath('order.purchases.1.evidence.0.is_demo', true)
            ->assertJsonMissingPath('order.purchases.1.evidence.0.published_path');
    }

    public function test_customer_copy_storage_failure_rolls_back_original_and_purchase(): void
    {
        $this->preparePurchaseForm();
        $disk = Storage::disk('local');
        $failingDisk = \Mockery::mock($disk);
        $failingDisk->shouldReceive('put')->once()->with(\Mockery::pattern('/\.webp$/'), \Mockery::type('resource'))->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($failingDisk);
        $this->post('/api/orders/1/china-purchases', [
            'request_id' => (string) Str::uuid(), 'confirm' => '0',
            'purchases_json' => json_encode([$this->formPurchase('COPY-FAIL', 81, 'confirmed', '8.00')]),
            'images' => [[UploadedFile::fake()->image('proof.png', 12, 12)]],
        ], ['Accept' => 'application/json'])->assertStatus(503);
        $this->assertDatabaseCount('taobao_purchase_orders', 0);
        $this->assertDatabaseCount('china_purchase_evidence', 0);
        $this->assertSame([], $disk->allFiles('private/china-purchase-evidence'));
    }

    private function purchase(string $code): TaobaoPurchaseOrder
    {
        return TaobaoPurchaseOrder::query()->create(['order_id' => 1, 'external_order_code' => $code, 'status' => 'confirmed']);
    }

    private function asCustomer(int $customerId): self
    {
        $account = new CustomerAccount(['customer_id' => $customerId, 'password' => 'test-hash']);
        $account->id = $customerId;

        return $this->actingAs($account, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $account->password)]);
    }
}
