<?php

namespace Tests\Feature\Characterization;

use Tests\Support\PublishesRulesets;

/** The same golden replay with the stored baseline ruleset in force: nothing about the match may change. */
class PvpReplayDatabaseSourceTest extends PvpReplayTest
{
    use PublishesRulesets;

    protected function prepareRulesSource(): void
    {
        $this->seedBaselineRuleset();
        config(['game_rules.source' => 'database']);
    }
}
