<?php

namespace App\Domain\GameRules\Enums;

enum RulesetStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Retired = 'retired';
}
