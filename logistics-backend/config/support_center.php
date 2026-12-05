<?php

return [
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
