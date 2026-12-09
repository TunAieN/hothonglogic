<?php

namespace App\Services\Support;

use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Support\Facades\DB;

class SupportQaContext
{
    public const CONTEXTS = [
        'customer_service' => 'CSKH', 'sales' => 'Mua hàng', 'china_warehouse' => 'Kho Trung Quốc',
        'vietnam_warehouse' => 'Kho Việt Nam', 'operations' => 'Vận chuyển', 'accounting' => 'Kế toán',
        'department_lead' => 'Trưởng bộ phận', 'approval_manager' => 'Quản lý phê duyệt',
    ];

    public function available(User $user): bool
    {
        if (! app(PermissionService::class)->isSuperAdmin($user)
            || ! config('support_center.qa_simulation_enabled', false)
            || ! app()->environment(['local', 'testing', 'qa'])) return false;
        $connection = config('database.default');
        $c = config("database.connections.$connection", []);
        if (! empty($c['url'])) return false;
        try {
            DatabaseSafetyGuard::assertSafeTestDatabase($connection, $c['database'] ?? null, config('database.test_database_name'), $c['host'] ?? null, $c['port'] ?? null, config('database.test_database_host'), config('database.test_database_port'), $c['username'] ?? null, config('database.test_database_username'));
            // Context switching is stricter than unit-test setup: a physical, isolated MySQL is required.
            if ($connection !== 'mysql') return false;
            $identity = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, CURRENT_USER() AS account');
            $ci = getenv('GITHUB_ACTIONS') === 'true';
            return $identity->db === 'logistics_system_test' && (int) $identity->port === ($ci ? 3306 : 3311) && $identity->account === ($ci ? 'viettrung_qa_runner@%' : 'viettrung_qa_runner@127.0.0.1');
        } catch (\Throwable) {
            return false;
        }
    }

    public function metadata(User $user, ?string $department = null): array
    {
        $context = request()->attributes->get('support_qa_context');
        return [
            'actor_user_id' => $user->id,
            'acting_department' => isset(self::CONTEXTS[$context ?? '']) && in_array($context, ['customer_service', 'sales', 'china_warehouse', 'vietnam_warehouse', 'operations', 'accounting'], true) ? $context : ($department ?? app(SupportWorkAccess::class)->department($user)),
            'role_context' => $context,
            'is_qa_simulation' => $context !== null,
            'is_super_admin' => app(PermissionService::class)->isSuperAdmin($user),
            'actor_role' => $user->role?->key,
        ];
    }
}
