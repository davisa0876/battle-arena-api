<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EnsureAdminEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('admin.enabled') !== true) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
