<?php

namespace App\Application\GameRules;

use App\Domain\GameRules\GameRuleset;

/** The ruleset in force for one request, with the identity matches pin. */
final readonly class ResolvedGameRules
{
    public function __construct(
        public int $rulesetId,
        public int $revision,
        public GameRuleset $ruleset,
    ) {}
}
