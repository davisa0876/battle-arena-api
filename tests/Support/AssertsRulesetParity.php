<?php

namespace Tests\Support;

use App\Application\Battles\PveRulesProvider;
use App\Application\Game\GameRulesService;
use App\Domain\Battle\BattleEligibilityPolicy;
use App\Domain\Battle\BattleRewardPolicy;
use App\Domain\GameRules\GameRuleset;
use App\Domain\GameRules\Schema\GameRulesetSchemaV1;
use App\Domain\Progression\TrainerProgressionService;
use App\Domain\Selection\CreatureSelectionPolicy;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;

/**
 * Proves that the existing gameplay services behave identically when every gameplay value comes
 * from a ruleset instead of `config/game.php`.
 */
trait AssertsRulesetParity
{
    private function assertParityWithConfig(GameRuleset $ruleset): void
    {
        /** @var array<string, mixed> $game */
        $game = config('game');
        $overlaid = new Repository(['game' => $ruleset->overlayOn($this->operationalOnly($game))]);
        $configured = new Repository(['game' => $game]);

        // Values, types and key order, section by section.
        $this->assertSame($game['rules_version'], $overlaid->get('game.rules_version'));
        $this->assertSame($game['pve']['rules_version'], $overlaid->get('game.pve.rules_version'));
        foreach (['progression', 'selection', 'battle', 'starters'] as $section) {
            $this->assertSame($game[$section], $overlaid->get("game.{$section}"), $section);
        }
        foreach (array_keys($ruleset->payload['pve']) as $key) {
            $this->assertSame($game['pve'][$key], $overlaid->get("game.pve.{$key}"), "pve.{$key}");
        }

        $this->assertSame($this->behaviour($configured), $this->behaviour($overlaid));
    }

    /**
     * @param  array<string, mixed>  $game
     * @return array<string, mixed>
     */
    private function operationalOnly(array $game): array
    {
        $base = array_intersect_key($game, array_flip(GameRulesetSchemaV1::OPERATIONAL_KEYS));
        $base['pve'] = array_intersect_key($game['pve'], array_flip(GameRulesetSchemaV1::OPERATIONAL_PVE_KEYS));

        return $base;
    }

    /** @return array<string, mixed> */
    private function behaviour(Repository $config): array
    {
        $pve = new PveRulesProvider($config);
        $progression = new TrainerProgressionService($config, app(DatabaseManager::class));
        $selection = new CreatureSelectionPolicy($config);
        $eligibility = new BattleEligibilityPolicy($config);
        $rewards = new BattleRewardPolicy($config);

        $levels = [];
        foreach (range(1, $progression->maxLevel()) as $level) {
            $levels[$level] = [
                $progression->totalXpForLevel($level),
                $progression->xpToAdvance($level),
                $selection->stage1Allowance($level),
                $selection->stage2Allowance($level),
                $eligibility->canEnterPve($level),
                $eligibility->canEnterPvp($level),
            ];
        }

        return [
            'combat_rules' => $pve->rules()->toArray(),
            'combat_rules_input' => $pve->rulesArray(),
            'difficulties' => [$pve->difficulties(), $pve->defaultDifficulty()],
            'opponents' => $pve->opponentCreatureSlugs(),
            'limits' => [$pve->maxMoves(), $pve->maxConcurrentActive()],
            'rewards' => $rewards->allRewards(),
            'levels' => $levels,
            'public_document' => (new GameRulesService($config, $progression, $selection, $eligibility, $rewards))->rules(),
        ];
    }
}
