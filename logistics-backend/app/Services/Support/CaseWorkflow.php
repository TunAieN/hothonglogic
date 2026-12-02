<?php

namespace App\Services\Support;

class CaseWorkflow
{
    public const TYPES = ['support', 'cancel', 'cn_warehouse', 'vn_warehouse', 'refund'];

    public const TERMINAL = ['closed', 'rejected'];

    public const TRANSITIONS = [
        'open' => ['assigned', 'verifying', 'waiting_customer', 'rejected'],
        'assigned' => ['verifying', 'waiting_customer', 'rejected'],
        'verifying' => ['waiting_customer', 'pending_approval', 'in_progress', 'resolved', 'rejected'],
        'waiting_customer' => ['verifying', 'rejected'],
        'pending_approval' => ['verifying', 'in_progress', 'rejected'],
        'in_progress' => ['verifying', 'waiting_customer', 'resolved'],
        'resolved' => ['closed', 'verifying'],
        'closed' => [], 'rejected' => [],
    ];

    public static function next(string $type, string $status): array
    {
        $next = self::TRANSITIONS[$status] ?? [];

        // Information-only support does not need a financial approval step.
        return $type === 'support' ? array_values(array_diff($next, ['pending_approval'])) : $next;
    }
}
