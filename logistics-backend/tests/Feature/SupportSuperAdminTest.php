<?php

namespace Tests\Feature;

use App\Models\{AuditLog, CaseResolution, CaseWorkItem, Customer, Order, Role, SupportCase, User};
use App\Services\Auth\PermissionService;
use App\Services\Support\{CaseHandlingService, SupportCaseService, SupportQaContext, SupportWorkAccess};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportSuperAdminTest extends TestCase
{
    use DatabaseTransactions;
    private User $admin;
    private User $buyer;
    private User $warehouse;
    private SupportCase $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        config(['support_center.qa_simulation_enabled' => true]);
        $key = Str::lower(Str::random(12));
        foreach (['admin' => ['all'], 'buyer' => ['support_cases.read', 'support_cases.update', 'support_cases.support.read', 'support_cases.cancel.read'], 'warehouse' => ['support_cases.read', 'support_cases.update', 'support_cases.vn_warehouse.read']] as $name => $permissions) {
            $role = Role::create(['key' => 'qa_super_'.$name.'_'.$key, 'name' => 'QA '.$name, 'permissions' => $permissions]);
            $this->$name = User::factory()->create(['role_id' => $role->id, 'department' => ['admin' => 'operations', 'buyer' => 'sales', 'warehouse' => 'vietnam_warehouse'][$name], 'status' => 'active']);
        }
        $customer = Customer::create(['code' => 'QA-SUPER-'.$key, 'name' => 'QA isolated superuser', 'phone' => '0900000000', 'email' => $key.'@example.test', 'status' => 'active']);
        $order = Order::create(['customer_id' => $customer->id, 'order_code' => 'QA-SUPER-'.$key, 'status' => 'pending', 'total_amount' => 0]);
        $this->case = app(SupportCaseService::class)->create(['type' => 'cancel', 'category' => 'cancel', 'title' => 'QA cancel with one authenticated Admin', 'description' => 'QA test only. No real source or financial writes.', 'order_id' => $order->id, 'idempotency_key' => (string) Str::uuid()], $this->admin, $customer->id, null);
        app(SupportCaseService::class)->claim($this->case, ['version' => 1], $this->admin);
        $this->case->refresh();
    }

    private function work(string $department = 'sales', ?int $parent = null): CaseWorkItem
    {
        return app(CaseHandlingService::class)->work($this->case, ['department' => $department, 'kind' => match ($department) { 'sales' => 'shop_verification', 'accounting' => 'financial_verification', 'operations' => 'partner_claim', 'customer_service' => 'customer_verification', default => 'warehouse_verification' }, 'title' => 'QA '.$department.' verification', 'assignment_mode' => 'queue', 'idempotency_key' => (string) Str::uuid()], $this->admin, parentId: $parent);
    }

    private function claim(CaseWorkItem $work, ?User $actor = null): void
    {
        $this->actingAs($actor ?? $this->admin, 'api')->postJson('/api/support-cases/my-work/'.$work->id.'/claim', ['version' => $work->fresh()->version])->assertOk();
        $work->refresh();
    }

    private function complete(CaseWorkItem $work): void
    {
        $file = $this->case->attachments()->create(['path' => 'qa/superuser-proof.pdf', 'name' => 'QA proof.pdf', 'mime' => 'application/pdf', 'size' => 20, 'internal' => true, 'user_id' => $this->admin->id]);
        $this->postJson('/api/support-cases/my-work/'.$work->id.'/update', ['version' => $work->fresh()->version, 'status' => 'completed', 'result' => 'QA verified conditions, source remains unchanged.', 'evidence_attachment_id' => $file->id, 'report' => ['performed_work' => 'QA cross department verification']])->assertOk();
        $work->refresh();
    }

    public static function departments(): array
    {
        return array_map(fn ($d) => [$d], ['sales', 'vietnam_warehouse', 'china_warehouse', 'operations', 'accounting', 'customer_service']);
    }

    #[DataProvider('departments')]
    public function test_super_admin_sees_claims_and_completes_each_native_department(string $department): void
    {
        $work = $this->work($department);
        $this->actingAs($this->admin, 'api')->getJson('/api/support-cases/my-work?scope=all&department='.$department.'&case='.$this->case->code)->assertOk()->assertJsonPath('data.0.id', $work->id);
        $this->claim($work);
        $this->complete($work);
        $this->assertSame($this->admin->id, $work->assigned_to);
        $this->assertSame('operations', $this->admin->fresh()->department);
        $event = $this->case->actions()->where('action', 'work_updated')->where('data->work_id', $work->id)->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, $event->user_id);
        $this->assertSame($this->admin->id, $event->data['completed_by']);
        $this->getJson('/api/support-cases/my-work?scope=all&status=completed&case='.$this->case->code)->assertOk()->assertJsonPath('data.0.id', $work->id);
    }

    public function test_native_staff_cannot_escape_scope_or_enable_qa(): void
    {
        $sales = $this->work(); $vn = $this->work('vietnam_warehouse'); $finance = $this->work('accounting');
        $this->actingAs($this->buyer, 'api')->getJson('/api/support-cases/my-work?scope=queue&case='.$this->case->code)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sales->id);
        $this->getJson('/api/support-cases/my-work?scope=all')->assertForbidden();
        $this->getJson('/api/support-cases/my-work/'.$finance->id)->assertNotFound();
        $this->getJson('/api/support-cases/my-work?scope=queue&department=accounting')->assertOk()->assertJsonCount(0, 'data');
        $this->withHeader('X-Support-QA-Context', 'accounting')->getJson('/api/support-cases/my-work?scope=all')->assertForbidden();
        $this->flushHeaders();
        $this->actingAs($this->warehouse, 'api')->getJson('/api/support-cases/my-work?scope=queue&case='.$this->case->code)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $vn->id);
        $this->getJson('/api/support-cases/my-work/'.$sales->id)->assertNotFound();
    }

    public function test_all_work_is_separate_from_mine_and_native_queue_and_covers_closed_and_rejected(): void
    {
        $sales = $this->work(); $ops = $this->work('operations');
        $this->actingAs($this->admin, 'api')->getJson('/api/support-cases/my-work?scope=mine&case='.$this->case->code)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/support-cases/my-work?scope=queue&case='.$this->case->code)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ops->id);
        $this->claim($sales);
        $this->getJson('/api/support-cases/my-work?scope=mine&case='.$this->case->code)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sales->id);
        $ops->update(['status' => 'rejected']); $this->case->update(['status' => 'closed']);
        $this->getJson('/api/support-cases/my-work?scope=all&case='.$this->case->code.'&status=rejected')->assertOk()->assertJsonPath('data.0.id', $ops->id);
        $this->postJson('/api/support-cases/my-work/'.$ops->id.'/claim', ['version' => $ops->version])->assertUnprocessable();
    }

    public function test_admin_cannot_steal_claim_but_can_explicitly_transfer_with_audit(): void
    {
        $work = $this->work(); $this->claim($work, $this->buyer);
        $this->actingAs($this->admin, 'api')->postJson('/api/support-cases/my-work/'.$work->id.'/claim', ['version' => $work->version])->assertUnprocessable();
        $this->postJson('/api/support-cases/my-work/'.$work->id.'/update', ['version' => $work->version, 'status' => 'verifying', 'result' => 'Unauthorized takeover'])->assertForbidden();
        $url = '/api/support-cases/my-work/'.$work->id.'/transfer';
        $this->postJson($url, ['version' => $work->version, 'assigned_to' => $this->admin->id])->assertUnprocessable();
        $this->postJson($url, ['version' => $work->version, 'assigned_to' => $this->admin->id, 'transfer_reason' => 'QA Admin explicit reassignment'])->assertOk();
        $work->refresh(); $this->claim($work);
        $this->assertSame($this->admin->id, $work->assigned_to);
        $audit = AuditLog::where('entity_id', $this->case->id)->where('action', 'support_case.work_updated')->latest('id')->firstOrFail();
        $this->assertSame('QA Admin explicit reassignment', $audit->after_data['override_reason']);
        $this->assertSame($this->buyer->id, $audit->before_data['assigned_to']);
    }

    public function test_one_admin_parent_child_proposal_and_explicit_simulated_decision_keep_real_guards(): void
    {
        $department = $this->admin->department;
        $role = $this->admin->role_id;
        $parent = $this->work();
        $this->actingAs($this->admin, 'api')->withHeader('X-Support-QA-Context', 'sales'); $this->claim($parent);
        $child = $this->postJson('/api/support-cases/my-work/'.$parent->id.'/cooperate', ['department' => 'vietnam_warehouse', 'kind' => 'warehouse_verification', 'title' => 'QA child requested by same Admin', 'assignment_mode' => 'queue', 'idempotency_key' => (string) Str::uuid()])->assertOk()->json('work_id');
        $child = CaseWorkItem::findOrFail($child);
        $this->withHeader('X-Support-QA-Context', 'vietnam_warehouse'); $this->claim($child); $this->complete($child);
        $this->assertSame('verifying', $parent->fresh()->status);
        $this->withHeader('X-Support-QA-Context', 'sales'); $this->complete($parent);
        $returned = $this->case->actions()->where('action', 'work_result_returned')->where('data->work_id', $child->id)->firstOrFail();
        // The same person is requester and performer: show the result without a redundant self-notification.
        $this->assertSame($parent->id, $returned->data['parent_work_id']);
        $this->assertSame($this->admin->id, $returned->user_id);
        $this->assertSame($child->id, $this->getJson('/api/support-cases/my-work/'.$parent->id)->assertOk()->json('children.0.id'));
        $this->withHeader('X-Support-QA-Context', 'customer_service');
        $resolution = app(CaseHandlingService::class)->resolution($this->case, ['action' => 'propose', 'version' => 0, 'root_cause' => 'customer_request', 'responsible_party' => 'customer', 'plan' => 'cancel', 'findings' => 'QA cancel proposal following all independent verification.', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $parent->evidence_attachment_id], $this->admin);
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution', ['action' => 'approve', 'version' => $resolution->version])->assertUnprocessable(); // Real self approval now requires a reason; this simulation leaves it unapproved.
        $this->withHeader('X-Support-QA-Context', 'approval_manager');
        $url = '/api/support-cases/'.$this->case->id.'/qa-simulation';
        $fingerprint = $this->getJson($url)->assertOk()->json('fingerprint');
        $counts = [DB::table('customer_balance_ledgers')->count(), DB::table('payment_transactions')->count()];
        foreach (['approve', 'execute', 'conclude'] as $decision) {
            $body = ['decision' => $decision, 'fingerprint' => $fingerprint, 'reason' => 'QA simulation only, no source or ledger execution.', 'idempotency_key' => (string) Str::uuid()];
            $this->postJson($url, $body)->assertOk()->assertJsonPath('ledger_written', false);
            $this->postJson($url, $body)->assertOk();
        }
        $this->getJson($url)->assertOk()->assertJsonPath('stage', 'conclude')->assertJsonCount(3, 'events');
        $this->assertNull($resolution->fresh()->approved_by);
        $this->assertSame('pending', $this->case->order->fresh()->status);
        $this->assertSame('verifying', $this->case->fresh()->status);
        $this->assertSame($counts, [DB::table('customer_balance_ledgers')->count(), DB::table('payment_transactions')->count()]);
        $this->assertSame($role, $this->admin->fresh()->role_id); $this->assertSame($department, $this->admin->fresh()->department);
        $audit = AuditLog::where('entity_id', $this->case->id)->where('action', 'support_case.work_claimed')->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, $audit->user_id);
        $this->assertTrue($audit->after_data['context']['is_qa_simulation']);
        $this->assertSame('vietnam_warehouse', $audit->after_data['context']['acting_department']);
        $this->assertSame($child->id, $audit->after_data['context']['work_item_id']);
    }

    public function test_qa_context_requires_active_all_permission_flag_safe_environment_and_physical_database(): void
    {
        $this->actingAs($this->admin, 'api')->getJson('/api/support-cases/work-context')->assertOk()->assertJsonPath('qa_enabled', true);
        config(['support_center.qa_simulation_enabled' => false]);
        $this->getJson('/api/support-cases/work-context')->assertOk()->assertJsonPath('qa_enabled', false);
        $this->withHeader('X-Support-QA-Context', 'sales')->getJson('/api/support-cases/my-work?scope=all')->assertForbidden();
        $this->flushHeaders(); config(['support_center.qa_simulation_enabled' => true]);
        $this->app->instance('env', 'production');
        $this->getJson('/api/support-cases/work-context')->assertOk()->assertJsonPath('qa_enabled', false);
        $this->getJson('/api/support-cases/'.$this->case->id.'/qa-simulation')->assertForbidden();
        $this->app->instance('env', 'testing'); config(['database.connections.mysql.port' => 3310]);
        $this->assertFalse(app(SupportQaContext::class)->available($this->admin));
        config(['database.connections.mysql.port' => 3311]);
    }

    public function test_identity_cannot_be_forged_and_inactive_or_partner_role_is_not_super_admin(): void
    {
        $permissions = app(PermissionService::class);
        $this->buyer->name = 'admin'; $this->buyer->email = 'admin@example.test';
        $this->assertFalse($permissions->isSuperAdmin($this->buyer));
        $this->assertFalse(app(SupportWorkAccess::class)->canReceive($this->buyer, 'accounting'));
        $this->admin->status = 'inactive'; $this->assertFalse($permissions->isSuperAdmin($this->admin));
        $this->admin->status = 'active'; $this->admin->role->key = 'china_warehouse_partner';
        $this->assertFalse($permissions->isSuperAdmin($this->admin));
        $this->admin->unsetRelation('role'); $work = $this->work();
        $this->actingAs($this->admin, 'api')->postJson('/api/support-cases/my-work/'.$work->id.'/claim', ['version' => 1, 'actor_user_id' => $this->buyer->id])->assertUnprocessable();
        $this->assertNull($work->fresh()->assigned_to);
    }

    public function test_global_work_view_permission_does_not_grant_super_admin_or_financial_evidence(): void
    {
        $role = Role::create(['key' => 'qa_global_view_'.Str::random(10), 'name' => 'QA global work viewer', 'permissions' => ['support_cases.read', 'support_cases.update', 'support_cases.work.manage_all']]);
        $viewer = User::factory()->create(['role_id' => $role->id, 'department' => 'sales', 'status' => 'active']);
        $work = $this->work('accounting');
        $file = $this->case->attachments()->create(['path' => 'qa/financial-private.pdf', 'name' => 'private-finance.pdf', 'mime' => 'application/pdf', 'size' => 20, 'internal' => true, 'user_id' => $this->admin->id]);
        $work->update(['evidence_attachment_id' => $file->id, 'result' => 'Private financial result']);
        $this->actingAs($viewer, 'api')->getJson('/api/support-cases/my-work?scope=all&case='.$this->case->code)->assertOk()->assertJsonPath('data.0.id', $work->id);
        $this->getJson('/api/support-cases/my-work/'.$work->id)->assertOk()->assertJsonPath('work.result', null)->assertJsonPath('work.evidence_attachment_id', null)->assertJsonCount(0, 'cooperation_context.attachments');
        $this->getJson('/api/support-cases/my-work/'.$work->id.'/evidence')->assertForbidden();
        $this->postJson('/api/support-cases/my-work/'.$work->id.'/claim', ['version' => $work->version])->assertForbidden();
        $this->assertFalse(app(PermissionService::class)->isSuperAdmin($viewer));
    }

    public function test_qa_simulation_rejects_missing_proposal_invalid_state_stale_data_and_forgery(): void
    {
        $this->actingAs($this->admin, 'api')->withHeader('X-Support-QA-Context', 'approval_manager');
        $url = '/api/support-cases/'.$this->case->id.'/qa-simulation';
        $fingerprint = $this->getJson($url)->assertOk()->json('fingerprint');
        $body = ['decision' => 'approve', 'fingerprint' => $fingerprint, 'reason' => 'QA test requires a valid proposal', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($url, $body)->assertUnprocessable();
        $this->postJson($url, [...$body, 'actor_user_id' => $this->buyer->id])->assertUnprocessable();
        $this->case->increment('version');
        $this->postJson($url, $body)->assertConflict();
        $this->assertSame(0, $this->case->actions()->where('action', 'qa_simulation')->count());
        $this->assertSame(0, CaseResolution::where('support_case_id', $this->case->id)->count());
    }
}
