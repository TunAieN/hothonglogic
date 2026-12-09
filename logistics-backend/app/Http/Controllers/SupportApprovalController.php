<?php
namespace App\Http\Controllers;

use App\Models\{CaseAction,SupportCase};
use App\Services\Support\{SupportApproval,SupportCaseService,SupportWorkAccess};
use App\Services\Auth\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportApprovalController extends Controller
{
    private function source(Request $r,int $id): array
    {
        app(PermissionService::class)->authorize($r->user(),'support_cases.read');
        abort_unless($r->user()->status==='active',403);
        $request=CaseAction::where('action','resolution_propose')->whereNotIn('data->plan',['investigate','explain'])->findOrFail($id);
        $case=app(SupportCaseService::class)->scope(SupportCase::query(),$r->user())->findOrFail($request->support_case_id);
        return [$case,$request];
    }
    public function index(Request $r,SupportApproval $approvals)
    {
        app(PermissionService::class)->authorize($r->user(),'support_cases.read');
        $data=$r->validate(['scope'=>'sometimes|in:mine,all','status'=>'sometimes|in:pending,reviewing,needs_information,approved,rejected,needs_routing,cancelled,superseded','page'=>'sometimes|integer|min:1','search'=>'sometimes|string|max:100']);
        $all=($data['scope']??'mine')==='all';if($all)abort_unless(app(SupportWorkAccess::class)->canManageAll($r->user()),403,'Cần quyền quản lý toàn cục để xem tất cả yêu cầu.');
        $cases=app(SupportCaseService::class)->scope(SupportCase::query(),$r->user())->when($r->filled('search'),fn($q)=>$q->where(fn($q)=>$q->where('code','like','%'.$data['search'].'%')->orWhere('title','like','%'.$data['search'].'%')))->pluck('id');
        $rows=CaseAction::whereIn('support_case_id',$cases)->where('action','resolution_propose')->whereNotIn('data->plan',['investigate','explain'])->orderByDesc('id')->get()->map(fn($a)=>$approvals->present(SupportCase::findOrFail($a->support_case_id),$r->user(),$a,false))->filter(fn($a)=>$a&&($all||($a['qa_override']??false)||in_array($r->user()->id,array_column($a['eligible_recipients'],'id')))&&(!isset($data['status'])||$a['status']===$data['status']));
        $page=$data['page']??1;
        return response()->json(['data'=>$rows->forPage($page,20)->values(),'meta'=>['total'=>$rows->count(),'current_page'=>$page],'can_manage_all'=>app(SupportWorkAccess::class)->canManageAll($r->user())])->header('Cache-Control','private, no-store');
    }
    public function show(Request $r,int $approval,SupportApproval $approvals)
    {
        [$case,$request]=$this->source($r,$approval);
        return response()->json(['approval'=>$approvals->present($case,$r->user(),$request)])->header('Cache-Control','private, no-store');
    }
    public function decide(Request $r,int $approval,SupportApproval $approvals)
    {
        [$case,$request]=$this->source($r,$approval);
        $data=$r->validate(['version'=>'required|integer|min:1','decision'=>'required|in:approve,reject,request_changes','note'=>'required|string|min:10|max:4000','idempotency_key'=>'required|uuid','qa_override_reason'=>'sometimes|nullable|string|min:10|max:1000','actor_user_id'=>'prohibited','assigned_to'=>'prohibited']);
        return response()->json(['approval'=>$approvals->decide($case,$request,$r->user(),$data)]);
    }
    public function review(Request $r,int $approval,SupportApproval $approvals)
    {
        [$source,$request]=$this->source($r,$approval);
        return DB::transaction(function()use($r,$source,$request,$approvals){
            $case=SupportCase::lockForUpdate()->findOrFail($source->id);$a=$approvals->present($case,$r->user(),$request);abort_unless($a['can_decide'],403,implode(' ',$a['blocked_reasons']));
            if($a['status']==='pending')app(SupportCaseService::class)->record($case,'approval_review_started',['approval_request_id'=>$request->id,...($a['qa_override']?app(\App\Services\Support\SupportApprovalQaOverride::class)->metadata($r->user(),'QA Superuser bắt đầu xem xét đề xuất của mình.'):[])],$r->user()->id,null,true);
            return response()->json(['approval'=>$approvals->present($case,$r->user(),$request)]);
        });
    }
}
