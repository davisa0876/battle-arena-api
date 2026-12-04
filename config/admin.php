<?php

/*
|--------------------------------------------------------------------------
| Administration surface (/api/admin/*)
|--------------------------------------------------------------------------
|
| Operational settings only; gameplay values never live here.
| The surface is closed (404) unless ADMIN_ENABLED=true, so a deploy cannot
| expose it before authentication has been verified in that environment.
|
*/

return [

    'enabled' => (bool) env('ADMIN_ENABLED', false),

    // Shared secret the CDN adds to admin origin requests. Required (32+ characters) in production.
    'origin_secret' => env('ADMIN_ORIGIN_SECRET'),

    // Overrides applied to config/session.php for admin requests only, so admin and player
    // sessions never share a cookie. Path scoping keeps the cookie off player routes.
    'session' => [
        'cookie' => env('ADMIN_SESSION_COOKIE', 'ba_admin_session'),
        'path' => '/api/admin',
        'domain' => null,
        'secure' => (bool) env('ADMIN_SESSION_SECURE', env('APP_ENV', 'production') === 'production'),
        'http_only' => true,
        'same_site' => 'strict',
        'partitioned' => false,
        // Idle timeout in minutes.
        'lifetime' => (int) env('ADMIN_SESSION_IDLE_MINUTES', 30),
        'expire_on_close' => true,
    ],

    // Hard cap on a signed-in session regardless of activity.
    'absolute_lifetime_minutes' => (int) env('ADMIN_SESSION_ABSOLUTE_MINUTES', 480),

    // Time allowed between the password step and the MFA step.
    'mfa_pending_minutes' => 5,

    'mfa_issuer' => env('ADMIN_MFA_ISSUER', '76Techs Admin'),

    'password_min_length' => 14,

    'rate_limits' => [
        'login_per_minute' => 5,
        'login_per_minute_per_ip' => 20,
        'mfa_per_minute' => 5,
        'session_per_minute' => 60,
    ],

];
