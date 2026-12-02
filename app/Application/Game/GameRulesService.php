<?php

namespace App\Application\Game;

use App\Domain\Battle\BattleEligibilityPolicy;
use App\Domain\Battle\BattleRewardPolicy;
use App\Domain\Progression\TrainerProgressionService;
use App\Domain\Selection\CreatureSelectionPolicy;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Public, config-derived rules document so clients display server values instead of hardcoding them.
 */
class GameRulesService
{
    public function __construct(
        private readonly Config $config,
        private readonly TrainerProgressionService $progression,
        private readonly CreatureSelectionPolicy $selection,
        private readonly BattleEligibilityPolicy $battleEligibility,
        private readonly BattleRewardPolicy $battleRewards,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $sampleLevels = max(1, (int) $this->config->get('game.progression.curve_sample_levels', 20));
        $curve = [];
        $selectionSamples = [];

        for ($level = 1; $level <= $sampleLevels; $level++) {
            $curve[] = [
                'level' => $level,
                'xp_to_advance' => $this->progression->xpToAdvance($level),
                'total_xp_required' => $this->progression->totalXpForLevel($level),
            ];
            $selectionSamples[] = [
                'trainer_level' => $level,
                'stage_1_allowance' => $this->selection->stage1Allowance($level),
                'stage_2_allowance' => $this->selection->stage2Allowance($level),
            ];
        }

        return [
            'rules_version' => (string) $this->config->get('game.rules_version'),
            'version' => (string) $this->config->get('game.rules_version'),
            'features' => (array) $this->config->get('game.features', []),
            'trainer' => [
                'starting_level' => (int) $this->config->get('game.progression.starting_level', 1),
                'starting_xp' => (int) $this->config->get('game.progression.starting_xp', 0),
                'xp_increment_per_level' => $this->progression->xpIncrementPerLevel(),
                'max_level' => $this->progression->maxLevel(),
                'formula' => (string) $this->config->get('game.progression.formula'),
                'curve' => $curve,
            ],
            'progression' => [
                'starting_level' => (int) $this->config->get('game.progression.starting_level', 1),
                'starting_xp' => (int) $this->config->get('game.progression.starting_xp', 0),
                'xp_increment_per_level' => $this->progression->xpIncrementPerLevel(),
                // Backward-compatible aliases for older clients during transition.
                'xp_base' => $this->progression->xpIncrementPerLevel(),
                'xp_growth' => null,
                'max_level' => $this->progression->maxLevel(),
                'formula' => (string) $this->config->get('game.progression.formula'),
                'curve' => $curve,
            ],
            'selection' => [
                'stage_1' => (array) $this->config->get('game.selection.stage_1', []),
                'stage_2' => (array) $this->config->get('game.selection.stage_2', []),
                'stage_3' => (array) $this->config->get('game.selection.stage_3', []),
                'samples' => $selectionSamples,
            ],
            'battle' => [
                'pve_min_trainer_level' => $this->battleEligibility->pveMinTrainerLevel(),
                'pvp_min_trainer_level' => $this->battleEligibility->pvpMinTrainerLevel(),
                'pvp_online_presence' => [
                    'while_authenticated' => (bool) $this->config->get('game.battle.pvp_online_presence.while_authenticated', true),
                    'requires_pvp_min_level' => (bool) $this->config->get('game.battle.pvp_online_presence.requires_pvp_min_level', true),
                    'requires_pvp_screen' => (bool) $this->config->get('game.battle.pvp_online_presence.requires_pvp_screen', false),
                ],
                'rewards' => $this->battleRewards->allRewards(),
                // Mirrors features.pve so clients have a single playable signal.
                'playable' => (bool) $this->config->get('game.features.pve', false),
            ],
            'pve' => [
                'rules_version' => (string) $this->config->get('game.pve.rules_version', 'pve-0.1'),
                'version_group' => (string) $this->config->get('game.pve.version_group', 'scarlet-violet'),
                'learn_methods' => $this->pveLearnMethods(),
                'stamina_max' => (int) $this->config->get('game.pve.stamina_max', 100),
                'defense' => (array) $this->config->get('game.pve.defense', []),
                'basic_strike' => (array) $this->config->get('game.pve.basic_strike', []),
                'difficulties' => array_values((array) $this->config->get('game.pve.difficulties', [])),
                'playable' => (bool) $this->config->get('game.features.pve', false),
            ],
            'starters' => [
                'creature_slugs' => array_values((array) $this->config->get('game.starters.creature_slugs', [])),
            ],
            'avatar' => [
                'max_upload_kb' => (int) $this->config->get('game.avatar.max_upload_kb'),
                'max_dimension' => (int) $this->config->get('game.avatar.max_dimension'),
                'min_dimension' => (int) $this->config->get('game.avatar.min_dimension', 32),
                'output_dimension' => (int) $this->config->get('game.avatar.output_dimension'),
                // Null when no edge body ceiling is configured (local Compose).
                'max_request_body_kb' => $this->nullablePositiveInt($this->config->get('game.avatar.max_request_body_kb')),
                'allowed_mime_types' => array_values((array) $this->config->get('game.avatar.allowed_mime_types', [])),
            ],
        ];
    }

    private function nullablePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    /**
     * @return list<string>
     */
    private function pveLearnMethods(): array
    {
        $raw = $this->config->get('game.pve.learn_methods', ['level-up']);
        if (! is_array($raw)) {
            return ['level-up'];
        }

        $methods = [];
        foreach ($raw as $method) {
            $trimmed = trim((string) $method);
            if ($trimmed !== '') {
                $methods[] = $trimmed;
            }
        }

        return array_values(array_unique($methods));
    }
}
