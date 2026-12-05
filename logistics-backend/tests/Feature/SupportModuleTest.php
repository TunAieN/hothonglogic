<?php

namespace Tests\Feature;

use App\Models\CaseWorkItem;
use App\Models\CnBatch;
use App\Models\CnPackage;
use App\Models\CnWarehouse;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Models\VnBatchReceipt;
use App\Services\Support\CaseModuleService;
use App\Services\Support\CaseProcedureService;
use App\Services\Support\SupportCaseService;
use App\Services\Support\WarehouseCaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportModuleTest extends TestCase
{
    use DatabaseTransactions;

    private User $actor;

    private Order $order;

    private SupportCase $request;

    private CnPackage $parcel;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['key' => 'qa_modules_'.Str::random(10), 'name' => 'QA support modules', 'permissions' => ['all']]);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $customer = Customer::create(['code' => 'QA-MOD-'.Str::random(10), 'name' => 'QA modules', 'phone' => '0900000000', 'status' => 'active']);
        $this->order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-MOD-'.Str::random(12), 'status' => 'receiving', 'total_amount' => 0]);
        $this->request = app(SupportCaseService::class)->create(['type' => 'support', 'category' => 'order', 'title' => 'Customer asks about parcel position', 'description' => 'Read source and contact customer without inventing incidents.', 'order_id' => $this->order->id, 'idempotency_key' => (string) Str::uuid()], $this->actor, $customer->id, null);
        $warehouse = CnWarehouse::create(['code' => 'QA-MOD-'.Str::random(10), 'name' => 'QA CN', 'status' => 'active']);
        $this->parcel = CnPackage::withoutEvents(fn () => CnPackage::create(['warehouse_id' => $warehouse->id, 'order_id' => $this->order->id, 'tracking_number' => 'QA-MOD-'.Str::random(12), 'status' => 'unmatched', 'received_at' => now()]));
        $this->actingAs($this->actor, 'api');
    }

    private function payload(array $extra = []): array
    {
        return ['type' => 'cn_warehouse', 'department' => 'china_warehouse', 'category' => 'tracking_mismatch', 'package_id' => $this->parcel->id, 'title' => 'Parcel label mismatch detected', 'description' => 'The label at receipt does not identify a verified customer order.', 'detected_at' => now()->subMinute()->toISOString(), 'observed_problem' => true, 'idempotency_key' => (string) Str::uuid(), ...$extra];
    }

    public function test_existing_cases_are_partitioned_without_rewriting_and_legacy_api_still_opens_them(): void
    {
        $incident = app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id);
        $before = [$this->request->fresh()->getAttributes(), $incident->fresh()->getAttributes()];
        $customerIds = $this->getJson('/api/customer-support')->assertOk()->json('data.*.id');
        $incidentIds = $this->getJson('/api/incident-management')->assertOk()->json('data.*.id');
        $this->assertContains($this->request->id, $customerIds);
        $this->assertNotContains($incident->id, $customerIds);
        $this->assertContains($incident->id, $incidentIds);
        $this->assertNotContains($this->request->id, $incidentIds);
        $this->getJson('/api/customer-support/'.$incident->id)->assertNotFound();
        $this->getJson('/api/incident-management/'.$this->request->id)->assertNotFound();
        $this->getJson('/api/support-cases/'.$incident->id)->assertOk()->assertJsonPath('case.module', 'incidents');
        $this->assertSame($before, [$this->request->fresh()->getAttributes(), $incident->fresh()->getAttributes()]);
    }

    public function test_warehouse_incident_needs_no_customer_request_and_reuses_the_existing_source_case(): void
    {
        $this->parcel->update(['order_id' => null]);
        $incident = app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id);
        $this->assertNull($incident->customer_id);
        $this->postJson('/api/incident-management', $this->payload())->assertOk()->assertJsonPath('id', $incident->id)->assertJsonPath('reused', true);
        $this->getJson('/api/incident-management/'.$incident->id)->assertOk()->assertJsonPath('case.related_cases', [])->assertJsonPath('case.investigation.procedure.steps.0.department', 'china_warehouse');
        $this->assertSame(1, SupportCase::where('cn_package_id', $this->parcel->id)->count());
    }

    public function test_ordinary_verification_does_not_create_an_incident_and_explicit_creation_is_idempotent(): void
    {
        $this->postJson('/api/incident-management', $this->payload(['observed_problem' => false]))->assertUnprocessable();
        $this->assertSame(0, SupportCase::where('cn_package_id', $this->parcel->id)->count());
        $data = $this->payload(['support_id' => $this->request->id]);
        $id = $this->postJson('/api/incident-management', $data)->assertCreated()->json('id');
        $this->postJson('/api/incident-management', $data)->assertOk()->assertJsonPath('id', $id);
        $this->assertSame($id, app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id)->id);
        $this->assertSame(1, SupportCase::where('cn_package_id', $this->parcel->id)->count());
        $this->assertSame([$id], app(CaseModuleService::class)->linkedIds($this->request));
    }

    public function test_two_way_links_preserve_separate_owners_and_do_not_auto_close_customer_support(): void
    {
        $incident = app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id);
        $data = ['related_id' => $incident->id];
        $url = '/api/customer-support/'.$this->request->id.'/links';
        $this->postJson($url, $data)->assertOk();
        $this->postJson($url, $data)->assertOk();
        $this->assertSame(1, $this->request->actions()->where('action', 'case_linked')->count());
        $this->assertSame([$this->request->id], app(CaseModuleService::class)->linkedIds($incident));
        $this->getJson('/api/customer-support/'.$this->request->id)->assertOk()->assertJsonPath('case.related_cases.0.url', '/incident-management?case='.$incident->id);
        $this->getJson('/api/incident-management/'.$incident->id)->assertOk()->assertJsonPath('case.related_cases.0.url', '/customer-support?case='.$this->request->id);
        $this->request->update(['status' => 'verifying', 'assigned_to' => $this->actor->id]);
        $this->postJson('/api/customer-support/'.$this->request->id.'/update', ['version' => $this->request->fresh()->version, 'status' => 'resolved', 'result' => 'Customer informed of the result'])->assertUnprocessable();
        $incident->update(['status' => 'resolved', 'result' => 'Verified warehouse result with no remaining obligations']);
        $this->getJson('/api/customer-support/'.$this->request->id)->assertOk()->assertJsonPath('case.status', 'verifying')->assertJsonPath('case.related_cases.0.result', 'Verified warehouse result with no remaining obligations');
        $this->postJson('/api/customer-support/'.$this->request->id.'/update', ['version' => $this->request->fresh()->version, 'status' => 'resolved', 'result' => 'Customer informed of the verified warehouse result'])->assertOk();
        $this->assertNull($incident->fresh()->assigned_to);
    }

    public function test_unrelated_or_unreadable_incidents_cannot_be_linked_or_leak_work_results(): void
    {
        $incident = app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id);
        $incident->update(['order_id' => null, 'cn_package_id' => null]);
        $this->postJson('/api/support-cases/'.$this->request->id.'/links', ['related_id' => $incident->id])->assertUnprocessable();
        $incident->update(['order_id' => $this->order->id]);
        app(CaseModuleService::class)->link($this->request, $incident, $this->actor);
        $role = Role::create(['key' => 'qa_mod_cs_'.Str::random(10), 'name' => 'QA CS only', 'permissions' => ['support_cases.read', 'support_cases.support.read', 'support_cases.update']]);
        $agent = User::factory()->create(['role_id' => $role->id, 'status' => 'active', 'department' => 'customer_service']);
        $this->actingAs($agent, 'api')->getJson('/api/incident-management/'.$incident->id)->assertNotFound();
        $this->getJson('/api/customer-support/'.$this->request->id)->assertOk()->assertJsonPath('case.related_cases', []);
        $this->postJson('/api/support-cases/'.$this->request->id.'/links', ['related_id' => $incident->id])->assertNotFound();
    }

    public function test_operational_incident_uses_operations_not_cskh_and_stays_out_of_customer_workspace(): void
    {
        $id = $this->postJson('/api/incident-management', $this->payload(['type' => 'support', 'department' => 'operations', 'category' => 'transport_loss', 'order_id' => $this->order->id, 'package_id' => null]))->assertCreated()->json('id');
        $this->getJson('/api/incident-management/'.$id)->assertOk()->assertJsonPath('case.investigation.procedure.steps.0.department', 'operations')->assertJsonPath('case.investigation.procedure.steps.1.kind', 'partner_claim');
        $this->assertNotContains($id, $this->getJson('/api/customer-support')->assertOk()->json('data.*.id'));
        $this->getJson('/api/support-cases/'.$id)->assertOk();
    }

    public function test_linked_verified_work_is_reused_without_copying_or_auto_changing_request(): void
    {
        $incident = app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id);
        $this->request->update(['type' => 'cancel', 'status' => 'verifying', 'assigned_to' => $this->actor->id]);
        app(CaseModuleService::class)->link($this->request, $incident, $this->actor);
        $evidence = $incident->attachments()->create(['path' => 'qa/modules.pdf', 'name' => 'verification.pdf', 'mime' => 'application/pdf', 'size' => 50, 'internal' => true]);
        CaseWorkItem::create(['support_case_id' => $incident->id, 'created_by' => $this->actor->id, 'kind' => 'warehouse_verification', 'department' => 'china_warehouse', 'title' => 'Verified label and location', 'status' => 'completed', 'required' => true, 'result' => 'Actual location verified with warehouse evidence', 'evidence_attachment_id' => $evidence->id, 'idempotency_key' => (string) Str::uuid()]);
        $this->assertTrue(app(CaseProcedureService::class)->verificationComplete($this->request, 'dispatched') === false); // Shop still required.
        $this->getJson('/api/customer-support/'.$this->request->id)->assertOk()->assertJsonPath('case.related_cases.0.work_items.0.result', 'Actual location verified with warehouse evidence');
        $this->assertSame(0, $this->request->workItems()->count());
        $this->assertSame('verifying', $this->request->fresh()->status);
    }

    public function test_message_evidence_is_bound_to_action_private_public_scope_and_retry(): void
    {
        $private = $this->request->attachments()->create(['path' => 'qa/internal.pdf', 'name' => 'internal.pdf', 'mime' => 'application/pdf', 'size' => 10, 'internal' => true]);
        $public = $this->request->attachments()->create(['path' => 'qa/public.pdf', 'name' => 'public.pdf', 'mime' => 'application/pdf', 'size' => 10, 'internal' => false]);
        $url = '/api/customer-support/'.$this->request->id.'/messages';
        $payload = ['body' => 'Verified result and source attachment', 'internal' => false, 'idempotency_key' => (string) Str::uuid(), 'evidence_attachment_ids' => [$private->id]];
        $this->postJson($url, $payload)->assertUnprocessable();
        $payload['evidence_attachment_ids'] = [$public->id];
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame(1, $this->request->messages()->count());
        $this->getJson('/api/customer-support/'.$this->request->id)->assertOk()->assertJsonPath('case.messages.0.evidence_attachment_ids', [$public->id]);
        $payload['evidence_attachment_ids'] = [];
        $this->postJson($url, $payload)->assertConflict();
    }

    public function test_linked_case_evidence_is_reused_privately_once_and_not_from_unlinked_case(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('qa/reusable.pdf', "%PDF-1.4\nverified source");
        $incident = app(WarehouseCaseService::class)->sync('cn_warehouse', $this->parcel->id);
        $source = $incident->attachments()->create(['path' => 'qa/reusable.pdf', 'name' => 'verified.pdf', 'mime' => 'application/pdf', 'size' => 25, 'internal' => false]);
        $url = '/api/support-cases/'.$this->request->id.'/linked-evidence';
        $data = ['related_id' => $incident->id, 'attachment_id' => $source->id];
        $this->postJson($url, $data)->assertNotFound();
        app(CaseModuleService::class)->link($this->request, $incident, $this->actor);
        $id = $this->postJson($url, $data)->assertOk()->assertJsonPath('attachment.internal', true)->json('attachment.id');
        $this->postJson($url, $data)->assertOk()->assertJsonPath('attachment.id', $id);
        $this->assertSame(1, $this->request->attachments()->count());
        $this->assertSame($source->path, $this->request->attachments()->first()->path);
        $this->assertFalse($source->fresh()->internal);
    }

    public function test_missing_package_is_created_from_confirmed_receipt_not_a_fake_vietnam_parcel(): void
    {
        $batch = CnBatch::create(['warehouse_id' => $this->parcel->warehouse_id, 'batch_code' => 'QA-MOD-'.Str::random(10), 'status' => 'exporting']);
        $batch->packages()->attach($this->parcel->id);
        $receipt = VnBatchReceipt::withoutEvents(fn () => VnBatchReceipt::create(['cn_batch_id' => $batch->id, 'batch_code' => $batch->batch_code, 'status' => 'checking', 'total_expected_packages' => 1, 'total_missing_packages' => 1]));
        $payload = ['type' => 'vn_warehouse', 'category' => 'missing_package', 'receipt_id' => $receipt->id, 'support_id' => $this->request->id, 'observed_problem' => true];
        $this->postJson('/api/incident-management', $payload)->assertUnprocessable();
        $this->assertSame(0, SupportCase::where('vn_batch_receipt_id', $receipt->id)->count());
        VnBatchReceipt::withoutEvents(fn () => $receipt->update(['status' => 'mismatched']));
        $id = $this->postJson('/api/incident-management', $payload)->assertCreated()->json('id');
        $this->postJson('/api/incident-management', $payload)->assertOk()->assertJsonPath('id', $id);
        $this->assertNull(SupportCase::findOrFail($id)->vn_package_id);
        $this->assertSame(1, SupportCase::where('vn_batch_receipt_id', $receipt->id)->count());
    }
}
