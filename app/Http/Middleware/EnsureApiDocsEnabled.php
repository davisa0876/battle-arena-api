<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides every API documentation route (404) unless `app.api_docs_enabled` is true.
 */
final class EnsureApiDocsEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('app.api_docs_enabled') === true, 404);

        return $next($request);
    }
}
