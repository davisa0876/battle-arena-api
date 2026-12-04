<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The HTTP API stays reachable without the edge WAF, so admin requests must prove they came through
 * the CDN, which adds a secret origin header. Only then is the CDN's viewer address believed;
 * X-Forwarded-For is never read.
 *
 * In production a missing or short secret closes the surface. Elsewhere an empty secret means
 * there is no CDN in front.
 */
final class VerifyAdminOrigin
{
    public const SECRET_HEADER = 'X-Origin-Verify';

    public const VIEWER_HEADER = 'CloudFront-Viewer-Address';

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

        $viewer = $this->viewerIp((string) $request->headers->get(self::VIEWER_HEADER));
        if ($viewer !== null) {
            $request->server->set('REMOTE_ADDR', $viewer);
        }

        return $next($request);
    }

    /** The header is "address:port"; an IPv6 address is not bracketed. */
    private function viewerIp(string $value): ?string
    {
        $separator = strrpos($value, ':');
        if ($separator === false) {
            return null;
        }

        $ip = trim(substr($value, 0, $separator), '[]');

        return filter_var($ip, FILTER_VALIDATE_IP) === false ? null : $ip;
    }
}
