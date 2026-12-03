<?php

namespace App\Http\Middleware\Admin;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Admin mutations always require the session token in `X-CSRF-TOKEN`.
 *
 * The framework's Sec-Fetch-Site shortcut is disabled because the admin shares an origin
 * with the public portfolio, and the unit-test bypass is disabled so tests exercise the
 * real rule. No XSRF cookie is set: the token is delivered in JSON bodies, which keeps it
 * separate from the player's XSRF-TOKEN cookie.
 */
class PreventAdminRequestForgery extends PreventRequestForgery
{
    protected $addHttpCookie = false;

    protected function hasValidOrigin($request)
    {
        return false;
    }

    protected function runningUnitTests()
    {
        return false;
    }
}
