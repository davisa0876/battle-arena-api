<?php

namespace App\Application\GameRules;

use App\Application\GameRules\Enums\BaselineSeedStatus;
use App\Domain\GameRules\Models\GameRulesetRecord;

final readonly class BaselineSeedResult
{
    public function __construct(
        public BaselineSeedStatus $status,
        public GameRulesetRecord $record,
    ) {}
}
