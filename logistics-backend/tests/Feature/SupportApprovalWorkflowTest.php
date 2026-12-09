<?php
namespace Tests\Feature;

use App\Models\{CaseResolution,Customer,CustomerBalanceLedger,Order,PaymentVoucher,PaymentTransaction,Role,SupportCase,User};
use App\Services\Support\{CaseRefundService,SupportApproval,SupportCaseService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportApprovalWorkflowTest extends TestCase
{
 use DatabaseTransactions;
 private array $users;private SupportCase $case;private int $proof;
 protected function setUp():void{
  parent::setUp();$this->assertApprovedMysqlTestConnection();Storage::fake('local');$tag=Str::random(12);$role=Role::create(['key'=>'qa_aw_'.$tag,'name'=>'QA approval','permissions'=>['all']]);
  $this->users=[];foreach(range(0,3)as$i)$this->users[]=User::factory()->create(['role_id'=>$role->id,'status'=>'active','department'=>'customer_service']);
  $c=Customer::create(['code'=>'QA-AW-'.$tag,'name'=>'QA approval workflow','phone'=>'0900000000','status'=>'active']);$o=Order::create(['customer_id'=>$c->id,'order_code'=>'QA-AW-'.$tag,'status'=>'deposited','total_amount'=>0]);
  $this->case=app(SupportCaseService::class)->create(['type'=>'cancel','category'=>'cancel','title'=>'QA request proposal','description'=>'QA isolated source and decision','order_id'=>$o->id,'idempotency_key'=>(string)Str::uuid()],$this->users[0],$c->id,null);app(SupportCaseService::class)->claim($this->case,['version'=>1],$this->users[0]);
  $this->actingAs($this->users[0],'api');$this->proof=$this->post('/api/support-cases/'.$this->case->id.'/attachments',['files'=>[UploadedFile::fake()->image('QA-proposal.png',40,30)],'internal'=>true])->assertCreated()->json('attachments.0.id');
 }
 private function proposal(array $overrides=[]):array{return [...['action'=>'propose','version'=>0,'idempotency_key'=>(string)Str::uuid(),'handling_direction'=>'cancel','root_cause'=>'customer_request','responsible_party'=>'unknown','plan'=>'cancel','findings'=>'QA proposal own observation referencing specialist report.','compensation_limit_vnd'=>0,'evidence_attachment_id'=>$this->proof],...$overrides];}
 private function submit(array $overrides=[]):array{$this->actingAs($this->users[0],'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution',$this->proposal($overrides))->assertOk();return $this->getJson('/api/customer-support/'.$this->case->id)->assertOk()->json('case.approval');}
 private function decision(array $a,string $decision='approve',?User $actor=null,array $override=[]){return $this->actingAs($actor??$this->users[1],'api')->postJson('/api/support-cases/approvals/'.$a['id'].'/decision',[...['version'=>$a['version'],'decision'=>$decision,'note'=>'QA independently checked source and allowed scope.','idempotency_key'=>(string)Str::uuid()],...$override]);}
 private function fund():PaymentTransaction{$o=$this->case->order;$v=PaymentVoucher::create(['voucher_code'=>'QA-AW-'.Str::random(12),'customer_id'=>$this->case->customer_id,'order_id'=>$o->id,'voucher_type'=>'deposit','status'=>'paid','total_amount'=>500000,'paid_amount'=>500000]);return PaymentTransaction::create(['transaction_code'=>'QA-AW-'.Str::random(12),'payment_voucher_id'=>$v->id,'amount'=>500000,'payment_method'=>'bank_transfer','received_at'=>now(),'status'=>'confirmed']);}
 private function ordinaryProposer():void{
  $role=Role::create(['key'=>'qa_ordinary_'.Str::random(10),'name'=>'Admin display label without super rights','permissions'=>['support_cases.read','support_cases.cancel.read','support_cases.update','support_cases.assign','support_cases.approve','support_cases.refund.read','support_cases.work.manage_all']]);$this->users[0]->update(['role_id'=>$role->id]);$this->users[0]->unsetRelation('role');
 }
 public function test_super_admin_self_approval_is_operational_in_production_environment_with_qa_flags_off():void{
  config(['support_center.qa_simulation_enabled'=>false,'support_center.approval_qa_admin_override'=>false]);$this->users[0]->update(['department'=>'administration']);$a=$this->submit();$this->assertFalse($a['qa_override']);$this->assertTrue($a['super_admin_self_approval']);$this->assertTrue($a['can_approve']);
  $env=$this->app['env'];$this->app['env']='production';try{$this->decision($a,actor:$this->users[0])->assertOk()->assertJsonPath('approval.decision.super_admin_self_approval',true)->assertJsonPath('approval.decision.qa_override',false);}finally{$this->app['env']=$env;}
  $event=$this->case->actions()->where('action','resolution_approve')->sole();$this->assertSame('super_admin',$event->data['authorization_basis']);$this->assertSame('proposal',$event->data['approval_scope']);$this->assertSame($this->users[0]->id,$event->user_id);
  $audit=\App\Models\AuditLog::where('entity_id',$this->case->id)->where('action','support_case.resolution_approve')->sole();$this->assertSame($this->users[0]->id,$audit->after_data['context']['super_admin_self_approval']['actor_user_id']);$this->assertFalse($audit->after_data['context']['is_qa_simulation']);$this->assertSame(1,$this->case->workItems()->count());$this->assertSame(0,$this->case->refunds()->count());$this->assertSame('deposited',$this->case->order->fresh()->status);
 }
 public function test_normal_user_cannot_claim_super_admin_or_use_qa_flag_to_self_approve():void{
  $this->ordinaryProposer();$a=$this->submit();$this->assertFalse($a['super_admin_self_approval']);$this->decision($a,actor:$this->users[0],override:['is_super_admin'=>true,'super_admin_self_approval'=>true])->assertForbidden();config(['support_center.qa_simulation_enabled'=>true,'support_center.approval_qa_admin_override'=>true]);$this->decision($a,actor:$this->users[0],override:['qa_override_reason'=>'QA ordinary users cannot claim super rights.'])->assertForbidden();
 }
 public function test_super_admin_self_decision_is_idempotent_and_never_ignores_source_or_final_state():void{
  $a=$this->submit();$key=(string)Str::uuid();$this->decision($a,actor:$this->users[0],override:['idempotency_key'=>$key])->assertOk();$this->decision($a,actor:$this->users[0],override:['idempotency_key'=>$key])->assertOk();$this->assertSame(1,$this->case->actions()->where('action','resolution_approve')->count());$this->assertSame(1,$this->case->workItems()->count());$this->decision($a,'reject',$this->users[0])->assertConflict();
 }
 public function test_super_admin_self_approval_rechecks_source_and_requires_reason():void{
  $a=$this->submit();$this->decision($a,actor:$this->users[0],override:['note'=>'short'])->assertUnprocessable();$this->case->order->update(['status'=>'purchasing']);$this->decision($a,actor:$this->users[0])->assertUnprocessable();$this->assertSame(0,$this->case->workItems()->count());
 }
 public function test_legacy_self_approval_needs_a_reason_and_records_the_same_policy():void{
  $this->submit();$url='/api/support-cases/'.$this->case->id.'/resolution';$this->postJson($url,['action'=>'approve','version'=>1])->assertUnprocessable();$this->postJson($url,['action'=>'approve','version'=>1,'decision_note'=>'Super Admin reviewed own proposal against source.'])->assertOk();$this->assertTrue($this->case->actions()->where('action','resolution_approve')->sole()->data['super_admin_self_approval']);
 }
 public function test_super_admin_self_refund_approval_is_separate_from_execution_and_valid_for_source_closure():void{
  $tx=$this->fund();$a=$this->submit(['handling_direction'=>'cancel_refund']);$this->decision($a,actor:$this->users[0])->assertOk();
  $this->postJson('/api/support-cases/'.$this->case->id.'/refunds',['payment_transaction_id'=>$tx->id,'settlement_method'=>'wallet','source_type'=>'receipt','amount_vnd'=>500000,'deduction_vnd'=>0,'reason'=>'QA operational Super Admin refund policy test','idempotency_key'=>(string)Str::uuid()])->assertCreated();$r=$this->case->refunds()->sole();$url='/api/support-cases/'.$this->case->id.'/refunds/'.$r->id;
  $this->postJson($url,['action'=>'review','note'=>'QA source and eligible total verified.','reviewed_eligible_vnd'=>500000,'basis_attachment_id'=>$this->proof])->assertOk();$this->postJson($url,['action'=>'approve','note'=>'Super Admin approves own financial proposal with a separate decision.'])->assertOk();$this->assertSame(0,CustomerBalanceLedger::where('customer_id',$this->case->customer_id)->count());$this->assertTrue($this->case->actions()->where('action','refund_approve')->sole()->data['super_admin_self_approval']);$this->postJson($url,['action'=>'execute','note'=>'Same financial approver cannot execute.'])->assertForbidden();
  $this->actingAs($this->users[2],'api')->postJson($url,['action'=>'execute','note'=>'Independent executor posts through existing wallet engine.'])->assertOk();$this->postJson($url,['action'=>'execute','note'=>'Retry must not create a second wallet credit.'])->assertOk();$this->actingAs($this->users[0],'api')->postJson($url,['action'=>'reconcile','note'=>'Actual credit and source reconciled by a different executor.'])->assertOk();$this->assertSame(1,CustomerBalanceLedger::where('customer_id',$this->case->customer_id)->count());
  $case=$this->case->fresh();$this->postJson('/api/support-cases/'.$case->id.'/update',['version'=>$case->version,'status'=>'pending_approval'])->assertOk();$case->refresh();$this->postJson('/api/support-cases/'.$case->id.'/cancel-order',['version'=>$case->version,'result'=>'Source closed after audited Super Admin financial approval and actual settlement.'])->assertOk();$this->assertSame('cancelled',$case->order->fresh()->status);
 }
 public function test_self_request_changes_and_rejection_are_real_decisions_not_qa():void{
  $a=$this->submit();$this->decision($a,'request_changes',$this->users[0])->assertOk()->assertJsonPath('approval.decision.super_admin_self_approval',true);$b=$this->submit(['version'=>1,'findings'=>'Source supplement after real request for changes.']);$this->decision($b,'reject',$this->users[0])->assertOk()->assertJsonPath('approval.decision.qa_override',false);$this->assertSame(0,$this->case->workItems()->count());
 }
 public function test_customer_response_redacts_internal_super_admin_self_approval_metadata():void{
  $tx=$this->fund();$this->postJson('/api/support-cases/'.$this->case->id.'/refunds',['payment_transaction_id'=>$tx->id,'settlement_method'=>'wallet','source_type'=>'receipt','amount_vnd'=>500000,'deduction_vnd'=>0,'reason'=>'QA metadata privacy test, no actual credit','idempotency_key'=>(string)Str::uuid()])->assertCreated();$refund=$this->case->refunds()->sole();$url='/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id;
  $this->postJson($url,['action'=>'review','note'=>'QA source verified for approval privacy.','reviewed_eligible_vnd'=>500000,'basis_attachment_id'=>$this->proof])->assertOk();$this->postJson($url,['action'=>'approve','note'=>'Internal Super Admin reason must remain internal.'])->assertOk();
  $account=\App\Models\CustomerAccount::create(['customer_id'=>$this->case->customer_id,'email'=>Str::random(12).'@example.test','phone_e164'=>'+849'.random_int(10000000,99999999),'password'=>Str::random(32),'status'=>'active','email_verified_at'=>now()]);$response=$this->actingAs($account,'customer')->withSession(['customer_password_fingerprint'=>hash('sha256',$account->password)])->getJson('/customer-portal/support-cases/'.$this->case->id)->assertOk();$this->assertStringNotContainsString('self_approval_reason',$response->getContent());$this->assertStringNotContainsString('Internal Super Admin reason',$response->getContent());$this->assertStringNotContainsString('actor_role',$response->getContent());
 }
 public function test_draft_has_no_request_submit_is_single_immutable_request_and_queue_obeys_permissions():void{
  $this->ordinaryProposer();
  $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',['action'=>'draft','values'=>['findings'=>'QA draft'],'draft_version'=>0,'idempotency_key'=>(string)Str::uuid()])->assertOk();$this->assertNull(app(SupportApproval::class)->latest($this->case));
  $payload=$this->proposal();$url='/api/support-cases/'.$this->case->id.'/resolution';$this->postJson($url,$payload)->assertOk();$this->postJson($url,$payload)->assertOk();$a=$this->getJson('/api/customer-support/'.$this->case->id)->json('case.approval');$this->assertSame('pending',$a['status']);$this->assertFalse($a['can_decide']);$this->assertStringContainsString('độc lập',implode(' ',$a['blocked_reasons']));
  $this->postJson($url,[...$payload,'version'=>1,'idempotency_key'=>(string)Str::uuid(),'findings'=>'QA illegal overwrite pending'])->assertConflict();$this->assertSame(1,$this->case->actions()->where('action','resolution_propose')->count());
  $this->actingAs($this->users[1],'api')->getJson('/api/support-cases/approvals?scope=mine&status=pending&search='.$this->case->title)->assertOk()->assertJsonPath('data.0.id',$a['id']);
  $this->decision($a,'approve',$this->users[0])->assertForbidden();
  $limited=Role::create(['key'=>'qa_denied_'.Str::random(8),'name'=>'QA no approval','permissions'=>['support_cases.read','support_cases.cancel.read']]);$outsider=User::factory()->create(['role_id'=>$limited->id,'status'=>'active']);$this->decision($a,'approve',$outsider)->assertForbidden();$this->assertSame(0,$this->case->workItems()->count());
 }
 public function test_approval_dispatches_source_work_once_without_refund_and_never_executes_order():void{
  $a=$this->submit();$key=(string)Str::uuid();$this->decision($a,override:['idempotency_key'=>$key])->assertOk()->assertJsonPath('approval.status','approved');$this->decision($a,override:['idempotency_key'=>$key])->assertOk();
  $this->assertSame(1,$this->case->actions()->where('action','resolution_approve')->count());$this->assertSame(1,$this->case->workItems()->count());$this->assertSame(0,$this->case->workItems()->where('department','accounting')->count());$this->assertSame('deposited',$this->case->order->fresh()->status);$this->assertSame(0,$this->case->refunds()->count());
  $this->decision($a,'reject',$this->users[2])->assertConflict();$this->assertSame('verifying',$this->case->fresh()->status);
 }
 public function test_cancel_refund_direction_without_collected_money_does_not_create_accounting_work():void{
  $a=$this->submit(['handling_direction'=>'cancel_refund']);$this->decision($a)->assertOk();
  $this->assertSame(1,$this->case->workItems()->count());$this->assertSame(0,$this->case->workItems()->where('department','accounting')->count());$this->assertSame(0,$this->case->refunds()->count());
 }
 public function test_approver_without_financial_read_still_routes_actual_receipts_to_accounting_without_disclosure():void{
  $this->fund();$role=Role::create(['key'=>'qa_decision_only_'.Str::random(10),'name'=>'QA decision only','permissions'=>['support_cases.read','support_cases.cancel.read','support_cases.approve']]);$actor=User::factory()->create(['role_id'=>$role->id,'status'=>'active']);
  $a=$this->submit();$this->decision($a,actor:$actor)->assertOk()->assertJsonMissingPath('approval.proposal.compensation_limit_vnd');
  $this->assertSame(1,$this->case->workItems()->where('department','accounting')->count());$this->assertSame(0,$this->case->refunds()->count());
 }
 public function test_changes_and_rejection_preserve_snapshots_and_do_not_create_execution_work():void{
  $a=$this->submit();$this->decision($a,'request_changes',override:['note'=>'short'])->assertUnprocessable();$this->decision($a,'request_changes')->assertOk()->assertJsonPath('approval.status','needs_information');
  $b=$this->submit(['version'=>1,'findings'=>'QA revised proposal with additional independently verified source.']);$this->assertSame(2,$b['version']);$this->assertNotSame($a['id'],$b['id']);
  $old=$this->actingAs($this->users[1],'api')->getJson('/api/support-cases/approvals/'.$a['id'])->assertOk()->json('approval');$this->assertSame($a['proposal']['findings'],$old['proposal']['findings']);
  $this->decision($a)->assertConflict();$this->decision($b,'reject')->assertOk()->assertJsonPath('approval.status','rejected');$this->assertSame(0,$this->case->workItems()->count());$this->assertSame('verifying',$this->case->fresh()->status);
  $this->postJson('/api/support-cases/'.$this->case->id.'/resolution',['action'=>'approve','version'=>2])->assertConflict();
 }
 public function test_source_change_blocks_approval_but_allows_supplementary_decision():void{
  $a=$this->submit();$this->case->order->update(['status'=>'purchasing']);$this->decision($a)->assertUnprocessable();$this->decision($a,'request_changes')->assertOk();$this->assertSame(0,$this->case->workItems()->count());
 }
 public static function refundModes():array{return ['full'=>[500000,0],'partial with verified fees'=>[400000,100000]];}
 #[\PHPUnit\Framework\Attributes\DataProvider('refundModes')]
 public function test_funded_cancellation_dispatches_accounting_and_uses_existing_wallet_then_source_cancellation(int $amount,int $deduction):void{
  $tx=$this->fund();$before=$tx->fresh()->getAttributes();$a=$this->submit(['handling_direction'=>'cancel_refund']);$this->decision($a)->assertOk();$this->assertSame(2,$this->case->workItems()->count());$w=$this->case->workItems()->where('department','accounting')->firstOrFail();$source=$this->case->workItems()->where('department','sales')->firstOrFail();
  $this->actingAs($this->users[3],'api')->postJson('/api/support-cases/my-work/'.$w->id.'/claim',['version'=>$w->version])->assertOk();$w->refresh();$this->postJson('/api/support-cases/my-work/'.$w->id.'/update',['version'=>$w->version,'status'=>'completed','result'=>'QA says refunded but no actual posting yet'])->assertUnprocessable();
  $this->actingAs($this->users[0],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds',['payment_transaction_id'=>$tx->id,'settlement_method'=>'wallet','source_type'=>'receipt','amount_vnd'=>$amount,'deduction_vnd'=>$deduction,'reason'=>'QA refund and fees independently checked against original deposit','idempotency_key'=>(string)Str::uuid()])->assertCreated();$refund=$this->case->refunds()->firstOrFail();
  foreach(['review'=>1,'approve'=>2,'execute'=>3,'reconcile'=>1] as$action=>$actor)$this->actingAs($this->users[$actor],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id,['action'=>$action,'note'=>'QA actual receipt and refund checked independently.','reviewed_eligible_vnd'=>$amount,'basis_attachment_id'=>$this->proof])->assertOk();
  $this->actingAs($this->users[3],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id,['action'=>'execute','note'=>'QA retry must never credit wallet twice.'])->assertOk();
  $this->assertSame(1,CustomerBalanceLedger::where('customer_id',$this->case->customer_id)->where('type','refund')->count());$this->assertSame('completed',$w->fresh()->status);$this->assertSame('pending',$source->fresh()->status);$this->assertSame($before,$tx->fresh()->getAttributes());
  $c=$this->case->fresh();$this->actingAs($this->users[1],'api')->postJson('/api/support-cases/'.$c->id.'/update',['version'=>$c->version,'status'=>'pending_approval'])->assertOk();$c->refresh();$this->postJson('/api/support-cases/'.$c->id.'/cancel-order',['version'=>$c->version,'result'=>'QA source cancellation after approved refund reconciled.'])->assertOk();
  $this->assertSame('cancelled',$c->order->fresh()->status);$this->assertSame('completed',$source->fresh()->status);$this->assertSame('resolved',$c->fresh()->status);
  $c->refresh();$this->postJson('/api/support-cases/'.$c->id.'/update',['version'=>$c->version,'status'=>'closed','result'=>'QA audited source and wallet settlement are completed.'])->assertOk();$this->assertSame('closed',$c->fresh()->status);
 }
 public function test_no_eligible_independent_recipient_is_visible_as_needing_coordination():void{
  $this->ordinaryProposer();
  User::where('id','!=',$this->users[0]->id)->update(['status'=>'inactive']);$a=$this->submit();$this->assertSame('needs_routing',$a['status']);$this->assertSame([],$a['eligible_recipients']);$this->assertFalse($a['can_decide']);
  $this->getJson('/api/support-cases/approvals?scope=all&status=needs_routing&search='.$this->case->title)->assertOk()->assertJsonPath('data.0.id',$a['id']);
 }
 public function test_withdrawal_invalidates_pending_approval_without_source_or_financial_mutation():void{
  $a=$this->submit();$account=\App\Models\CustomerAccount::create(['customer_id'=>$this->case->customer_id,'email'=>Str::random(12).'@example.test','phone_e164'=>'+849'.random_int(10000000,99999999),'password'=>Str::random(32),'status'=>'active']);
  $case=$this->case->fresh();app(\App\Services\Support\SupportWithdrawal::class)->withdraw($case,$account,['version'=>$case->version,'reason'=>'QA no longer requesting support','idempotency_key'=>(string)Str::uuid()]);
  $this->getJson('/api/support-cases/approvals/'.$a['id'])->assertOk()->assertJsonPath('approval.status','cancelled');$this->decision($a)->assertConflict();$this->assertSame('deposited',$case->order->fresh()->status);$this->assertSame(0,$case->refunds()->count());$this->assertSame(0,$case->workItems()->count());
 }
 public function test_changed_source_after_approval_prevents_wallet_posting_and_returns_accounting_to_source_review():void{
  $tx=$this->fund();$a=$this->submit(['handling_direction'=>'cancel_refund']);$this->decision($a)->assertOk();
  $this->actingAs($this->users[0],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds',['payment_transaction_id'=>$tx->id,'settlement_method'=>'wallet','source_type'=>'receipt','amount_vnd'=>500000,'deduction_vnd'=>0,'reason'=>'QA financial source before later source change','idempotency_key'=>(string)Str::uuid()])->assertCreated();$refund=$this->case->refunds()->firstOrFail();
  foreach(['review'=>1,'approve'=>2]as$action=>$actor)$this->actingAs($this->users[$actor],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id,['action'=>$action,'note'=>'QA source independently verified before source changed.','reviewed_eligible_vnd'=>500000,'basis_attachment_id'=>$this->proof])->assertOk();
  $this->case->order->update(['status'=>'purchasing']);$this->actingAs($this->users[3],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id,['action'=>'execute','note'=>'QA must refuse changed approved source.'])->assertUnprocessable();
  $this->assertSame(0,CustomerBalanceLedger::where('customer_id',$this->case->customer_id)->count());$this->assertSame('approved',$refund->fresh()->status);$this->assertSame(0,$this->case->workItems()->where('status','completed')->count());
 }

 public function test_native_departments_receive_only_their_execution_work_and_accounting_reads_real_sources():void{
  $this->fund();$a=$this->submit(['handling_direction'=>'cancel_refund']);$this->decision($a)->assertOk();
  $workers=[];foreach(['sales_staff'=>'sales','accountant'=>'accounting']as$key=>$department){$role=Role::create(['key'=>'qa_native_'.Str::random(10),'name'=>'QA native '.$department,'permissions'=>array_map(fn($p)=>'support_cases.'.$p,config('support_center.roles.'.$key))]);$workers[$department]=User::factory()->create(['role_id'=>$role->id,'status'=>'active','department'=>$department]);}
  $sales=$this->case->workItems()->where('department','sales')->firstOrFail();$accounting=$this->case->workItems()->where('department','accounting')->firstOrFail();
  $this->actingAs($workers['sales'],'api')->getJson('/api/support-cases/my-work/'.$sales->id)->assertOk()->assertJsonPath('execution.role','source_cancellation')->assertJsonPath('execution.finance',null);
  $this->getJson('/api/support-cases/my-work/'.$accounting->id)->assertNotFound();
  $this->actingAs($workers['accounting'],'api')->getJson('/api/support-cases/my-work/'.$accounting->id)->assertOk()->assertJsonPath('execution.finance.confirmed_vnd',500000)->assertJsonPath('execution.approval.can_decide',false);
  $this->getJson('/api/support-cases/my-work/'.$sales->id)->assertNotFound();$this->postJson('/api/support-cases/my-work/'.$accounting->id.'/claim',['version'=>$accounting->version])->assertOk();
  $this->postJson('/api/support-cases/my-work/'.$accounting->id.'/update',['version'=>$accounting->fresh()->version,'status'=>'completed','result'=>'QA words cannot replace actual credited ledger.'])->assertUnprocessable();
 }

 public function test_legacy_payload_cannot_finish_approved_cancellation_without_actual_source_execution():void{
  $payload=$this->proposal();unset($payload['handling_direction']);$this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$payload)->assertOk();
  $this->actingAs($this->users[1],'api')->postJson('/api/support-cases/'.$this->case->id.'/resolution',['action'=>'approve','version'=>1])->assertOk();
  $case=$this->case->fresh();$this->postJson('/api/support-cases/'.$case->id.'/update',['version'=>$case->version,'status'=>'resolved','result'=>'QA unexecuted cancellation must not be considered finished.'])->assertUnprocessable();$this->assertSame('deposited',$case->order->fresh()->status);
 }
 public function test_legacy_pending_proposal_does_not_bypass_operational_approval_before_wallet_execution():void{
  $tx=$this->fund();$payload=$this->proposal();unset($payload['handling_direction']);$this->postJson('/api/support-cases/'.$this->case->id.'/resolution',$payload)->assertOk();
  $this->postJson('/api/support-cases/'.$this->case->id.'/refunds',['payment_transaction_id'=>$tx->id,'settlement_method'=>'wallet','source_type'=>'receipt','amount_vnd'=>500000,'deduction_vnd'=>0,'reason'=>'QA pending operational proposal, no permission to post yet','idempotency_key'=>(string)Str::uuid()])->assertCreated();$refund=$this->case->refunds()->firstOrFail();
  foreach(['review'=>1,'approve'=>2]as$action=>$actor)$this->actingAs($this->users[$actor],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id,['action'=>$action,'note'=>'QA actual financial independent approval still requires operational scope.','reviewed_eligible_vnd'=>500000,'basis_attachment_id'=>$this->proof])->assertOk();
  $this->actingAs($this->users[3],'api')->postJson('/api/support-cases/'.$this->case->id.'/refunds/'.$refund->id,['action'=>'execute','note'=>'QA must not bypass pending plan approval through legacy API.'])->assertUnprocessable();$this->assertSame(0,CustomerBalanceLedger::where('customer_id',$this->case->customer_id)->count());
 }

}
