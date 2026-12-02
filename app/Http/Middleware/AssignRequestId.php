<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures every API response carries a correlation id clients can preserve in errors.
 * Prefers an inbound X-Request-Id / X-Correlation-Id when present and well-formed.
 */
final class AssignRequestId
{
    private const HEADER = 'X-Request-Id';

    private const MAX_LENGTH = 128;

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = $request->headers->get('X-Request-Id')
            ?? $request->headers->get('X-Correlation-Id');

        $requestId = $this->normalize($incoming) ?? (string) Str::uuid();
        $request->attributes->set('request_id', $requestId);
        $request->headers->set(self::HEADER, $requestId);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }

    private function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_LENGTH) {
            return null;
        }

        // Reject characters that would break logs or headers.
        if (preg_match('/^[A-Za-z0-9._:-]+$/', $trimmed) !== 1) {
            return null;
        }

        return $trimmed;
    }
}
