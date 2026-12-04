<?php

namespace App\Http\Middleware\Admin;

use App\Application\Admin\Auth\AdminSessionService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires an active, MFA-verified administrator. Used instead of `auth:admin`, which would
 * switch the application's default guard.
 */
class EnsureAdminAuthenticated
{
    public function __construct(
        private readonly AdminSessionService $sessions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $this->sessions->currentAdmin($request) ?? throw new AuthenticationException;

        $request->setUserResolver(static fn () => $admin);

        return $next($request);
    }
}
