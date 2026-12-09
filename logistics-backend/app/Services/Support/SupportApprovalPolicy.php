<?php

namespace App\Services\Support;

use App\Models\{RefundRequest,SupportCase,User};
use App\Services\Auth\PermissionService;

/** Operational Super Admin policy; independent of environment and QA flags. */
class SupportApprovalPolicy
{
    public function allowsSelfApproval(User $actor): bool
    {
        return app(PermissionService::class)->isSuperAdmin($actor);
    }

    public function metadata(User $actor, string $scope, string $reason): array
    {
        abort_unless($this->allowsSelfApproval($actor),403,'Chỉ Super Admin được sử dụng ngoại lệ tự phê duyệt.');
        abort_unless(mb_strlen(trim($reason))>=10,422,'Cần lý do tự phê duyệt ít nhất 10 ký tự.');
        return ['super_admin_self_approval'=>true,'approval_scope'=>$scope,
            'authorization_basis'=>'super_admin','actor_user_id'=>$actor->id,
            'actor_role'=>$actor->role?->key,'self_approval_reason'=>trim($reason),
            'independent_decision'=>false];
    }

    /** Historical financial approval is valid by its immutable decision, not today's role. */
    public function recordedRefundApproval(SupportCase $case, RefundRequest $refund): bool
    {
        return $case->actions()->where('action','refund_approve')->where('user_id',$refund->approved_by)
            ->where('data->refund_id',$refund->id)->where('data->amount_vnd',$refund->amount_vnd)
            ->where('data->super_admin_self_approval',true)->where('data->approval_scope','refund')
            ->where('data->authorization_basis','super_admin')->exists();
    }
}
