<?php

namespace Tests\Feature;

use App\Models\{AuditLog, CnBatch, CnWarehouse, PartnerEvidence, Role, User, VnWarehouse};
use App\Services\Warehouses\China\BatchJourney;
use App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Auth, DB, Storage};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BatchJourneyTest extends TestCase
{
    use DatabaseTransactions;
    private User $actor;
    private CnBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $role = Role::create(['name' => 'Customs QA '.Str::uuid(), 'permissions' => ['all']]);
        $this->actor = User::query()->create(['name' => 'QA Customs', 'email' => Str::uuid().'@qa.test', 'password' => 'warehouse-fixture-password', 'role_id' => $role->id, 'status' => 'active']);
        Auth::login($this->actor);
        Sanctum::actingAs($this->actor, ['*'], 'api');
        $warehouse = CnWarehouse::create(['code' => 'CJ'.Str::random(10), 'name' => 'Kho Customs QA', 'status' => 'active']);
        $this->batch = CnBatch::create(['batch_code' => 'CUSTOMS-QA-'.Str::uuid(), 'warehouse_id' => $warehouse->id,
            'status' => 'exporting', 'shipping_type' => 'normal', 'departed_at' => now()->subDays(2), 'total_weight' => 25.5, 'freight_cost' => 1234]);
        Storage::fake('local');
    }

    private function input(string $next, array $extra = []): array
    {
        return array_replace(['request_key' => (string) Str::uuid(), 'expected_status' => $this->batch->fresh()->journey_status,
            'next_status' => $next, 'occurred_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'), 'source' => 'partner_notification', 'note' => str_ends_with($next, '_cleared') ? 'Đã nhận kết quả từ đối tác QA.' : null], $extra);
    }

    private function advance(string $next, array $extra = [])
    {
        return app(BatchJourney::class)->transition($this->batch->id, $this->input($next, $extra), $this->actor);
    }

    private function forbidden(callable $call, int $status): void
    {
        try { $call(); $this->fail('Expected request rejection'); }
        catch (HttpException $e) { $this->assertSame($status, $e->getStatusCode()); }
    }

    public function test_full_journey_preserves_business_and_financial_state(): void
    {
        $before = $this->batch->getAttributes();
        foreach (BatchJourney::STEPS as $step) $this->advance($step);
        $after = $this->batch->fresh()->getAttributes();
        foreach ($before as $key => $value) {
            if (! in_array($key, ['updated_at', 'journey_status', 'journey_required'], true)) $this->assertEquals($value, $after[$key], $key);
        }
        $this->assertSame(6, $this->batch->partnerTransportEvents()->count());
        $this->assertSame(2, DB::table('batch_customs_records')->where('cn_batch_id', $this->batch->id)->count());
        $this->assertSame(6, AuditLog::where('entity_id', $this->batch->id)->where('action', 'cn_batch_journey_confirmed')->count());
        $this->assertSame('exporting', $this->batch->fresh()->status);
    }

    public function test_jump_and_late_evidence_preserve_history_and_reject_stale_staff_request(): void
    {
        $stale = $this->input('export_customs_processing');
        $this->advance('import_customs_cleared');
        $this->assertSame('import_customs_cleared', $this->batch->fresh()->journey_status);
        $this->assertSame(['import_customs_cleared'], $this->batch->partnerTransportEvents()->pluck('event_code')->all());
        $this->assertFalse(DB::table('batch_customs_tax_calculations')->where('cn_batch_id', $this->batch->id)->exists());
        $this->forbidden(fn () => app(BatchJourney::class)->transition($this->batch->id, $stale, $this->actor), 409);
        $this->advance('export_customs_cleared', ['occurred_at' => now()->subDay()->subHour()->utc()->toIso8601String()]);
        $this->assertSame('import_customs_cleared', $this->batch->fresh()->journey_status);
        $this->assertSame(2, $this->batch->partnerTransportEvents()->count());
    }

    public function test_explicit_return_and_document_supplement_do_not_confirm_tax(): void
    {
        $this->advance('customs_missing_documents', ['note' => 'Chờ đối tác chuyển hồ sơ QA.']);
        $this->assertNull($this->batch->fresh()->journey_status);
        $input = $this->input('import_customs_cleared', ['return_occurred_at' => now()->subHours(20)->utc()->toIso8601String()]);
        $service = app(BatchJourney::class);
        $service->transition($this->batch->id, $input, $this->actor);
        $service->transition($this->batch->id, $input, $this->actor);
        $this->assertSame('vn_warehouse_in_transit', $this->batch->fresh()->journey_status);
        $this->assertSame(3, $this->batch->partnerTransportEvents()->count());
        $record = DB::table('batch_customs_records')->where('cn_batch_id', $this->batch->id)->sole();
        $supplement = $this->input(BatchJourney::SUPPLEMENT, ['customs_record_id' => $record->id, 'reference' => 'QA-LATE-DOCUMENT']);
        $file = UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4 QA document");
        $service->transition($this->batch->id, $supplement, $this->actor, [$file]);
        $service->transition($this->batch->id, $supplement, $this->actor, [$file]);
        $this->assertSame('QA-LATE-DOCUMENT', DB::table('batch_customs_records')->find($record->id)->reference);
        $this->assertSame($record->event_id, $this->batch->partnerEvidences()->sole()->transport_event_id);
        $this->assertSame('vn_warehouse_in_transit', $this->batch->fresh()->journey_status);
        $this->assertFalse(DB::table('batch_customs_tax_calculations')->where('cn_batch_id', $this->batch->id)->exists());
    }

    public function test_exact_retry_is_idempotent_and_key_reuse_with_changed_payload_is_rejected(): void
    {
        $input = $this->input('export_customs_processing');
        $service = app(BatchJourney::class);
        $a = $service->transition($this->batch->id, $input, $this->actor);
        $b = $service->transition($this->batch->id, $input, $this->actor);
        $this->assertSame($a->id, $b->id);
        $this->forbidden(fn () => $service->transition($this->batch->id, [...$input, 'note' => 'changed'], $this->actor), 409);
        $this->assertSame(1, $this->batch->partnerTransportEvents()->count());
    }

    public function test_pending_cancelled_arrived_and_completed_batches_are_locked(): void
    {
        foreach (['pending', 'cancelled', 'arrived_vn', 'completed'] as $status) {
            $this->batch->update(['status' => $status]);
            $this->forbidden(fn () => $this->advance('export_customs_processing'), 409);
        }
        $this->assertSame(0, $this->batch->partnerTransportEvents()->count());
    }

    public function test_departure_evidence_is_required(): void
    {
        $this->batch->update(['departed_at' => null]);
        $this->forbidden(fn () => $this->advance('export_customs_processing'), 409);
    }

    public function test_missing_permission_and_wrong_warehouse_are_rejected(): void
    {
        $this->actor->role->update(['permissions' => ['cn_batches.read', 'cn_batches.journey_read']]);
        $this->forbidden(fn () => $this->advance('export_customs_processing'), 403);
        $this->actor->role->update(['permissions' => ['all']]);
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => []]]);
        $this->forbidden(fn () => $this->advance('export_customs_processing'), 403);
    }

    public function test_customs_requires_its_own_permission(): void
    {
        $this->advance('export_customs_processing');
        $this->actor->role->update(['permissions' => ['cn_batches.read', 'cn_batches.journey_read', 'cn_batches.journey_update']]);
        $this->forbidden(fn () => $this->advance('export_customs_cleared'), 403);
    }

    public function test_invalid_future_and_ambiguous_dates_are_rejected(): void
    {
        foreach (['2026-02-30T00:00:00Z', '2026-01-01 00:00:00', now()->addDay()->toIso8601String()] as $time) {
            try { BatchJourney::eventTime($time); $this->fail('Invalid date accepted'); }
            catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('occurred_at', $e->errors()); }
        }
        $this->assertSame('2026-01-01 00:00:00', BatchJourney::eventTime('2026-01-01T07:00:00+07:00')->format('Y-m-d H:i:s'));
    }

    public function test_event_before_departure_is_rejected(): void
    {
        $this->forbidden(fn () => $this->advance('export_customs_processing', ['occurred_at' => now()->subDays(3)->toIso8601String()]), 422);
    }

    public function test_other_source_requires_explanation(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->advance('export_customs_processing', ['source' => 'other', 'note' => null]);
    }

    public function test_customs_upload_and_download_are_private_and_scoped(): void
    {
        $this->advance('export_customs_processing');
        $input = $this->input('export_customs_cleared', ['reference' => 'QA-EXPORT-001', 'location' => 'Cửa khẩu QA']);
        $file = UploadedFile::fake()->createWithContent('customs.pdf', "%PDF-1.4\nQA customs evidence\n%%EOF");
        $this->post('/api/cn-batches/'.$this->batch->id.'/journey', [...$input, 'documents' => [$file]], ['Accept' => 'application/json'])->assertOk();
        $evidence = $this->batch->partnerEvidences()->firstOrFail();
        Storage::disk('local')->assertExists($evidence->storage_path);
        $this->getJson('/api/cn-batches/'.$this->batch->id.'/journey')->assertOk()->assertJsonMissing(['storage_path' => $evidence->storage_path]);
        $url = '/api/cn-batches/'.$this->batch->id.'/journey/documents/'.$evidence->id;
        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actor->role->update(['permissions' => ['cn_batches.read', 'cn_batches.journey_read']]);
        $this->getJson($url)->assertForbidden();
        $this->getJson('/api/cn-batches/'.$this->batch->id.'/journey')->assertOk()->assertJsonPath('events.0.documents', []);
    }

    public function test_invalid_upload_is_rejected_before_writes(): void
    {
        $this->advance('export_customs_processing');
        $this->post('/api/cn-batches/'.$this->batch->id.'/journey', [...$this->input('export_customs_cleared'),
            'documents' => [UploadedFile::fake()->create('bad.exe', 1)]], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(0, $this->batch->partnerEvidences()->count());
        $this->assertSame(1, $this->batch->partnerTransportEvents()->count());
    }

    public function test_transaction_rolls_back_event_if_document_persistence_fails(): void
    {
        $this->advance('export_customs_processing');
        PartnerEvidence::creating(function () { throw new \RuntimeException('QA persistence failure'); });
        try {
            app(BatchJourney::class)->transition($this->batch->id, $this->input('export_customs_cleared'), $this->actor,
                [UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\n%%EOF")]);
            $this->fail('Expected persistence failure');
        } catch (\RuntimeException $e) { $this->assertSame('QA persistence failure', $e->getMessage()); }
        finally { PartnerEvidence::flushEventListeners(); }
        $this->assertSame('export_customs_processing', $this->batch->fresh()->journey_status);
        $this->assertSame(1, $this->batch->partnerTransportEvents()->count());
        $this->assertSame(0, DB::table('batch_customs_records')->where('cn_batch_id', $this->batch->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('customs'));
    }

    public function test_legacy_projection_has_no_fabricated_customs_history(): void
    {
        $response = $this->getJson('/api/cn-batches/'.$this->batch->id.'/journey')->assertOk()->assertJsonPath('legacy', true);
        $this->assertSame(['departed'], array_column($response->json('events'), 'status'));
        $this->assertSame('business', $response->json('events.0.kind'));
        $this->assertSame(0, $this->batch->partnerTransportEvents()->count());
        $this->assertNull($this->batch->fresh()->journey_status);
    }

    public function test_new_journey_cannot_bypass_existing_receiving_workflow(): void
    {
        $this->advance('export_customs_processing');
        $warehouse = VnWarehouse::create(['code' => 'CJ'.Str::random(8), 'name' => 'Kho QA VN', 'status' => 'active']);
        $this->forbidden(fn () => app(VietnamWarehouseReceiptService::class)->startReceipt(['batch_code' => $this->batch->batch_code, 'vn_warehouse_id' => $warehouse->id]), 409);
        $this->assertFalse($this->batch->vnBatchReceipt()->exists());
    }

    public function test_http_requires_authentication_and_history_permission(): void
    {
        $this->actor->role->update(['permissions' => ['cn_batches.read']]);
        $this->getJson('/api/cn-batches/'.$this->batch->id.'/journey')->assertForbidden();
    }

    public function test_purchase_order_split_across_batches_keeps_other_batch_and_parcel_untouched(): void
    {
        $customer = \App\Models\Customer::create(['code' => 'CJ-SPLIT-'.Str::random(8), 'name' => 'QA split customer', 'phone' => '0900000093', 'status' => 'active']);
        $order = \App\Models\Order::create(['order_code' => 'CJ-SPLIT-'.Str::random(10), 'customer_id' => $customer->id, 'status' => 'receiving', 'total_amount' => 100]);
        $item = $order->items()->create(['product_name' => 'QA split purchase', 'quantity' => 2, 'price_cny' => 50]);
        $vn = VnWarehouse::create(['code' => 'CJ'.Str::random(10), 'name' => 'QA split warehouse', 'status' => 'active']);
        $resolver = app(\App\GraphQL\Resolvers\CnBatchResolver::class);
        $batches = []; $packages = [];
        foreach ([1,2] as $i) {
            $tracking = \App\Models\OrderTracking::create(['order_id' => $order->id, 'tracking_number' => 'CJ-SPLIT-'.Str::upper(Str::random(12)), 'status' => 'shipped']);
            $tracking->trackingItems()->create(['order_item_id' => $item->id, 'quantity' => 1]);
            $package = \App\Models\CnPackage::create(['warehouse_id' => $this->batch->warehouse_id, 'order_id' => $order->id, 'order_tracking_id' => $tracking->id,
                'tracking_number' => $tracking->tracking_number, 'weight' => 5, 'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10,
                'status' => 'matched', 'received_at' => now()->subDays(3), 'package_condition' => 'intact']);
            $package->packageItems()->create(['order_item_id' => $item->id, 'quantity' => 1]);
            $batch = $resolver->addPackages(null, ['input' => ['cn_package_ids' => [$package->id], 'destination_warehouse_id' => $vn->id, 'shipping_type' => 'normal']]);
            $review = $resolver->dispatchReview(null, ['id' => $batch->id]);
            $fields = ['destination_warehouse_id' => $vn->id, 'shipping_type' => 'normal', 'packaging_type' => 'carton', 'transport_container_count' => 1,
                'actual_batch_weight' => 5, 'package_material_weight' => 0, 'actual_length' => 20, 'actual_width' => 20, 'actual_height' => 20,
                'carrier_name' => 'QA split carrier', 'departed_at' => now()->subDays(2)->utc()->toDateTimeString(), 'expected_arrival_at' => now()->addDay()->utc()->toDateTimeString()];
            $revision = 0;
            foreach ([1,2,3] as $step) {
                $saved = $resolver->saveDispatchProgress(null, ['id' => $batch->id, 'input' => ['expected_revision' => $revision,
                    'review_version' => $review['version'], 'reviewed_package_ids' => [$package->id], 'review_checks' => ['reviewedList', 'reviewedIssues', 'reviewedRoute'],
                    'step' => $step, 'complete' => true, 'fields' => $fields]]);
                $revision = $saved['revision'];
            }
            $batches[] = $resolver->dispatch(null, ['id' => $batch->id, 'input' => ['progress_revision' => $revision]]);
            $packages[] = $package;
        }
        $otherBefore = $batches[1]->getAttributes();
        $parcelBefore = $packages[1]->fresh()->getAttributes();
        $financialBefore = $order->fresh()->getAttributes();
        $this->batch = $batches[0];
        foreach (BatchJourney::STEPS as $step) $this->advance($step);
        $service = app(VietnamWarehouseReceiptService::class);
        $receipt = $service->startReceipt(['batch_code' => $this->batch->batch_code, 'vn_warehouse_id' => $vn->id, 'actual_batch_weight' => 5, 'actual_container_count' => 1, 'outer_condition' => 'normal']);
        $service->scanPackage(['receipt_id' => $receipt->id, 'tracking_number' => $packages[0]->tracking_number, 'actual_weight' => 5,
            'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10, 'physical_condition' => 'normal']);
        $service->confirmReceipt($receipt->id);
        $resolver->createVietnamInboundTask(null, ['input' => ['cn_batch_ids' => [$this->batch->id]]]);
        $this->assertSame('completed', $this->batch->fresh()->status);
        $this->assertSame($otherBefore, $batches[1]->fresh()->getAttributes());
        $this->assertSame($parcelBefore, $packages[1]->fresh()->getAttributes());
        $this->assertSame($financialBefore, $order->fresh()->getAttributes());
        $this->assertSame(0, $batches[1]->partnerTransportEvents()->count());
        $this->assertSame(0, $packages[1]->vnPackages()->count());
    }

    public function test_schema_rollback_refuses_to_discard_confirmed_journey(): void
    {
        $this->advance('export_customs_processing');
        $migration = require database_path('migrations/2026_12_15_000095_add_batch_customs_journey.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('schema rollback refused');
        $migration->down();
    }

    public function test_receipt_time_cannot_precede_latest_journey_event(): void
    {
        foreach (BatchJourney::STEPS as $step) $this->advance($step);
        $vn = VnWarehouse::create(['code' => 'CJ'.Str::random(10), 'name' => 'QA arrival time', 'status' => 'active']);
        $this->forbidden(fn () => app(VietnamWarehouseReceiptService::class)->startReceipt(['batch_code' => $this->batch->batch_code,
            'vn_warehouse_id' => $vn->id, 'received_at' => now()->subDays(2)->utc()->toDateTimeString()]), 422);
        $this->assertFalse($this->batch->vnBatchReceipt()->exists());
    }

    public function test_customs_file_size_and_count_limits_are_enforced(): void
    {
        $this->advance('export_customs_processing');
        $url = '/api/cn-batches/'.$this->batch->id.'/journey';
        $this->post($url, [...$this->input('export_customs_cleared'), 'documents' => [UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf')]],
            ['Accept' => 'application/json'])->assertUnprocessable();
        $files = array_map(fn ($i) => UploadedFile::fake()->createWithContent('qa-'.$i.'.pdf', "%PDF-1.4\n%%EOF"), range(1,6));
        $this->post($url, [...$this->input('export_customs_cleared'), 'documents' => $files], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(1, $this->batch->partnerTransportEvents()->count());
        $this->assertSame(0, $this->batch->partnerEvidences()->count());
    }
}
