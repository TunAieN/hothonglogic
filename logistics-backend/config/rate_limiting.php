<?php

return [
    // Opt-in only: the development server serves this working tree directly.
    'enabled' => (bool) env('ATOMIC_RATE_LIMITER_ENABLED', false),
    'path' => storage_path('framework/rate-limiter'),
    'policy_version' => 'admission-v1',
    'lock_timeout_ms' => 1000,
    'max_keys_per_bucket' => 256,
    'graphql_actor_policy' => (bool) env('ATOMIC_GRAPHQL_ACTOR_QUOTA_ENABLED', false),
    // No production policy is implicitly selected. Required when actor policy is enabled.
    'graphql_aggregate_ip_limit' => env('ATOMIC_GRAPHQL_AGGREGATE_IP_LIMIT'),
    'graphql_preauth_ip_limit' => env('ATOMIC_GRAPHQL_PREAUTH_IP_LIMIT'),
];
