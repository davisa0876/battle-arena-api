<?php

namespace App\Application\GameRules\Enums;

enum BaselineSeedStatus: string
{
    case Created = 'created';
    case AlreadyActive = 'already_active';

    /** A ruleset is active and its values differ from config. It was left untouched. */
    case DiffersFromConfig = 'differs_from_config';
}
