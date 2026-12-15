<?php

// Dedicated connections; never change the application's cache/session/queue drivers.
$connection = static fn (string $prefix) => [
    'host' => env($prefix.'_HOST'),
    'port' => env($prefix.'_PORT'),
    'username' => env($prefix.'_USERNAME'),
    'password' => env($prefix.'_PASSWORD'),
    'namespace' => env($prefix.'_NAMESPACE'),
    'epoch' => env($prefix.'_EPOCH'),
    'run_id' => env($prefix.'_RUN_ID'),
];

return [
    'limiter' => $connection('LIMITER_REDIS'),
    'session_protection' => (bool) env('CUSTOMER_SESSION_REVOCATION_ENABLED', false),
    'sessions' => $connection('SESSION_REVOCATION_REDIS'),
];
