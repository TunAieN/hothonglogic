<?php

namespace App\Services\Orders;

use App\Models\User;
use App\Services\Auth\PermissionService;

final class ConsignmentAccess
{
    public static function staff(int $actorId, string $permission, ?int $warehouseId = null): void
    {
        $actor = User::findOrFail($actorId);
        app(PermissionService::class)->authorize($actor, $permission);
        if ($warehouseId !== null) {
            $assignments = config('cn_warehouse.batch_warehouse_assignments', []);
            abort_if($actor->role?->key === 'china_warehouse_partner', 403, 'Vai trò đối tác chưa được cấp quyền thực hiện dịch vụ.');
            abort_if(isset($assignments[$actorId]) && ! in_array((string) $warehouseId, array_map('strval', $assignments[$actorId]), true), 403, 'Bạn không được phân công kho này.');
        }
    }
}
