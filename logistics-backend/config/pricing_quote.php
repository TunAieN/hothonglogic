<?php

return [
    // Explicit project-owner approval (03/12/2026). Does not mutate these retail schedules.
    'public_rate_ids' => [851, 852],
    'allow_public_staging' => true,
    // Approved warehouse -> existing GHN shop mappings only. No production default.
    'warehouse_pickups' => json_decode((string) env('GHN_QUOTE_WAREHOUSE_PICKUPS', '{}'), true) ?: [],
    // Null means carrier reference only, never an assumed customer selling price.
    'domestic_sale_policy' => env('GHN_QUOTE_CUSTOMER_FEE_POLICY'),
];
