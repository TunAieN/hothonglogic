<?php

return [
    'wallet_cancellation_single_actor_qa' => false,
    // Disabled by default, including local databases containing real business data.
    'qa_simulation_enabled' => env('SUPPORT_QA_SIMULATION_ENABLED', false),
    'approval_qa_admin_override' => env('SUPPORT_APPROVAL_QA_ADMIN_OVERRIDE', false),
    'first_response_minutes' => ['urgent' => 30, 'high' => 60, 'normal' => 240, 'low' => 480],
    'work_sla' => [
        'default' => ['accept_minutes' => 60, 'resolve_minutes' => 480, 'wait_minutes' => 1440],
        'shop_verification' => ['accept_minutes' => 120, 'resolve_minutes' => 1440, 'wait_minutes' => 2880],
        'warehouse_verification' => ['accept_minutes' => 60, 'resolve_minutes' => 480, 'wait_minutes' => 1440],
        'financial_verification' => ['accept_minutes' => 60, 'resolve_minutes' => 240, 'wait_minutes' => 1440],
    ],
    // Additive permission grants. Applied explicitly by support-center:grant-permissions,
    // never by the test employee seeder or by an HTTP request.
    'roles' => [
        'customer_service' => ['read', 'support.read', 'cancel.read', 'cn_warehouse.read', 'vn_warehouse.read', 'refund.read', 'update', 'assign', 'refund.propose'],
        'sales_staff' => ['read', 'support.read', 'cancel.read', 'update'],
        'china_warehouse_staff' => ['read', 'cn_warehouse.read', 'update'],
        'vietnam_warehouse_staff' => ['read', 'vn_warehouse.read', 'update'],
        'shipping_staff' => ['read', 'update'],
        'accountant' => ['read', 'support.read', 'refund.read', 'cancel.read', 'cn_warehouse.read', 'vn_warehouse.read', 'update', 'refund.propose', 'refund.review', 'refund.execute', 'refund.reconcile'],
    ],
];
