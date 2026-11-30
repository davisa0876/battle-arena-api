<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bref's PHP-FPM bridge reports 127.0.0.1 as REMOTE_ADDR. The real peer address is in the
 * request context that API Gateway builds and Bref passes as LAMBDA_REQUEST_CONTEXT, a server
 * variable that request headers cannot set (they are prefixed with HTTP_).
 *
 * No effect outside Lambda.
 */
final class UseLambdaSourceIp
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $context = $request->server->get('LAMBDA_REQUEST_CONTEXT');

        if (is_string($context)) {
            $decoded = json_decode($context, true);
            $sourceIp = $decoded['http']['sourceIp'] ?? null;

            if (is_string($sourceIp) && filter_var($sourceIp, FILTER_VALIDATE_IP) !== false) {
                $request->server->set('REMOTE_ADDR', $sourceIp);
            }
        }

        return $next($request);
    }
}
