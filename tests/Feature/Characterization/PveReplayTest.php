<?php

namespace Tests\Feature\Characterization;

use App\Domain\Battle\Models\BattleEventRecord;
use App\Domain\Battle\Models\PveBattle;
use App\Domain\Creatures\Models\Creature;
use App\Domain\OwnedCreatures\Models\OwnedCreature;
use App\Domain\Progression\Models\PlayerXpEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ComparesGoldenFiles;
use Tests\Support\MakesPlayers;
use Tests\Support\SeedsCombatCatalog;
use Tests\TestCase;

/**
 * Replays a whole PvE match from a fixed RNG seed with a scripted player.
 */
class PveReplayTest extends TestCase
{
    use ComparesGoldenFiles;
    use MakesPlayers;
    use RefreshDatabase;
    use SeedsCombatCatalog;

    /**
     * @return array<string, array{string, string, string, string, array<string, mixed>}>
     */
    public static function seededMatches(): array
    {
        return [
            'easy' => ['easy', 'easy', 'squirtle', 'characterization-pve-easy', []],
            'normal' => ['normal', 'normal', 'bulbasaur', 'characterization-pve-normal', []],
            // Matches written without rule keys run on BattleRules::defaults(); release A pinned them to the neutral chart.
            'null snapshot' => ['legacy_null', 'easy', 'squirtle', 'characterization-pve-legacy', ['rules_snapshot' => null, 'type_chart_version' => 'neutral']],
            'seeder snapshot' => ['legacy_seeder', 'normal', 'bulbasaur', 'characterization-pve-legacy', ['rules_snapshot' => ['seed' => 'pvp_preview'], 'type_chart_version' => 'neutral']],
        ];
    }

    /** Hook for the database-source twin of this test; config is the source here. */
    protected function prepareRulesSource(): void {}

    #[DataProvider('seededMatches')]
    public function test_seeded_match_replays_identically(string $golden, string $difficulty, string $opponent, string $seed, array $overrides): void
    {
        $this->seedCombatCatalog();
        config(['game.pve.opponent_creature_slugs' => [$opponent]]);
        $this->prepareRulesSource();
        $user = $this->makePlayer();
        $owned = OwnedCreature::factory()->create([
            'user_id' => $user->id,
            'creature_id' => Creature::query()->where('slug', 'charmander')->value('id'),
            'level' => 5,
            'is_active' => true,
        ]);
        $headers = $this->bearerFor($user);

        $battleId = $this->postJson('/api/pve/battles', ['owned_creature_id' => $owned->id, 'difficulty' => $difficulty], $headers)
            ->assertCreated()->json('data.id');
        // Starting a PvE match draws nothing from the RNG, so the seed can be fixed afterwards.
        PveBattle::query()->findOrFail($battleId)->forceFill(['rng_seed' => $seed] + $overrides)->save();

        $defenses = ['block', 'dodge', 'endure', 'recover', 'heal'];
        for ($turn = 0; $turn < 100; $turn++) {
            $state = $this->getJson("/api/pve/battles/{$battleId}", $headers)->assertOk()->json('data');
            if ($state['phase'] === 'finished') {
                break;
            }
            $turnHeaders = $headers + ['Idempotency-Key' => 'turn-'.$turn];
            if ($state['phase'] === 'awaiting_player_attack') {
                $moves = collect($state['player']['moves']);
                $usable = $moves->firstWhere('can_use', true);
                $payload = match (true) {
                    $usable !== null => ['move_id' => $usable['id']],
                    $moves->contains(fn (array $m): bool => $m['pp']['current'] > 0) => ['recover' => true],
                    default => ['basic_strike' => true],
                };
                $this->withHeaders($turnHeaders)
                    ->postJson("/api/pve/battles/{$battleId}/attack", $payload + ['expected_version' => $state['version']])
                    ->assertOk();

                continue;
            }

            // Rotate through the defenses, falling back to the free one when stamina is short.
            $payload = ['expected_version' => $state['version']];
            $response = $this->withHeaders($turnHeaders)
                ->postJson("/api/pve/battles/{$battleId}/defend", $payload + ['defense' => $defenses[$turn % 5]]);
            if (! $response->isOk()) {
                $this->withHeaders($headers + ['Idempotency-Key' => 'fallback-'.$turn])
                    ->postJson("/api/pve/battles/{$battleId}/defend", $payload + ['defense' => 'endure'])
                    ->assertOk();
            }
        }

        $battle = PveBattle::query()->findOrFail($battleId);
        $this->assertSame(PveBattle::STATUS_FINISHED, $battle->status);

        $this->assertMatchesGolden("pve_replay_{$golden}.json", $this->goldenJson([
            'events' => BattleEventRecord::query()->where('battle_id', $battleId)->orderBy('sequence')->get()
                ->map(fn (BattleEventRecord $e): array => [
                    'sequence' => $e->sequence, 'type' => $e->type, 'actor' => $e->actor, 'target' => $e->target, 'payload' => $e->payload,
                ])->all(),
            'outcome' => $battle->outcome,
            'rng_cursor' => $battle->rng_cursor,
            'rules_snapshot' => $battle->rules_snapshot,
            'xp_awarded' => $battle->xp_awarded,
            'trainer_levels_gained' => $battle->trainer_levels_gained,
            'xp_events' => PlayerXpEvent::query()->where('user_id', $user->id)->pluck('amount')->all(),
        ]));
    }
}
