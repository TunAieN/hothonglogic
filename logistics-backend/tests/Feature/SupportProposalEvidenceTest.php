<?php

namespace Tests\Feature;

use App\Models\{CaseResolution, CaseWorkItem, Customer, CustomerAccount, Order, Role, SupportCase, User};
use App\Services\Support\{SupportCaseService, SupportProposal};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportProposalEvidenceTest extends TestCase
{
    use DatabaseTransactions;
    private User $admin;
    private User $approver;
    private User $denied;
    private SupportCase $case;
    private CustomerAccount $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        Storage::fake('local');
        $key=Str::random(12);
        $role=Role::create(['key'=>'qa_proposal_'.$key,'name'=>'QA proposal '.$key,'permissions'=>['all']]);
        $this->admin=User::factory()->create(['role_id'=>$role->id,'department'=>'customer_service','status'=>'active']);
        $this->approver=User::factory()->create(['role_id'=>$role->id,'department'=>'customer_service','status'=>'active']);
        $limited=Role::create(['key'=>'qa_proposal_denied_'.$key,'name'=>'QA proposal denied '.$key,'permissions'=>['support_cases.read']]);
        $this->denied=User::factory()->create(['role_id'=>$limited->id,'department'=>'sales','status'=>'active']);
        $c=Customer::create(['code'=>'QA-PE-'.$key,'name'=>'QA proposal evidence','phone'=>'0900000000','status'=>'active']);
        $this->customer=CustomerAccount::create(['customer_id'=>$c->id,'email'=>$key.'@example.test','phone_e164'=>'+849'.random_int(10000000,99999999),'password'=>Str::random(24),'status'=>'active']);
        $o=Order::create(['customer_id'=>$c->id,'order_code'=>'QA-PE-'.$key,'status'=>'deposited','total_amount'=>0]);
        $this->case=app(SupportCaseService::class)->create(['type'=>'cancel','category'=>'cancel','title'=>'QA proposal source comparison','description'=>'QA voluntary customer request, no automatic fault or refund.','order_id'=>$o->id,'idempotency_key'=>(string)Str::uuid()],$this->admin,$c->id,null);
        app(SupportCaseService::class)->claim($this->case,['version'=>1],$this->admin);$this->case->refresh();
        $this->actingAs($this->admin,'api');
    }

    private function proof(): int
    {
        return $this->post('/api/support-cases/'.$this->case->id.'/attachments',['files'=>[UploadedFile::fake()->image('QA-proof.png',40,30)],'internal'=>true,'evidence_category'=>'shop'])->assertCreated()->json('attachments.0.id');
    }
    private function proposal(int $file): array
    {
        return ['action'=>'propose','version'=>0,'root_cause'=>'customer_request','responsible_party'=>'unknown','plan'=>'cancel','findings'=>'QA referenced completed verification and typed source. No arbitrary refund amount.','compensation_limit_vnd'=>0,'evidence_attachment_id'=>$file,'idempotency_key'=>(string)Str::uuid()];
    }
    private function work(int $file,string $result,array $details=[]): CaseWorkItem
    {
        return $this->case->workItems()->create(['idempotency_key'=>(string)Str::uuid(),'created_by'=>$this->admin->id,'assigned_to'=>$this->admin->id,'department'=>'sales','kind'=>'shop_verification','title'=>'QA independent verification','status'=>'completed','result'=>$result,'evidence_attachment_id'=>$file,'details'=>$details]);
    }

    public function test_server_draft_is_private_persistent_and_not_a_decision(): void
    {
        $source=$this->case->order->getAttributes();$case=$this->case->getAttributes();
        $input=['action'=>'draft','draft_version'=>0,'idempotency_key'=>(string)Str::uuid(),'values'=>['handling_direction'=>'cancel_refund','root_cause'=>'customer_request','responsible_party'=>'unknown','findings'=>'QA private draft kept across refresh']];
        $v=$this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$input)->assertOk()->json('draft.draft_version');
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$input)->assertOk()->assertJsonPath('draft.draft_version',$v);
        $this->getJson('/api/customer-support/'.$this->case->id)->assertOk()->assertJsonPath('case.proposal.draft.values.findings',$input['values']['findings']);
        $this->actingAs($this->approver,'api')->getJson('/api/customer-support/'.$this->case->id)->assertOk()->assertJsonPath('case.proposal.draft',null)->assertDontSee($input['values']['findings']);
        $this->assertSame(0,CaseResolution::where('support_case_id',$this->case->id)->count());
        $this->assertSame(0,$this->case->refunds()->count());
        $this->assertSame($source,$this->case->order->fresh()->getAttributes());
        $this->assertSame($case['status'],$this->case->fresh()->status);$this->assertSame($case['version'],$this->case->fresh()->version);
        $this->actingAs($this->admin,'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution',[...$input,'idempotency_key'=>(string)Str::uuid(),'values'=>['findings'=>'QA stale other tab']])->assertConflict();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',[...$input,'draft_version'=>$v,'idempotency_key'=>(string)Str::uuid(),'values'=>['findings'=>'QA legitimate newer draft']])->assertOk();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$input)->assertConflict();
        $this->actingAs($this->denied,'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution',$input)->assertNotFound();
    }

    public function test_proposal_and_approval_retry_once_without_source_or_money_mutation(): void
    {
        $id=$this->proof();$this->work($id,'Đã đối chiếu nguồn: chưa mua hàng tại shop.');$data=$this->proposal($id);$source=$this->case->order->getAttributes();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$data)->assertOk();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$data)->assertOk();
        $this->assertSame(1,$this->case->actions()->where('action','resolution_propose')->count());
        $this->getJson('/api/customer-support/'.$this->case->id)->assertOk()->assertJsonCount(1,'case.attachments.0.used_by');
        $r=CaseResolution::where('support_case_id',$this->case->id)->firstOrFail();$this->assertSame('unknown',$r->responsible_party);$this->assertNull($r->approved_by);
        $approval=['action'=>'approve','version'=>$r->version,'idempotency_key'=>(string)Str::uuid()];
        $this->actingAs($this->approver,'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution',$approval)->assertOk();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$approval)->assertOk();
        $this->assertSame(1,$this->case->actions()->where('action','resolution_approve')->count());
        $this->actingAs($this->admin,'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution',[...$data,'version'=>$r->fresh()->version,'idempotency_key'=>(string)Str::uuid()])->assertConflict();
        $this->assertSame($source,$this->case->order->fresh()->getAttributes());$this->assertSame(0,$this->case->refunds()->count());
    }

    public function test_missing_unknown_and_conflicting_source_block_impact_but_not_drafts(): void
    {
        $file=$this->proof();$a=$this->work($file,'Đơn chưa mua tại shop.');$b=$this->work($file,'Đơn đã mua tại shop.');
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$this->proposal($file))->assertUnprocessable()->assertJsonPath('message',fn($v)=>str_contains($v,'nguồn'));
        $b->update(['details'=>['parent_work_id'=>$a->id,'clarification'=>'QA additional source verification']]);
        $b->update(['result'=>'Đơn chưa mua tại shop, nguồn đã đối chiếu.']);
        $this->assertTrue(app(SupportProposal::class)->context($this->case->fresh(),$this->admin)['can_submit']);
        $this->case->update(['order_id'=>null]);
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$this->proposal($file))->assertUnprocessable();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',['action'=>'draft','draft_version'=>0,'idempotency_key'=>(string)Str::uuid(),'values'=>['findings'=>'QA still can draft despite unknown state']])->assertOk();
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',array_diff_key($this->proposal($file),['evidence_attachment_id'=>true]))->assertUnprocessable();
    }

    public function test_work_evidence_persists_multiple_files_and_rejects_wrong_binding_and_unauthorized_viewers(): void
    {
        $work=$this->case->workItems()->create(['idempotency_key'=>(string)Str::uuid(),'kind'=>'shop_verification','department'=>'sales','title'=>'QA upload source','created_by'=>$this->admin->id,'assigned_to'=>$this->admin->id,'status'=>'verifying','details'=>['claimed_at'=>now()->toISOString()]]);
        $upload=['files'=>[UploadedFile::fake()->image('QA-first.png',30,30),UploadedFile::fake()->image('QA-second.png',40,40)]];
        $result=$this->post('/api/support-cases/my-work/'.$work->id.'/attachments',$upload)->assertCreated();$ids=$result->json('attachments.*.id');
        $this->getJson('/api/support-cases/my-work/'.$work->id)->assertOk()->assertJsonCount(2,'evidence_files')->assertJsonMissingPath('evidence_files.0.path');
        foreach($ids as$id)$this->get('/api/support-cases/my-work/'.$work->id.'/evidence?attachment='.$id)->assertOk()->assertHeader('Content-Type','image/png');
        $other=$this->proof();$this->get('/api/support-cases/my-work/'.$work->id.'/evidence?attachment='.$other)->assertNotFound();
        $this->actingAs($this->denied,'api')->get('/api/support-cases/my-work/'.$work->id.'/evidence?attachment='.$ids[0])->assertNotFound();
        $this->actingAs($this->customer,'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$this->customer->password)])->get('/customer-portal/support-cases/'.$this->case->id.'/attachments/'.$ids[0])->assertNotFound();
        $this->assertTrue($result->json('attachments.0.internal'));$this->assertNotEmpty($result->json('attachments.0.created_at'));$this->assertNotEmpty($result->json('attachments.0.uploaded_by'));
    }

    public function test_upload_retry_does_not_duplicate_bytes_and_invalid_files_and_missing_objects_are_safe(): void
    {
        $file=UploadedFile::fake()->image('QA-retry.png',20,20);$payload=['files'=>[$file],'internal'=>true];$url='/api/support-cases/'.$this->case->id.'/attachments';
        $first=$this->post($url,$payload)->assertCreated()->json('attachments.0.id');$this->post($url,$payload)->assertCreated()->assertJsonPath('attachments.0.id',$first);
        $this->withHeader('Accept','application/json')->post($url,['files'=>[UploadedFile::fake()->create('evil.svg',1,'image/svg+xml')]])->assertUnprocessable();
        $this->withHeader('Accept','application/json')->post($url,['files'=>[UploadedFile::fake()->image('large.png')->size(6000)]])->assertUnprocessable();
        $financial=$this->post($url,['files'=>[UploadedFile::fake()->image('QA-finance.png',20,20)],'internal'=>true,'evidence_category'=>'payment'])->assertCreated()->json('attachments.0.id');
        $target=app(SupportCaseService::class)->create(['type'=>'support','category'=>'consultation','title'=>'QA linked source','description'=>'QA evidence reuse security','idempotency_key'=>(string)Str::uuid()],$this->admin,$this->case->customer_id,null);
        app(SupportCaseService::class)->record($target,'case_linked',['related_id'=>$this->case->id],$this->admin->id,null,true);
        $linked=app(\App\Services\Support\CaseEvidenceService::class)->linkCase($target,$this->case->id,$financial,$this->admin);
        $this->assertContains($linked->id,app(\App\Services\Support\CaseEvidenceService::class)->financialIds($target));
        $this->assertSame($this->case->attachments()->findOrFail($financial)->path,$linked->path);$this->assertTrue($linked->internal);
        $a=$this->case->attachments()->findOrFail($first);Storage::disk('local')->delete($a->path);
        $this->getJson('/api/support-cases/'.$this->case->id.'/attachments/'.$first)->assertNotFound()->assertDontSee($a->path);
    }
}
