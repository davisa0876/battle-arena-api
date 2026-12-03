<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Swaps the session configuration (cookie, scope, lifetime) before StartSession runs, then
 * restores it. Cached session and guard instances are dropped on both sides so a reused
 * application container can never carry one identity's session into the other.
 */
class UseAdminSession
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $original = (array) config('session');
        config(['session' => array_merge($original, (array) config('admin.session'))]);
        $this->forgetResolved();

        try {
            return $next($request);
        } finally {
            config(['session' => $original]);
            $this->forgetResolved();
        }
    }

    private function forgetResolved(): void
    {
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
    }
}
