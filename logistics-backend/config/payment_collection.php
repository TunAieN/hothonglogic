<?php

return [
    'cod' => env('PAYMENT_COD_ENABLED', false),
    // Accepts a checkout preference. Voucher approval and dispatch have separate gates.
    'cod_checkout' => env('PAYMENT_COD_CHECKOUT_ENABLED'),
    // Apply the full VIP approval policy to inherited COD for these accounts only.
    'checkout_cod_approval_accounts' => array_values(array_filter(array_map('trim',
        explode(',', (string) env('PAYMENT_CHECKOUT_COD_APPROVAL_ACCOUNT_IDS', ''))))),
    'postpaid' => env('PAYMENT_POSTPAID_ENABLED', false),
    'pickup' => env('PAYMENT_PICKUP_COLLECTION_ENABLED', false),
    'deposit_cod' => env('PAYMENT_DEPOSIT_COD_ENABLED', false),
    // Deployments must set the limit agreed with their carrier/shop.
    'cod_limit_vnd' => (int) env('PAYMENT_COD_LIMIT_VND', 0),
    'vip_cod' => env('PAYMENT_VIP_COD_ENABLED', false),
    'vip_cod_carrier_limit_vnd' => (int) env('PAYMENT_VIP_COD_CARRIER_LIMIT_VND', 0),
    'vip_cod_staging_limit_vnd' => (int) env('PAYMENT_VIP_COD_STAGING_LIMIT_VND', 0),
    'ghn_cod_qa_reconciliation' => env('GHN_COD_QA_RECONCILIATION_ENABLED', false),
    'ghn_cod_qa_post_payments' => env('GHN_COD_QA_POST_PAYMENTS_ENABLED', false),
];
