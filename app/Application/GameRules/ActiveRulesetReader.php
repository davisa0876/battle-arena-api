<?php

namespace App\Application\GameRules;

use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Exceptions\InvalidGameRulesetException;
use App\Domain\GameRules\GameRuleset;
use App\Domain\GameRules\Models\ActiveGameRuleset;
use App\Domain\GameRules\Models\GameRulesetRecord;

/**
 * Loads the stored ruleset in force. Gameplay does not read from here yet: `config/game.php`
 * stays authoritative until the provider cutover (checkpoint ADM-04).
 */
class ActiveRulesetReader
{
    public function record(RulesetScope $scope = RulesetScope::BattleArena): ?GameRulesetRecord
    {
        return ActiveGameRuleset::forScope($scope)?->ruleset;
    }

    /**
     * @throws InvalidGameRulesetException when the stored values are invalid or were altered
     */
    public function verified(GameRulesetRecord $record): GameRuleset
    {
        $ruleset = $record->toRuleset();

        if (! hash_equals($record->checksum, $ruleset->checksum())) {
            throw new InvalidGameRulesetException(["revision {$record->revision}: checksum mismatch"]);
        }

        return $ruleset;
    }
}
