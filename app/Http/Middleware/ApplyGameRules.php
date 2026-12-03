<?php

namespace App\Http\Middleware;

use App\Application\GameRules\Exceptions\GameRulesUnavailableException;
use App\Application\GameRules\GameRulesProvider;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the gameplay ruleset before any controller, request validation or service reads it.
 * Answers 503 `game_rules_unavailable` when the database source has nothing usable.
 */
final class ApplyGameRules
{
    public function __construct(private readonly GameRulesProvider $rules) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $this->rules->refresh();
        } catch (GameRulesUnavailableException) {
            return response()->json(
                ['message' => __('api.game_rules_unavailable'), 'code' => 'game_rules_unavailable'],
                503,
                ['Retry-After' => '5'],
            );
        }

        return $next($request);
    }
}
