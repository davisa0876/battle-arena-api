<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The HTTP API stays reachable without the edge WAF, so admin requests must prove they came through
 * the CDN, which adds a secret origin header. Only then is the viewer address believed, from the
 * header the CDN's viewer-request function overwrites. X-Forwarded-For and CloudFront-Viewer-Address
 * are never read: the first is client-extensible and the second is not guaranteed to be overwritten
 * with the origin request policy in use.
 *
 * In production a missing or short secret closes the surface, and so does a missing viewer address
 * (the edge function is not attached). Elsewhere an empty secret means there is no CDN in front.
 */
final class VerifyAdminOrigin
{
    public const SECRET_HEADER = 'X-Origin-Verify';

    public const VIEWER_HEADER = 'X-Admin-Viewer-IP';

    private const MINIMUM_SECRET_LENGTH = 32;

    public function __construct(private readonly bool $production) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('admin.origin_secret');

        if ($secret === '' && ! $this->production) {
            return $next($request);
        }

        if (strlen($secret) < self::MINIMUM_SECRET_LENGTH
            || ! hash_equals($secret, (string) $request->headers->get(self::SECRET_HEADER))) {
            throw new NotFoundHttpException;
        }

        $viewer = filter_var((string) $request->headers->get(self::VIEWER_HEADER), FILTER_VALIDATE_IP);

        if ($viewer !== false) {
            $request->server->set('REMOTE_ADDR', $viewer);
        } elseif ($this->production) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
