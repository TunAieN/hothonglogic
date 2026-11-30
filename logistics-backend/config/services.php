<?php

$ghnMode = strtolower(trim((string) env('GHN_MODE', 'preview')));
$ghnStagingToken = env('GHN_STAGING_TOKEN');
$ghnStagingShop = (int) env('GHN_STAGING_SANDBOX_SHOP_ID', 242498);
$ghnStagingDistrict = (int) env('GHN_STAGING_SANDBOX_DISTRICT_ID', 0);
$ghnStagingWard = (string) env('GHN_STAGING_SANDBOX_WARD_CODE', '');

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'ghn' => [
        'mode' => $ghnMode,
        'base_url' => env('GHN_BASE_URL', 'https://online-gateway.ghn.vn/shiip/public-api'),
        'test_base_url' => env('GHN_TEST_BASE_URL', 'https://dev-online-gateway.ghn.vn/shiip/public-api'),
        'token' => $ghnMode === 'test' ? $ghnStagingToken : env('GHN_TOKEN'),
        'staging_probe_token' => $ghnStagingToken,
        'staging_probe_create_enabled' => env('GHN_STAGING_SANDBOX_CREATE_ENABLED', false),
        'staging_probe_cod_limit' => (int) env('GHN_STAGING_SANDBOX_COD_LIMIT_VND', 0),
        'staging_probe_fixture' => env('GHN_STAGING_SANDBOX_FIXTURE'),
        'pilot_account_ids' => explode(',', (string) env('GHN_STAGING_PILOT_ACCOUNT_IDS', '')),
        'pilot_cod_limit_vnd' => (int) env('GHN_STAGING_PILOT_COD_LIMIT_VND', 0),
        'staging_task_label_enabled' => env('GHN_STAGING_TASK_LABEL_ENABLED', false),
        'staging_warehouse_pickups' => json_decode((string) env('GHN_STAGING_WAREHOUSE_PICKUPS', '{}'), true) ?: [],
        'staging_recipient_account_ids' => array_values(array_filter(array_map(
            static fn (string $id): int => ctype_digit(trim($id)) ? (int) trim($id) : 0,
            explode(',', (string) env('GHN_STAGING_RECIPIENT_ACCOUNT_IDS', '')),
        ))),
        'staging_probe_shop_id' => $ghnStagingShop,
        'staging_probe_district_id' => $ghnStagingDistrict,
        'staging_probe_ward_code' => $ghnStagingWard,
        'shop_id' => $ghnMode === 'test' ? $ghnStagingShop : env('GHN_SHOP_ID'),
        'from_district_id' => $ghnMode === 'test' ? $ghnStagingDistrict : env('GHN_FROM_DISTRICT_ID'),
        'from_ward_code' => $ghnMode === 'test' ? $ghnStagingWard : env('GHN_FROM_WARD_CODE'),
        'staging_credentials_confirmed' => env('GHN_STAGING_CREDENTIALS_CONFIRMED', false),
        'staging_create_order_enabled' => env('GHN_STAGING_CREATE_ORDER_ENABLED', false),
        'staging_webhook_enabled' => env('GHN_STAGING_WEBHOOK_ENABLED', false),
        'staging_webhook_secret' => env('GHN_STAGING_WEBHOOK_SECRET'),
        'demo_simulation_enabled' => env('GHN_DEMO_SIMULATION_ENABLED', false),
        'max_insurance_value' => 5_000_000,
    ],

];
