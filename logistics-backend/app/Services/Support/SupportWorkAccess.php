<?php

namespace App\Services\Support;

use App\Models\CaseWorkItem;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Auth\PermissionService;

class SupportWorkAccess
{
    public function department(User $user): ?string
    {
        return $user->department === 'shipping' ? 'operations' : $user->department;
    }

    public function canReceive(User $user, ?string $department): bool
    {
        if ($department === 'shipping') {
            $department = 'operations';
        }
        if (! $department || $this->department($user) !== $department) {
            return false;
        }
        $permissions = app(PermissionService::class);
        $read = match ($department) {
            'china_warehouse' => 'cn_warehouse.read', 'vietnam_warehouse' => 'vn_warehouse.read', 'accounting' => 'refund.read', default => 'support.read'
        };
        $native = ($department === 'operations' && $permissions->allows($user, 'shipping_queue.read')) || $permissions->allows($user, 'support_cases.'.$read) || ($read === 'support.read' && $permissions->allows($user, 'support_cases.cancel.read'));

        return $permissions->allows($user, 'support_cases.read') && $permissions->allows($user, 'support_cases.update') && $native;
    }

    public function present(CaseWorkItem $work, User $actor): array
    {
        $data = $work->attributesToArray();
        if ($work->department === 'accounting' && ! app(PermissionService::class)->allows($actor, 'support_cases.refund.read')) {
            foreach (['result', 'details', 'external_reference', 'evidence_attachment_id'] as $field) {
                $data[$field] = null;
            }
        }

        return $data;
    }

    public function query(User $user)
    {
        return CaseWorkItem::where('department', $this->department($user) ?? '__none__')->when(! $this->canReceive($user, $user->department), fn ($q) => $q->whereRaw('1=0'))->where(fn ($q) => $q->where('assigned_to', $user->id)->orWhereNull('assigned_to'));
    }

    public function canRead(User $user, SupportCase $case): bool
    {
        return app(PermissionService::class)->allows($user, 'support_cases.read') && $this->query($user)->where('support_case_id', $case->id)->exists();
    }

    public function find(User $user, int $id, bool $write = false): CaseWorkItem
    {
        app(PermissionService::class)->authorize($user, 'support_cases.read');
        if ($write) {
            app(PermissionService::class)->authorize($user, 'support_cases.update');
        }

        return $this->query($user)->findOrFail($id);
    }
}
