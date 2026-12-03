<?php

use App\Domain\GameRules\Enums\GameRulesSource;

return [

    /*
    |--------------------------------------------------------------------------
    | Gameplay rules source (ADM-04)
    |--------------------------------------------------------------------------
    |
    | `config`: gameplay values come from config/game.php (default; the only mode in production
    | until the owner approves the switch). `database`: the active published ruleset replaces every
    | gameplay value for the request; no ruleset or an invalid one answers 503
    | `game_rules_unavailable`. An unknown value is a configuration error, never a silent fallback.
    | Keep this key out of config/game.php: that file only holds values a ruleset may own.
    */
    'source' => env('GAME_RULES_SOURCE', GameRulesSource::Config->value),

];
