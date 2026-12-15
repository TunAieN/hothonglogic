<?php

return [
    // Enable only after the complete finance/dispatch and runtime acceptance gates pass.
    'enabled' => env('CONSIGNMENT_ENABLED', false),
    'pilot' => [
        'enabled' => true,
        'account_id' => 5,
        'customer_id' => 3212,
        'staff_id' => 1,
        'cn_warehouse_id' => 1,
        'vn_warehouse_id' => 1,
        'route_id' => 1,
        'service_ids' => [1, 2],
        'rate_cards' => ['INSPECTION' => 2, 'WOOD_PACKING' => 3, 'SHOCK_PROTECTION' => 4],
        'rate_rule_hashes' => [
            2 => 'd05e35973b30953b0879cf5f21e5ea611cedd6919fbf953dc6f2ba8c9a17afeb',
            3 => '54526c61159330778007414f115376227849104e0dd68979830b5de90e47ae14',
            4 => '1a016a8535930ada25f1cbbb460ba7f861a12254f56d84cfe77d7b038fa2a98e',
        ],
    ],
    // Empty means no published storage policy; never infer free days or a charge.
    'storage' => [
        'cn' => ['version' => env('CONSIGNMENT_CN_STORAGE_VERSION'), 'free_days' => env('CONSIGNMENT_CN_STORAGE_FREE_DAYS'), 'warning_days' => env('CONSIGNMENT_CN_STORAGE_WARNING_DAYS', 2)],
        'vn' => ['version' => env('CONSIGNMENT_VN_STORAGE_VERSION'), 'free_days' => env('CONSIGNMENT_VN_STORAGE_FREE_DAYS'), 'warning_days' => env('CONSIGNMENT_VN_STORAGE_WARNING_DAYS', 2)],
    ],
    // Rates are inactive until a complete, versioned policy is published in configuration.
    'storage_fee' => [
        'cn' => [
            'version' => env('CONSIGNMENT_CN_STORAGE_FEE_VERSION'),
            'published' => env('CONSIGNMENT_CN_STORAGE_FEE_PUBLISHED', false),
            'daily_vnd' => env('CONSIGNMENT_CN_STORAGE_FEE_DAILY_VND'),
            'max_billable_days' => env('CONSIGNMENT_CN_STORAGE_FEE_MAX_DAYS'),
        ],
        'vn' => [
            'version' => env('CONSIGNMENT_VN_STORAGE_FEE_VERSION'),
            'published' => env('CONSIGNMENT_VN_STORAGE_FEE_PUBLISHED', false),
            'daily_vnd' => env('CONSIGNMENT_VN_STORAGE_FEE_DAILY_VND'),
            'max_billable_days' => env('CONSIGNMENT_VN_STORAGE_FEE_MAX_DAYS'),
        ],
    ],
    'storage_reminder_actor_id' => env('CONSIGNMENT_STORAGE_REMINDER_ACTOR_ID'),
];
