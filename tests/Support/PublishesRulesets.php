<?php

namespace Tests\Support;

use App\Application\GameRules\BaselineRulesetSeeder;
use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Enums\RulesetSource;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\GameRuleset;
use App\Domain\GameRules\Models\ActiveGameRuleset;
use App\Domain\GameRules\Models\GameRulesetRecord;

/** Test-only shortcuts to put rulesets in force without the (later) publication workflow. */
trait PublishesRulesets
{
    /** Seeds the baseline from the current config and returns it. */
    protected function seedBaselineRuleset(): GameRulesetRecord
    {
        return app(BaselineRulesetSeeder::class)->seed()->record;
    }

    /**
     * Publishes a new revision on top of the active one and activates it.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change  receives and returns the payload
     */
    protected function publishRuleset(callable $change, ?string $combatVersion = null): GameRulesetRecord
    {
        $active = ActiveGameRuleset::forScope(RulesetScope::BattleArena);
        $parent = $active->ruleset;
        $ruleset = GameRuleset::fromPayload(
            $parent->schema_version,
            $parent->public_rules_version,
            $combatVersion ?? $parent->combat_rules_version,
            $change($parent->payload),
        );

        $record = GameRulesetRecord::query()->create([
            'scope' => RulesetScope::BattleArena,
            'revision' => $parent->revision + 1,
            'schema_version' => $ruleset->schemaVersion,
            'public_rules_version' => $ruleset->publicRulesVersion,
            'combat_rules_version' => $ruleset->combatRulesVersion,
            'status' => RulesetStatus::Published,
            'source' => RulesetSource::Draft,
            'parent_id' => $parent->id,
            'payload' => $ruleset->payload,
            'checksum' => $ruleset->checksum(),
            'change_reason' => 'test publication',
            'published_at' => now(),
        ]);
        $active->update(['ruleset_id' => $record->id, 'lock_version' => $active->lock_version + 1]);

        return $record;
    }
}
