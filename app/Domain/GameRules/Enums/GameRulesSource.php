<?php

namespace App\Domain\GameRules\Enums;

/** Where gameplay values come from at runtime. No automatic fallback in either direction. */
enum GameRulesSource: string
{
    case Config = 'config';
    case Database = 'database';
}
