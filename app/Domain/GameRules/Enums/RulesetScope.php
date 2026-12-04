<?php

namespace App\Domain\GameRules\Enums;

/** Independent rules lines, each with its own revision sequence and active pointer. */
enum RulesetScope: string
{
    case BattleArena = 'battle_arena';
}
