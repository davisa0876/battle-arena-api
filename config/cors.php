<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_filter(array_map(
        static fn (string $origin): string => trim($origin),
        explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))
    ))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    // Seconds a browser may cache a preflight. 0 locally; production sets it to avoid extra invocations.
    'max_age' => (int) env('CORS_MAX_AGE', 0),
    'supports_credentials' => true,
];
