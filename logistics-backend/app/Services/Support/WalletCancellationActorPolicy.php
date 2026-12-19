<?php

namespace App\Services\Support;

use App\Models\{SupportCase, User};
use App\Services\Auth\PermissionService;
use Illuminate\Support\Facades\DB;

final class WalletCancellationActorPolicy
{
    public function allows(SupportCase $case, User $actor): bool
    {
        return app(PermissionService::class)->isSuperAdmin($actor)
            && app(WalletCancellationWorkflow::class)->applies($case)
            && $this->runtimePort() !== null;
    }

    private function runtimePort(): ?int
    {
        $main = app()->environment('local') && config('app.url') === 'http://127.0.0.1:8000';
        $qa = app()->environment(['testing', 'qa']) && config('support_center.wallet_cancellation_single_actor_qa') === true;
        if (! $main && ! $qa) {
            return null;
        }

        $port = $main ? 3310 : 3311;
        $database = $main ? 'logistics_system' : 'logistics_system_test';
        $account = $main ? 'viettrung_app' : 'viettrung_qa_runner';
        $db = DB::connection();
        if ($db->getDriverName() !== 'mysql' || $db->getConfig('host') !== '127.0.0.1'
            || (int) $db->getConfig('port') !== $port || $db->getDatabaseName() !== $database
            || $db->getConfig('username') !== $account || $db->getConfig('url')) {
            return null;
        }

        $identity = $db->selectOne('SELECT DATABASE() AS db, @@port AS port, CURRENT_USER() AS account');
        return $identity->db === $database && (int) $identity->port === $port
            && $identity->account === $account.'@127.0.0.1' ? $port : null;
    }

    public function metadata(SupportCase $case, User $actor, string $step, string $reason): array
    {
        $port = $this->runtimePort();
        abort_unless($port !== null && app(PermissionService::class)->isSuperAdmin($actor)
            && app(WalletCancellationWorkflow::class)->applies($case), 403, 'Thao tác cần người xử lý độc lập.');
        return ['wallet_single_actor_exception' => true, 'step' => $step, 'actor_user_id' => $actor->id,
            'actor_role' => $actor->role?->key, 'reason' => $reason, 'database_port' => $port];
    }

    public function recorded(SupportCase $case, string $event, string $step, int $actor, string $idField, int $id): bool
    {
        $port = $this->runtimePort();
        return $port !== null && app(WalletCancellationWorkflow::class)->applies($case)
            && $case->actions()->where('action', $event)->where('user_id', $actor)
            ->where("data->$idField", $id)->where('data->wallet_single_actor_exception', true)
            ->where('data->step', $step)->where('data->database_port', $port)->exists();
    }
}
