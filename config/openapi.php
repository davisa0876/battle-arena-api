<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public OpenAPI server URL
    |--------------------------------------------------------------------------
    |
    | Used by GET /api/swagger.json (and therefore Swagger UI Try-it-out).
    | In AWS this must be the HTTP API execute-api origin, not CloudFront and
    | not localhost. Falls back to L5_SWAGGER_CONST_HOST, then APP_URL.
    |
    */
    'server_url' => rtrim((string) env(
        'OPENAPI_SERVER_URL',
        env('L5_SWAGGER_CONST_HOST', env('APP_URL', 'http://localhost:8000')),
    ), '/'),

    /*
    |--------------------------------------------------------------------------
    | Packaged OpenAPI document (build-time)
    |--------------------------------------------------------------------------
    |
    | Written by `php artisan openapi:sync` during CI/Lambda packaging. Served
    | from the application package path (not storage_path()) so Bref's /tmp
    | remapping never hides the file.
    |
    */
    'packaged_json' => base_path('storage/api-docs/api-docs.json'),
    'packaged_yaml' => base_path('storage/api-docs/api-docs.yaml'),

];
