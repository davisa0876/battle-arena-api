<?php

namespace App\Http\Middleware;

use App\Application\Pvp\Exceptions\PvpLobbyException;
use App\Application\Pvp\PvpFeatureGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses every PvP route with the standard error envelope while PvP is disabled,
 * before throttling, validation or any lookup runs.
 */
final class EnsurePvpEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! PvpFeatureGate::enabled()) {
            $error = PvpLobbyException::disabled();

            return response()->json(['message' => $error->getMessage(), 'code' => $error->errorCode], $error->status);
        }

        return $next($request);
    }
}
