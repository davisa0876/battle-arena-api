<?php

/*
| The client IP on Lambda comes from the API Gateway request context
| (App\Http\Middleware\UseLambdaSourceIp), not from client-controllable headers.
|
| This list must not be empty: the Bref bridge would otherwise trust every address,
| letting callers spoof X-Forwarded-For (rate limiting) and X-Forwarded-Host.
| The default trusts only the loopback address. Add real proxies explicitly.
*/

return [
    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1')),
    ))) ?: ['127.0.0.1'],
];
