<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default catalog provider
    |--------------------------------------------------------------------------
    |
    | Provider implementations must map into ExternalCreatureData. The HTTP API
    | never returns raw upstream payloads.
    |
    */

    'default_provider' => env('CREATURE_CATALOG_PROVIDER', 'pokeapi'),

    'providers' => [
        'pokeapi' => [
            'base_url' => env('POKEAPI_BASE_URL', 'https://pokeapi.co/api/v2'),
            // Per-request HTTP timeout. Keep well under Console Lambda 300s when combined with
            // bounded retries + combat batch size (default 5).
            'timeout_seconds' => (float) env('POKEAPI_TIMEOUT_SECONDS', 15),
            // Total attempts (not additional retries). Transient timeouts/5xx/429 use exponential
            // backoff with jitter based on retry_sleep_ms.
            'retry_times' => (int) env('POKEAPI_RETRY_TIMES', 3),
            'retry_sleep_ms' => (int) env('POKEAPI_RETRY_SLEEP_MS', 200),
            'retry_sleep_max_ms' => (int) env('POKEAPI_RETRY_SLEEP_MAX_MS', 2000),
            'retry_jitter_ms' => (int) env('POKEAPI_RETRY_JITTER_MS', 100),
            'request_delay_ms' => (int) env('POKEAPI_REQUEST_DELAY_MS', 100),
            'cache_ttl_seconds' => (int) env('POKEAPI_CACHE_TTL_SECONDS', 3600),
            // Default array: keep bulky PokéAPI JSON off Redis (Upstash free-tier).
            // Scoped to the PHP process / Lambda invocation; Redis stays for sessions/runtime.
            'cache_store' => env('POKEAPI_CACHE_STORE', 'array'),
        ],
    ],

];
