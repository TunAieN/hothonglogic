<?php

namespace Tests\Feature;

use App\Models\{Customer, Order, Role, User, SupportCase, CaseWorkItem};
use App\Services\Support\{SupportCaseService, CaseHandlingService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportFlexibleWorkTest extends TestCase
{
    use DatabaseTransactions;
    private User $cskh;
    private User $buyer;
    private User $warehouse;
    private SupportCase $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $suffix = Str::lower(Str::random(10));
        $customer = Customer::create(['code'=>'QA-FLEX-'.$suffix,'name'=>'QA flexible work','phone'=>'0900000000','email'=>$suffix.'@example.test','status'=>'active']);
        $order = Order::create(['customer_id'=>$customer->id,'order_code'=>'QA-FLEX-'.$suffix,'status'=>'pending','total_amount'=>0]);
        $base = ['support_cases.read','support_cases.update','support_cases.support.read','support_cases.cancel.read'];
        foreach (['cskh'=>'customer_service','buyer'=>'sales','warehouse'=>'vietnam_warehouse'] as $key=>$department) {
            $role = Role::create(['key'=>'qa_flex_'.$key.'_'.$suffix,'name'=>'QA '.$key.' '.$suffix,'permissions'=>[...$base,...($key==='warehouse'?['support_cases.vn_warehouse.read']:[])]]);
            $this->$key = User::factory()->create(['role_id'=>$role->id,'department'=>$department,'status'=>'active']);
        }
        $this->case = app(SupportCaseService::class)->create(['type'=>'support','category'=>'consultation','title'=>'QA flexible coordination','description'=>'QA independent tasks, no financial operation.','order_id'=>$order->id,'idempotency_key'=>(string)Str::uuid()],$this->cskh,$customer->id,null);
    }

    public function test_customer_case_tabs_use_case_owner_without_creating_fake_work(): void
    {
        $this->actingAs($this->cskh, 'api');
        $q = '&q='.$this->case->code;
        $this->getJson('/api/customer-support?case_scope=unassigned'.$q)->assertOk()->assertJsonPath('data.0.id', $this->case->id);
        $this->getJson('/api/customer-support?case_scope=mine'.$q)->assertOk()->assertJsonCount(0, 'data');
        $source = $this->case->order->getAttributes();
        $this->postJson('/api/customer-support/'.$this->case->id.'/claim', ['version' => 1])->assertOk();
        $this->getJson('/api/customer-support?case_scope=mine'.$q)->assertOk()->assertJsonPath('data.0.id', $this->case->id)->assertJsonPath('data.0.pending_work_count', 0);
        $this->getJson('/api/customer-support?case_scope=unassigned'.$q)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/support-cases/my-work?scope=mine&case='.$this->case->code)->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, $this->case->workItems()->count());
        $this->assertSame($source, $this->case->order->fresh()->getAttributes());
        $this->actingAs($this->buyer, 'api')->getJson('/api/customer-support?case_scope=mine&assigned_to='.$this->cskh->id.$q)->assertOk()->assertJsonCount(0, 'data');
        $this->case->update(['status' => 'closed']);
        $this->actingAs($this->cskh, 'api')->getJson('/api/customer-support?case_scope=resolved'.$q)->assertOk()->assertJsonPath('data.0.id', $this->case->id);
    }

    public function test_work_queue_and_mine_stay_separate_from_case_owner_and_return_results(): void
    {
        $this->claim();
        $work = $this->task('sales');
        $warehouse = $this->task('vietnam_warehouse');
        $url = '/api/support-cases/my-work?case='.$this->case->code;
        $this->actingAs($this->buyer, 'api')->getJson($url.'&scope=queue')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $work->id);
        $this->getJson($url.'&scope=all')->assertForbidden();
        $this->receive($work, $this->buyer);
        $this->getJson($url.'&scope=mine')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('stats.mine', 1);
        $this->getJson('/api/support-cases/my-work?scope=mine&case='.$this->case->id.'&search=CV-'.$work->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $work->id);
        $file = $this->case->attachments()->create(['path' => 'qa/proof.pdf', 'name' => 'QA proof', 'mime' => 'application/pdf', 'size' => 20, 'internal' => true, 'user_id' => $this->buyer->id]);
        $this->postJson('/api/support-cases/my-work/'.$work->id.'/update', ['version' => $work->version, 'status' => 'completed', 'result' => 'QA source verified, no automatic cancellation or money movement.', 'evidence_attachment_id' => $file->id])->assertOk();
        $this->assertSame($this->cskh->id, $this->case->fresh()->assigned_to);
        $this->assertSame('verifying', $this->case->fresh()->status);
        $this->assertSame('pending', $warehouse->fresh()->status);
        $this->assertSame('completed', $work->fresh()->status);
        $this->actingAs($this->cskh, 'api')->getJson('/api/customer-support?case_scope=mine&q='.$this->case->code)->assertOk()->assertJsonPath('data.0.pending_work_count', 1);
        $this->getJson('/api/customer-support/'.$this->case->id)->assertOk()->assertJsonPath('case.assignee.id', $this->cskh->id);
    }

    private function claim(): void
    {
        app(SupportCaseService::class)->claim($this->case,['version'=>1],$this->cskh);
        $this->case->refresh();
    }

    private function task(string $department, ?int $parent = null, ?User $actor = null, ?string $key = null): CaseWorkItem
    {
        return app(CaseHandlingService::class)->work($this->case,['kind'=>$department==='sales'?'shop_verification':'warehouse_verification','department'=>$department,'assignment_mode'=>'queue','title'=>'QA verify independent source','details'=>['reason'=>'QA evidence needed'],'idempotency_key'=>$key??(string)Str::uuid()],$actor??$this->cskh,parentId:$parent);
    }

    private function receive(CaseWorkItem $work, User $actor): void
    {
        $this->actingAs($actor,'api')->postJson('/api/support-cases/my-work/'.$work->id.'/claim',['version'=>$work->version])->assertOk();
        $work->refresh();
    }

    public function test_authenticated_self_claim_read_only_and_spoof_rejection(): void
    {
        $this->actingAs($this->cskh,'api')->getJson('/api/customer-support/'.$this->case->id)->assertOk();
        $this->assertNull($this->case->fresh()->assigned_to);
        $this->postJson('/api/customer-support/'.$this->case->id.'/claim',['version'=>1,'assigned_to'=>$this->buyer->id])->assertUnprocessable();
        $this->postJson('/api/customer-support/'.$this->case->id.'/claim',['version'=>1])->assertOk();
        $this->actingAs($this->buyer,'api')->getJson('/api/customer-support/'.$this->case->id)->assertOk();
        $this->assertSame($this->cskh->id,$this->case->fresh()->assigned_to);
        $this->assertSame($this->cskh->id,$this->case->actions()->where('action','case_claimed')->first()->user_id);
        $this->assertDatabaseHas('case_actions',['support_case_id'=>$this->case->id,'action'=>'status_changed','internal'=>false]);
    }

    public function test_super_admin_in_another_department_can_claim_customer_case(): void
    {
        $role=Role::create(['key'=>'qa_all_'.Str::random(8),'name'=>'QA all','permissions'=>['all']]);
        $this->buyer->update(['role_id'=>$role->id]);
        $this->actingAs($this->buyer,'api')->postJson('/api/customer-support/'.$this->case->id.'/claim',['version'=>1])->assertOk();
        $this->assertSame($this->buyer->id,$this->case->fresh()->assigned_to);
    }

    public function test_claim_conflict_and_explicit_audited_transfer(): void
    {
        $this->claim();
        $other=User::factory()->create(['role_id'=>$this->cskh->role_id,'department'=>'customer_service','status'=>'active']);
        $this->actingAs($other,'api')->postJson('/api/customer-support/'.$this->case->id.'/claim',['version'=>1])->assertConflict();
        $role=Role::create(['key'=>'qa_mgr_'.Str::random(8),'name'=>'QA manager','permissions'=>['all']]);
        $other->update(['role_id'=>$role->id]);
        $this->actingAs($other->fresh(),'api');
        $this->postJson('/api/customer-support/'.$this->case->id.'/update',['version'=>2,'assigned_to'=>$other->id])->assertUnprocessable();
        $this->postJson('/api/customer-support/'.$this->case->id.'/update',['version'=>2,'assigned_to'=>$other->id,'transfer_reason'=>'QA explicit transfer'])->assertOk();
        $event=$this->case->actions()->where('action','updated')->latest('id')->first();
        $this->assertSame($this->cskh->id,$event->data['before']['assigned_to']);
        $this->assertSame($other->id,$event->data['after']['assigned_to']);
        $this->assertSame('QA explicit transfer',$event->data['transfer_reason']);
    }

    public function test_parallel_jobs_and_idempotency_without_assign_permission(): void
    {
        $this->claim();$key=(string)Str::uuid();
        $buyer=$this->task('sales',key:$key);$warehouse=$this->task('vietnam_warehouse');
        $this->assertSame($buyer->id,$this->task('sales',key:$key)->id);
        $this->assertSame(2,$this->case->workItems()->count());
        $this->assertSame('pending',$warehouse->status);
        $this->assertSame($this->cskh->id,$this->case->fresh()->assigned_to);
    }

    public function test_child_returns_to_requester_and_cskh_without_closing_parent_or_changing_source(): void
    {
        $this->claim();$parent=$this->task('sales');$this->receive($parent,$this->buyer);
        $this->actingAs($this->buyer,'api')->postJson('/api/support-cases/my-work/'.$parent->id.'/cooperate',['kind'=>'warehouse_verification','department'=>'vietnam_warehouse','assignment_mode'=>'queue','title'=>'QA warehouse check for buyer','idempotency_key'=>(string)Str::uuid()])->assertOk();
        $child=$this->case->workItems()->where('details->parent_work_id',$parent->id)->firstOrFail();
        $this->assertSame($this->buyer->id,$child->created_by);$this->receive($child,$this->warehouse);
        $file=$this->case->attachments()->create(['name'=>'QA.png','path'=>'qa/fake-proof','mime'=>'image/png','size'=>1,'internal'=>true,'user_id'=>$this->warehouse->id]);
        $this->actingAs($this->warehouse,'api')->postJson('/api/support-cases/my-work/'.$child->id.'/update',['version'=>$child->version,'status'=>'completed','result'=>'QA warehouse source verified','evidence_attachment_id'=>$file->id])->assertOk();
        $this->assertSame('verifying',$parent->fresh()->status);
        $this->assertContains($child->id,$parent->fresh()->details['returned_child_ids']);
        $event=$this->case->actions()->where('action','work_result_returned')->latest('id')->firstOrFail();
        $this->assertSame($parent->id,$event->data['parent_work_id']);
        foreach ([$this->buyer->id,$this->cskh->id] as $recipient) $this->assertTrue(DB::table('case_staff_notifications')->where('case_action_id',$event->id)->where('user_id',$recipient)->exists());
        $this->assertSame($this->cskh->id,$this->case->fresh()->assigned_to);
        $this->assertSame('pending',$this->case->order->fresh()->status);
    }

    public function test_unclaimed_foreign_work_and_forged_parent_are_rejected(): void
    {
        $this->claim();$parent=$this->task('sales');
        $payload=['kind'=>'warehouse_verification','department'=>'vietnam_warehouse','assignment_mode'=>'queue','title'=>'QA forbidden coordination','idempotency_key'=>(string)Str::uuid()];
        $this->actingAs($this->buyer,'api')->postJson('/api/support-cases/my-work/'.$parent->id.'/cooperate',$payload)->assertForbidden();
        $this->receive($parent,$this->buyer);
        $this->postJson('/api/support-cases/my-work/'.$parent->id.'/cooperate',[...$payload,'parent_work_id'=>$parent->id])->assertUnprocessable();
        $this->actingAs($this->warehouse,'api')->postJson('/api/support-cases/my-work/'.$parent->id.'/cooperate',$payload)->assertNotFound();
    }

    public function test_required_child_blocks_parent_and_closure_but_not_independent_jobs(): void
    {
        $this->claim();$parent=$this->task('sales');$this->receive($parent,$this->buyer);$this->task('vietnam_warehouse',$parent->id,$this->buyer);
        $file=$this->case->attachments()->create(['name'=>'QA.png','path'=>'qa/fake-proof','mime'=>'image/png','size'=>1,'internal'=>true,'user_id'=>$this->buyer->id]);
        $this->actingAs($this->buyer,'api')->postJson('/api/support-cases/my-work/'.$parent->id.'/update',['version'=>$parent->version,'status'=>'completed','result'=>'QA pending child','evidence_attachment_id'=>$file->id])->assertUnprocessable();
        $this->assertSame('pending',$this->task('sales')->status);
        $this->actingAs($this->cskh,'api')->postJson('/api/customer-support/'.$this->case->id.'/update',['version'=>$this->case->fresh()->version,'status'=>'resolved','result'=>'QA should stay open'])->assertUnprocessable();
        $this->assertSame('verifying',$this->case->fresh()->status);
    }

    public function test_warehouse_can_request_buying_without_finishing_its_own_work(): void
    {
        $this->claim();
        $parent=$this->task('vietnam_warehouse');$this->receive($parent,$this->warehouse);
        $payload=['kind'=>'shop_verification','department'=>'sales','assignment_mode'=>'queue','title'=>'QA warehouse asks buyer','idempotency_key'=>(string)Str::uuid()];
        $url='/api/support-cases/my-work/'.$parent->id.'/cooperate';
        $first=$this->actingAs($this->warehouse,'api')->postJson($url,$payload)->assertOk()->json('work_id');
        $this->postJson($url,$payload)->assertOk()->assertJsonPath('work_id',$first);
        $this->assertSame('verifying',$parent->fresh()->status);
        $this->assertSame(1,$this->case->workItems()->where('details->parent_work_id',$parent->id)->count());
        $this->postJson($url,[...$payload,'title'=>'QA changed duplicate'])->assertConflict();
    }

    public function test_accountant_can_request_customer_service_and_cannot_forge_dependency_or_source_execution(): void
    {
        $this->claim();
        $role=Role::create(['key'=>'qa_acct_'.Str::random(8),'name'=>'QA accountant','permissions'=>['support_cases.read','support_cases.update','support_cases.refund.read']]);
        $accountant=User::factory()->create(['role_id'=>$role->id,'department'=>'accounting','status'=>'active']);
        $parent=app(CaseHandlingService::class)->work($this->case,['kind'=>'financial_verification','department'=>'accounting','assignment_mode'=>'queue','title'=>'QA accounting verification','idempotency_key'=>(string)Str::uuid()],$this->cskh);
        $this->receive($parent,$accountant);
        $url='/api/support-cases/my-work/'.$parent->id.'/cooperate';
        $payload=['kind'=>'customer_verification','department'=>'customer_service','assignment_mode'=>'queue','title'=>'QA accounting asks CSKH','idempotency_key'=>(string)Str::uuid()];
        $this->actingAs($accountant,'api')->postJson($url,$payload)->assertOk();
        $this->postJson($url,[...$payload,'idempotency_key'=>(string)Str::uuid(),'details'=>['parent_work_id'=>$parent->id]])->assertUnprocessable();
        $this->postJson($url,[...$payload,'idempotency_key'=>(string)Str::uuid(),'kind'=>'source_update'])->assertUnprocessable();
        $this->assertSame(1,$this->case->workItems()->where('details->parent_work_id',$parent->id)->count());
        $this->assertSame('pending',$this->case->order->fresh()->status);
    }

    public function test_incomplete_result_is_rejected_and_no_incident_or_source_mutation_is_created(): void
    {
        $this->claim();$work=$this->task('sales');$this->receive($work,$this->buyer);
        $this->actingAs($this->buyer,'api')->postJson('/api/support-cases/my-work/'.$work->id.'/update',['version'=>$work->version,'status'=>'completed','result'=>'QA no evidence'])->assertUnprocessable();
        $this->assertSame('verifying',$work->fresh()->status);
        $this->assertFalse(SupportCase::where('order_id',$this->case->order_id)->where('source_key','like','incident:%')->exists());
        $this->assertSame('pending',$this->case->order->fresh()->status);
    }

    public function test_information_case_can_have_no_work_and_resolved_case_can_still_be_closed(): void
    {
        $this->claim();
        $this->actingAs($this->cskh,'api')->postJson('/api/customer-support/'.$this->case->id.'/update',['version'=>$this->case->version,'status'=>'resolved','result'=>'QA explained without coordination'])->assertOk();
        $response=$this->getJson('/api/customer-support/'.$this->case->id)->assertOk();
        $conclusion=collect($response->json('case.investigation.procedure.steps'))->firstWhere('key','conclusion');
        $this->assertTrue($conclusion['can_act']);
        $this->postJson('/api/customer-support/'.$this->case->id.'/update',['version'=>$this->case->fresh()->version,'status'=>'closed','result'=>'QA explanation completed'])->assertOk();
        $this->assertSame(0,$this->case->workItems()->count());
    }
}
