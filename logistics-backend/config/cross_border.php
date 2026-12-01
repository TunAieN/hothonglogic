<?php

return [
    'enabled' => filter_var(env('CROSS_BORDER_SHIPPING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'partner_cost_enabled' => filter_var(env('CROSS_BORDER_PARTNER_COST_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'customer_billing_enabled' => filter_var(env('CROSS_BORDER_CUSTOMER_BILLING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
