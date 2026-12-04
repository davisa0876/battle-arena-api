<?php

namespace App\Domain\GameRules\Enums;

/** How a revision came to exist. */
enum RulesetSource: string
{
    case Baseline = 'baseline';
    case Draft = 'draft';
    case Rollback = 'rollback';
}
