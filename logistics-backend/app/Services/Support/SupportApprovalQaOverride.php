<?php

namespace App\Services\Support;

use App\Models\User;

/** A proposal-only exception. Financial separation of duties is never overridden. */
class SupportApprovalQaOverride
{
    public function available(User $actor): bool
    {
        return (bool) config('support_center.approval_qa_admin_override', false)
            && app(SupportQaContext::class)->available($actor);
    }

    public function metadata(User $actor, string $reason): array
    {
        abort_unless($this->available($actor), 403, 'QA override không khả dụng trên tài khoản hoặc database hiện tại.');
        abort_unless(mb_strlen(trim($reason)) >= 10 && mb_strlen($reason) <= 1000, 422, 'Cần lý do kiểm thử QA ít nhất 10 ký tự.');

        return ['qa_approval_override' => true, 'qa_override_reason' => trim($reason),
            'actor_user_id' => $actor->id, 'actor_role' => $actor->role?->key,
            'qa_database' => 'logistics_system_test', 'qa_database_port' => 3311,
            'independent_decision' => false];
    }
}
