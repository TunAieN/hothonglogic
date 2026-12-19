<?php
namespace App\Services\Support;

use App\Models\{CaseAction,CaseResolution,CaseWorkItem,SupportCase,User};
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Approval requests are immutable proposal audit events, never verification Work Items. */
class SupportApproval
{
    private $staff;

    public function recipients(SupportCase $case, int $proposer): array
    {
        $permissions=app(PermissionService::class);
        $this->staff??=User::with('role')->where('status','active')->get();
        return $this->staff->filter(fn($u)=>($u->id!==$proposer||app(SupportApprovalPolicy::class)->allowsSelfApproval($u))&&$permissions->allows($u,'support_cases.read')&&$permissions->allows($u,'support_cases.'.$case->type.'.read')&&$permissions->allows($u,'support_cases.approve'))->map(fn($u)=>$u->only(['id','name','department']))->values()->all();
    }

    public function latest(SupportCase $case): ?CaseAction
    {
        return $case->actions()->where('action','resolution_propose')->whereNotIn('data->plan',['investigate','explain'])->latest('id')->first();
    }

    public function sourceFingerprint(SupportCase $case): string
    {
        $order=$case->order;
        return hash('sha256',json_encode([$order?->status,$order?->taobaoPurchaseOrders()->orderBy('id')->get(['id','status'])->toArray(),$order?->orderTrackings()->orderBy('id')->get(['id','tracking_number'])->toArray(),$order?->cnPackages()->orderBy('id')->get(['id','status'])->toArray()]));
    }

    public function snapshot(SupportCase $case, CaseResolution $resolution, User $actor, ?string $direction): array
    {
        return ['workflow_version'=>1,'proposal'=>$resolution->only(['id','version','root_cause','responsible_party','plan','findings','compensation_limit_vnd','evidence_attachment_id','proposed_by']), 'handling_direction'=>$direction??$resolution->plan,'recipients'=>$this->recipients($case,$actor->id),'source_status'=>$case->order?->status,'source_fingerprint'=>$this->sourceFingerprint($case),'request_description'=>$case->description,'completed_work_ids'=>$case->workItems()->where('status','completed')->pluck('id')->all()];
    }

    public function present(SupportCase $case, User $actor, ?CaseAction $request=null, bool $detailed=true): ?array
    {
        $request??=$this->latest($case);if(!$request)return null;
        $r=CaseResolution::where('support_case_id',$case->id)->first();
        $snapshot=$request->data['approval_snapshot']??null;
        $proposal=$snapshot['proposal']??($r&&$r->id===($request->data['resolution_id']??null)&&($r->version===(int)($request->data['resolution_version']??1)||($r->approved_by&&$r->version===(int)($request->data['resolution_version']??1)+1))?$r->only(['id','root_cause','responsible_party','plan','findings','compensation_limit_vnd','evidence_attachment_id','proposed_by']):null);
        $version=(int)($request->data['resolution_version']??1);if($proposal)$proposal['version']=$version;
        $events=$case->actions()->whereIn('action',['resolution_approve','resolution_reject','resolution_request_changes','approval_review_started'])->orderBy('id')->get()->filter(fn($a)=>(int)($a->data['approval_request_id']??0)===$request->id||($a->action==='resolution_approve'&&($a->data['resolution_id']??null)===($request->data['resolution_id']??null)&&($a->data['resolution_version']??0)===$version+1));
        $decision=$events->whereIn('action',['resolution_approve','resolution_reject','resolution_request_changes'])->last();
        $status=match($decision?->action){'resolution_approve'=>'approved','resolution_reject'=>'rejected','resolution_request_changes'=>'needs_information',default=>$events->where('action','approval_review_started')->isNotEmpty()?'reviewing':'pending'};
        if(!$decision&&$r&&$r->version!==$version)$status='superseded';
        if(in_array($case->status,['closed','rejected'])&&!$decision)$status='cancelled';
        $recipients=$snapshot['recipients']??$this->recipients($case,$request->user_id);
        $eligible=$this->recipients($case,$request->user_id);
        $self=(int)$actor->id===(int)$request->user_id;
        $inGroup=in_array($actor->id,array_column($eligible,'id'));
        $wallet = app(WalletCancellationWorkflow::class)->applies($case);
        $demo = app(WalletCancellationActorPolicy::class)->allows($case, $actor);
        $superSelf = $self && ($wallet ? $demo : app(SupportApprovalPolicy::class)->allowsSelfApproval($actor));
        $qaOverride=!$superSelf&&($self||!$inGroup)&&app(SupportApprovalQaOverride::class)->available($actor);
        if(in_array($status,['pending','reviewing'])&&!$eligible&&!$qaOverride&&!$demo)$status='needs_routing';
        $reasons=[];
        if($actor->status!=='active'||!app(PermissionService::class)->allows($actor,'support_cases.approve'))$reasons[]='Tài khoản chưa có quyền support_cases.approve đang hoạt động.';
        if($self&&!$qaOverride&&!$superSelf)$reasons[]='Bạn là người đề xuất; phải có người duyệt độc lập.';
        elseif(!$inGroup&&!$qaOverride&&!($self&&$demo))$reasons[]='Bạn không thuộc nhóm còn đủ quyền duyệt loại hồ sơ này.';
        if($status==='needs_routing')$reasons[]='Chưa có người duyệt độc lập còn đủ quyền; cần điều phối, không tự bỏ qua chính sách.';
        elseif(!in_array($status,['pending','reviewing']))$reasons[]='Yêu cầu đã được xử lý, cần bổ sung hoặc không còn hiệu lực; không được quyết định lại.';
        if(in_array($case->status,['resolved','closed','rejected']))$reasons[]='Hồ sơ đã kết thúc hoặc khách đã rút yêu cầu.';
        if(!$proposal)$reasons[]='Không còn bản đề xuất hợp lệ để đối chiếu.';
        $approvalReasons=$reasons;
        if($detailed&&$proposal&&!in_array($proposal['plan'],['investigate','explain','reject_claim'])){
            $context=app(CaseInvestigationService::class)->inspect($case,$actor);
            $approvalReasons=[...$approvalReasons,...app(SupportProposal::class)->context($case,$actor,$context)['issues']];
            if(!app(CaseProcedureService::class)->verificationComplete($case,$context['guidance']['stage']))$approvalReasons[]='Còn kết quả xác minh bắt buộc chưa hoàn thành.';
            if(!empty($snapshot['source_fingerprint'])&&!hash_equals($snapshot['source_fingerprint'],$this->sourceFingerprint($case)))$approvalReasons[]='Dữ liệu đơn mua, vận đơn hoặc kho đã thay đổi sau khi gửi.';
            if(isset($snapshot['source_status'])&&$snapshot['source_status']!==$case->order?->status)$approvalReasons[]='Order đã thay đổi sau khi gửi đề xuất.';
        }
        $financial=app(PermissionService::class)->allows($actor,'support_cases.refund.read');
        if(!$financial&&$proposal)unset($proposal['compensation_limit_vnd']);
        $preview=$detailed&&$proposal&&in_array($status,['pending','reviewing'])?$this->executionTasks($case,new CaseResolution($proposal),$actor):[];
        return ['execution_preview'=>array_map(fn($t)=>['department'=>$t[1],'title'=>$t[3]],$preview),'id'=>$request->id,'previous_request_id'=>$request->data['previous_approval_id']??null,'code'=>'PD-'.$request->id,'case_id'=>$case->id,'case_code'=>$case->code,'case_title'=>$case->title,'order'=>$case->order?->only(['id','order_code','status']),'version'=>$version,'status'=>$status,'submitted_at'=>$request->created_at,'proposer'=>User::find($request->user_id)?->only(['id','name']),'recipients'=>$recipients,'eligible_recipients'=>$eligible,'super_admin_self_approval'=>$superSelf,'viewer'=>$actor->only(['id','name']),'qa_override'=>$qaOverride,'can_decide'=>!$reasons,'can_approve'=>!$approvalReasons,'approval_blocked_reasons'=>array_values(array_unique($approvalReasons)),'blocked_reasons'=>array_values(array_unique($reasons)),'proposal'=>$proposal,'handling_direction'=>$snapshot['handling_direction']??$proposal['plan']??null,'source_status'=>$snapshot['source_status']??null,'request_description'=>$snapshot['request_description']??$case->description,'completed_work_ids'=>$snapshot['completed_work_ids']??[],'legacy_snapshot'=>!$snapshot,'decision'=>$decision?['type'=>$decision->action,'actor'=>User::find($decision->user_id)?->only(['id','name']),'at'=>$decision->created_at,'note'=>$decision->data['decision_note']??'Phê duyệt theo cơ chế hiện có.','qa_override'=>(bool)($decision->data['qa_approval_override']??false),'qa_override_reason'=>$decision->data['qa_override_reason']??null,'super_admin_self_approval'=>(bool)($decision->data['super_admin_self_approval']??false),'self_approval_reason'=>$decision->data['self_approval_reason']??null]:null,'execution_work'=>$case->workItems()->where('details->approval_request_id',$request->id)->get()->map(fn($w)=>app(SupportWorkAccess::class)->present($w,$actor))->all()];
    }

    public function notify(SupportCase $case, CaseAction $request): void
    {
        foreach($this->recipients($case,$request->user_id) as $u)DB::table('case_staff_notifications')->insertOrIgnore(['support_case_id'=>$case->id,'case_action_id'=>$request->id,'user_id'=>$u['id'],'created_at'=>now(),'updated_at'=>now()]);
    }

    public function decide(SupportCase $source, CaseAction $request, User $actor, array $input): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        app(SupportCaseService::class)->authorize($actor,$source,'approve');
        return DB::transaction(function()use($source,$request,$actor,$input){
            $case=SupportCase::lockForUpdate()->findOrFail($source->id);
            if ($input['decision'] === 'approve') app(WalletCancellationWorkflow::class)->assertIndependent($case, $actor);
            abort_unless($request->support_case_id===$case->id&&$request->action==='resolution_propose',404);
            $hashInput=[$request->id,$input['version'],$input['decision'],$input['note']];
            if(!empty($input['qa_override_reason']))$hashInput[]=$input['qa_override_reason'];
            $hash=hash('sha256',json_encode($hashInput));
            $prior=$case->actions()->where('data->decision_key',$input['idempotency_key'])->first();
            if($prior){abort_unless($prior->user_id===$actor->id&&($prior->data['decision_hash']??null)===$hash,409,'Mã quyết định đã được dùng với nội dung khác.');return $this->present($case,$actor,$request);}
            $view=$this->present($case,$actor,$request);
            abort_unless($view['can_decide'],in_array($view['status'],['pending','reviewing','needs_routing'])?403:409,implode(' ',$view['blocked_reasons']));
            abort_unless($this->latest($case)?->id===$request->id&&$input['version']===$view['version'],409,'Phiên bản đề xuất không còn hiệu lực.');
            $qaData=$view['qa_override']?app(SupportApprovalQaOverride::class)->metadata($actor,$input['qa_override_reason']??''):[];
            $selfData=$view['super_admin_self_approval']?app(SupportApprovalPolicy::class)->metadata($actor,'proposal',$input['note']):[];
            $data=['approval_request_id'=>$request->id,'proposal_version'=>$view['version'],'decision_note'=>$input['note'],'decision_key'=>$input['idempotency_key'],'decision_hash'=>$hash,...$qaData,...$selfData];
            if($input['decision']==='approve'){
                abort_unless($view['can_approve'],422,implode(' ',$view['approval_blocked_reasons']));
                abort_if(!empty($request->data['approval_snapshot']['source_fingerprint'])&&!hash_equals($request->data['approval_snapshot']['source_fingerprint'],$this->sourceFingerprint($case)),422,'Dữ liệu mua hàng, vận đơn hoặc kho đã thay đổi sau khi gửi. Cần đối chiếu bổ sung.');
                abort_if($view['source_status']!==null&&$view['source_status']!==$case->order?->status,422,'Trạng thái Order đã đổi sau khi gửi; cần bổ sung và đối chiếu lại trước khi duyệt.');
                app(CaseHandlingService::class)->resolution($case,['action'=>'approve','version'=>$view['version'],'idempotency_key'=>$input['idempotency_key'],'_approval_request_id'=>$request->id,'decision_note'=>$input['note'],'qa_override_reason'=>$qaData['qa_override_reason']??null],$actor);
                // The existing approve event is the final decision; enrich its audit metadata under the same lock.
                $event=$case->actions()->where('action','resolution_approve')->latest('id')->firstOrFail();$event->update(['data'=>[...$event->data,...$data]]);
                $this->dispatch($case,CaseResolution::where('support_case_id',$case->id)->firstOrFail(),$request,$actor);
            }else{
                $case->increment('version');app(SupportCaseService::class)->record($case,$input['decision']==='reject'?'resolution_reject':'resolution_request_changes',$data,$actor->id,null,true);
            }
            return $this->present($case->fresh(),$actor,$request);
        },3);
    }

    public function dispatch(SupportCase $case,CaseResolution $r,CaseAction $request,User $actor): void
    {
        if(!$r->approved_by)return;
        $tasks=$this->executionTasks($case,$r,$actor);
        foreach($tasks as[$role,$dept,$kind,$title]){
            if($case->workItems()->where('details->approval_request_id',$request->id)->where('details->execution_role',$role)->exists())continue;
            $payload=app(SupportWorkHandoff::class)->prepare($case,['kind'=>$kind,'department'=>$dept,'title'=>$title,'required'=>true,'assignment_mode'=>$dept==='sales'?'owner':'queue','details'=>['approval_request_id'=>$request->id,'approved_resolution_version'=>$r->version,'execution_role'=>$role,'reason'=>'Theo PD-'.$request->id.'. Không dùng ghi chú làm kết quả tiền/hàng; phải đối chiếu nghiệp vụ nguồn.'],'idempotency_key'=>(string)Str::uuid()]);
            if($kind==='source_update')$payload['details']['source_fingerprint']=app(SupportRequestContext::class)->fingerprint($case);
            $work=CaseWorkItem::create([...$payload,'support_case_id'=>$case->id,'created_by'=>$actor->id]);
            $event=app(SupportCaseService::class)->record($case,'approval_execution_created',['work_id'=>$work->id,'approval_request_id'=>$request->id,'department'=>$dept,'kind'=>$kind],$actor->id,null,true);app(SupportWorkHandoff::class)->notifyAssignee($case,$work,$event->id);
        }
    }

    private function executionTasks(SupportCase $case,CaseResolution $r,User $actor): array
    {
        $tasks=[];
        if($r->plan==='cancel'&&$case->order?->status!=='cancelled')$tasks[]=['source_cancellation','sales','shop_verification','Kiểm tra và thực hiện hủy tại nguồn'];
        $context=app(CaseInvestigationService::class)->inspect($case,$actor);
        // Routing is an obligation check, independent of the approver's right to see amounts.
        // A proposed cancellation with no receipts must not manufacture a refund obligation.
        if(in_array($r->plan,['refund','compensate'])||($r->plan==='cancel'&&$this->hasFinancialObligation($case)))$tasks[]=['financial_settlement','accounting','financial_verification','Đối soát và xử lý khoản hoàn theo chứng từ'];
        foreach(['return'=>'return','exchange'=>'exchange','reship'=>'reshipment','source_update'=>'source_update']as$plan=>$kind)if($r->plan===$plan){
            $step=collect($context['procedure']['steps'])->firstWhere('key',$plan==='source_update'?'source_execution':'goods_execution');
            $tasks[]=[$plan==='source_update'?'source_update':'goods_execution',$step['department']??(CaseModuleService::incident($case)?$case->department:'customer_service'),$kind,'Thực hiện phương án đã được duyệt'];
        }
        return $tasks;
    }

    private function hasFinancialObligation(SupportCase $case): bool
    {
        $order=$case->order;
        if(!$order)return false;
        return $order->deposit_paid_amount_vnd>0||$order->paymentVouchers()->where(function($q){
            $q->where('paid_amount','>',0)
                ->orWhereHas('transactions',fn($t)=>$t->whereNotIn('status',['cancelled','failed','rejected']))
                ->orWhereHas('paymentIntents',fn($i)=>$i->where('status','pending'));
        })->exists();
    }

    public function execution(CaseWorkItem $work,User $actor): ?array
    {
        if(empty($work->details['approval_request_id']))return null;
        $case=$work->supportCase;$req=$case->actions()->findOrFail($work->details['approval_request_id']);
        $financial=app(PermissionService::class)->allows($actor,'support_cases.refund.read');
        return ['approval'=>$this->present($case,$actor,$req),'role'=>$work->details['execution_role'],'finance'=>$financial?app(CaseInvestigationService::class)->inspect($case,$actor)['finance']:null,'refunds'=>$financial?$case->refunds()->get(['id','status','amount_vnd','deduction_vnd','credited_ledger_id','executed_at']):[],'source_status'=>$case->order?->status,'can_execute_source'=>app(PermissionService::class)->allows($actor,'support_cases.approve')&&app(CaseProcedureService::class)->canAct($actor,'customer_service'),'source_url'=>'/customer-support?case='.$case->id.($work->details['execution_role']==='financial_settlement'?'&finance=1':'&execution='.match($work->details['execution_role']){'source_update'=>'source_execution','goods_execution'=>'goods_execution',default=>'source'})];
    }

    public function assertFinancialExecution(SupportCase $case): void
    {
        $request=$this->latest($case);if(!$request)return;
        $r=CaseResolution::where('support_case_id',$case->id)->first();
        abort_unless($r?->approved_by,422,'Chưa có quyết định phương án hợp lệ.');
        $source=$case->actions()->where('action','resolution_approve')->where('data->approval_request_id',$request->id)->latest('id')->first()?->data['source_status_at_approval']??$request->data['approval_snapshot']['source_status']??null;
        $approved=$case->actions()->where('action','resolution_approve')->where('data->approval_request_id',$request->id)->latest('id')->first();
        $fingerprint=$approved?->data['source_fingerprint_at_approval']??null;
        if($r->plan==='cancel'&&$case->order?->status!=='cancelled'&&$fingerprint)abort_unless(hash_equals($fingerprint,$this->sourceFingerprint($case)),422,'Nguồn mua hàng, vận đơn hoặc kho đã đổi sau khi duyệt; dừng ghi có và trả về đối chiếu.');
        if($r->plan==='cancel'&&$source!==null)abort_unless(in_array($case->order?->status,[$source,'cancelled']),422,'Order đã thay đổi sau khi duyệt; phải đối chiếu lại, không tự ghi có ví.');
    }

    public function assertExecutionResult(CaseWorkItem $work,string $status): void
    {
        if(empty($work->details['approval_request_id'])||!in_array($status,['completed','rejected']))return;
        abort_if($status==='rejected',422,'Nghĩa vụ đã duyệt không được xóa bằng trạng thái từ chối. Chờ bổ sung và trả sai lệch về CSKH.');
        $case=$work->supportCase;
        if($work->details['execution_role']==='source_cancellation')abort_unless($case->order?->status==='cancelled',422,'Order chưa hủy thành công trong module nguồn; không thể hoàn tất bằng ghi chú.');
        if($work->details['execution_role']==='financial_settlement')abort_unless($this->settled($case),422,'Chưa quyết toán tài chính: cần chứng từ giảm đã ghi sổ và khoản hoàn thực tế đã đối soát nếu có tiền thừa. Không dùng văn bản thay giao dịch.');
    }

    public function financialCaseSettled(SupportCase $case): ?bool
    {
        if(!\App\Services\Finance\FinancialSchema::installed() || !$case->order?->financial_policy_version)return null;
        if(!\App\Models\FinancialAdjustment::where('support_case_id',$case->id)->where('status','posted')->exists())return false;
        return $this->settled($case);
    }

    private function settled(SupportCase $case): bool
    {
        if(\App\Services\Finance\FinancialSchema::installed() && $case->order?->financial_policy_version
            && \App\Models\FinancialAdjustment::where('support_case_id',$case->id)->where('status','posted')->exists()){
            if(\App\Models\FinancialAdjustment::where('support_case_id',$case->id)->whereIn('status',['draft','pending_approval','approved'])->exists())return false;
            if(\App\Models\RefundAllocation::whereHas('refund',fn($q)=>$q->where('support_case_id',$case->id))->whereIn('status',['reserved','executed'])->exists())return false;
            $position=app(\App\Services\Finance\FinancialReadService::class)->orderPosition($case->order);
            if(!$position['trusted'] || $position['excess_vnd']>0)return false;
            foreach($case->refunds()->where('status','!=','rejected')->get() as $refund){
                if($refund->status!=='reconciled')return false;
                if($refund->settlement_method==='wallet'){try{app(CaseRefundService::class)->verifyCredit($case,$refund);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){return false;}}
                elseif(!$refund->receipt_attachment_id || !$refund->payment_reference)return false;
            }
            if($case->type==='cancel' && $case->order->status!=='cancelled')return app(CancellationEligibility::class)->inspect($case->order)['can_cancel'];
            return true; // A posted debt reduction needs no fabricated cash refund.
        }
        $refunds=$case->refunds()->where('status','!=','rejected')->get();
        if($refunds->isEmpty()||!$refunds->every(fn($r)=>$r->status==='reconciled'))return false;
        foreach($refunds as$r){
            if($r->settlement_method==='wallet'){try{app(CaseRefundService::class)->verifyCredit($case,$r);}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){return false;}}
            elseif(!$r->receipt_attachment_id||!$r->payment_reference)return false;
        }
        if($case->type==='cancel'&&$case->order&&$case->order->status!=='cancelled')return app(CancellationEligibility::class)->inspect($case->order)['can_cancel'];
        $resolution=CaseResolution::where('support_case_id',$case->id)->first();
        if($resolution?->plan==='compensate')return $refunds->whereNull('reversal_ledger_id')->sum('amount_vnd')===$resolution->compensation_limit_vnd;
        return true;
    }

    public function sync(SupportCase $case,User $actor): void
    {
        foreach($case->workItems()->whereNotIn('status',['completed','rejected'])->whereNotNull('details->approval_request_id')->lockForUpdate()->get() as$w){
            if($case->workItems()->where('details->parent_work_id',$w->id)->where('required',true)->whereNotIn('status',['completed','rejected'])->exists())continue;
            $role=$w->details['execution_role'];if(!(($role==='source_cancellation'&&$case->order?->status==='cancelled')||($role==='financial_settlement'&&$this->settled($case))))continue;
            $proof=$role==='source_cancellation'?CaseResolution::where('support_case_id',$case->id)->value('evidence_attachment_id'):$case->refunds()->where('status','reconciled')->value('basis_attachment_id');
            $financialProof=\App\Services\Finance\FinancialSchema::installed() ? \App\Models\FinancialAdjustment::where('support_case_id',$case->id)->where('status','posted')->latest('id')->value('evidence_attachment_id') : null;
            $w->update(['status'=>'completed','result'=>$role==='source_cancellation'?'Order đã được hủy tại nghiệp vụ nguồn.':($financialProof?'Điều chỉnh đã ghi sổ; tiền thừa đã được quyết toán nếu phát sinh. Khoản giảm công nợ không tạo giao dịch hoàn giả.':'Khoản hoàn đã có giao dịch thực và được đối soát.'),'evidence_attachment_id'=>$proof ?? $financialProof,'version'=>$w->version+1]);
            app(SupportCaseService::class)->record($case,'work_updated',['work_id'=>$w->id,'status'=>'completed','department'=>$w->department,'completed_by'=>$actor->id,'completed_at'=>now()->toISOString()],$actor->id,null,true);app(SupportWorkHandoff::class)->completed($case,$w,$actor);
        }
    }
}
