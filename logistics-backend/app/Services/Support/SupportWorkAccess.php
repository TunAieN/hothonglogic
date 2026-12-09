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
        if ($user->status !== 'active') return false;
        if ($department === 'shipping') {
            $department = 'operations';
        }
        if (! in_array($department, ['customer_service', 'sales', 'china_warehouse', 'vietnam_warehouse', 'operations', 'accounting'], true)) return false;
        if (app(PermissionService::class)->isSuperAdmin($user)) return true;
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

    public function canManageAll(User $user): bool
    {
        return app(PermissionService::class)->isSuperAdmin($user) || app(PermissionService::class)->allows($user, 'support_cases.work.manage_all');
    }

    public function query(User $user, ?string $scope = null)
    {
        $permissions = app(PermissionService::class);
        $query = CaseWorkItem::query();
        if ($user->status !== 'active' || ! $permissions->allows($user, 'support_cases.read')) return $query->whereRaw('1=0');
        if ($scope === 'all') {
            abort_unless($this->canManageAll($user), 403, 'Chỉ người quản lý toàn cục được xem tất cả công việc.');
            return $query;
        }
        if ($scope === 'queue') {
            return $query->where('department', $this->department($user) ?? '__none__')->whereNull('assigned_to')
                ->whereNotIn('status', ['completed', 'rejected'])->whereHas('supportCase', fn ($q) => $q->whereNotIn('status', ['resolved', 'closed', 'rejected']))
                ->when(! $this->canReceive($user, $user->department), fn ($q) => $q->whereRaw('1=0'));
        }
        if ($scope === 'mine') {
            $query->where('assigned_to', $user->id);
            return $permissions->isSuperAdmin($user) ? $query : $query->where('department', $this->department($user) ?? '__none__')->when(! $this->canReceive($user, $user->department), fn ($q) => $q->whereRaw('1=0'));
        }
        if ($this->canManageAll($user)) return $query;
        return $query->where('department', $this->department($user) ?? '__none__')->when(! $this->canReceive($user, $user->department), fn ($q) => $q->whereRaw('1=0'))->where(fn ($q) => $q->where('assigned_to', $user->id)->orWhereNull('assigned_to'));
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
