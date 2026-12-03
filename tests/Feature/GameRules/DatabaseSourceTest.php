<?php

namespace Tests\Feature\GameRules;

use App\Application\Battles\CompletePveBattleService;
use App\Domain\Battle\Models\PveBattle;
use App\Domain\Creatures\Models\Creature;
use App\Domain\OwnedCreatures\Models\OwnedCreature;
use App\Domain\Progression\Models\PlayerProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ComparesGoldenFiles;
use Tests\Support\MakesPlayers;
use Tests\Support\PublishesRulesets;
use Tests\Support\SeedsCombatCatalog;
use Tests\TestCase;

class DatabaseSourceTest extends TestCase
{
    use ComparesGoldenFiles;
    use MakesPlayers;
    use PublishesRulesets;
    use RefreshDatabase;
    use SeedsCombatCatalog;

    public function test_public_rules_are_byte_identical_and_ignore_poisoned_config(): void
    {
        $this->seedBaselineRuleset();
        config([
            'game_rules.source' => 'database',
            'game.battle.rewards.pve.win' => 999,
            'game.battle.pve_min_trainer_level' => 99,
            'game.starters.creature_slugs' => ['poisoned'],
            'game.pve.stamina_max' => 1,
        ]);

        $body = $this->getJson('/api/game/rules')->assertOk()->getContent();

        $this->assertMatchesGolden('game_rules.json', (string) $body);
    }

    public function test_a_publication_is_served_to_the_next_request(): void
    {
        $this->seedBaselineRuleset();
        config(['game_rules.source' => 'database']);
        $this->publishRuleset(function (array $p): array {
            $p['battle']['rewards']['pve']['win'] = 42;

            return $p;
        });

        $this->getJson('/api/game/rules')->assertOk()->assertJsonPath('data.battle.rewards.pve.win', 42);
    }

    public function test_without_a_usable_ruleset_new_matches_fail_closed_and_write_nothing(): void
    {
        $this->seedCombatCatalog();
        $user = $this->makePlayer();
        $owned = OwnedCreature::factory()->create([
            'user_id' => $user->id,
            'creature_id' => Creature::query()->where('slug', 'charmander')->value('id'),
            'level' => 5,
            'is_active' => true,
        ]);
        $xpBefore = PlayerProgress::query()->where('user_id', $user->id)->value('total_xp');
        config(['game_rules.source' => 'database']);

        $this->getJson('/api/game/rules')->assertStatus(503)->assertJsonPath('code', 'game_rules_unavailable');
        $this->postJson('/api/pve/battles', ['owned_creature_id' => $owned->id], $this->bearerFor($user))
            ->assertStatus(503)->assertJsonPath('code', 'game_rules_unavailable');

        $this->assertSame(0, PveBattle::query()->count());
        $this->assertSame($xpBefore, PlayerProgress::query()->where('user_id', $user->id)->value('total_xp'));
    }

    public function test_an_unknown_source_is_an_error_not_a_fallback(): void
    {
        config(['game_rules.source' => 'databse']);

        $this->getJson('/api/game/rules')->assertStatus(503)->assertJsonPath('code', 'game_rules_unavailable');
    }

    public function test_a_ruleset_that_changes_the_progression_curve_is_refused(): void
    {
        $this->seedBaselineRuleset();
        config(['game_rules.source' => 'database']);
        $this->publishRuleset(function (array $p): array {
            $p['progression']['starting_xp'] = $p['progression']['starting_xp'] + 1;

            return $p;
        });

        $this->getJson('/api/game/rules')->assertStatus(503);
    }

    public function test_one_request_reads_the_ruleset_once(): void
    {
        $this->seedBaselineRuleset();
        config(['game_rules.source' => 'database']);

        DB::enableQueryLog();
        $this->getJson('/api/game/rules')->assertOk();
        $reads = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'game_ruleset'))->count();

        $this->assertSame(1, $reads);
    }

    public function test_a_match_keeps_its_pinned_reward_across_a_publication_and_the_next_one_uses_the_new_revision(): void
    {
        $this->seedCombatCatalog();
        $this->seedBaselineRuleset();
        config(['game_rules.source' => 'database']);
        $user = $this->makePlayer();
        $owned = OwnedCreature::factory()->create([
            'user_id' => $user->id,
            'creature_id' => Creature::query()->where('slug', 'charmander')->value('id'),
            'level' => 5,
            'is_active' => true,
        ]);
        $headers = $this->bearerFor($user);

        $first = $this->postJson('/api/pve/battles', ['owned_creature_id' => $owned->id], $headers)->assertCreated()->json('data.id');
        $revision1 = PveBattle::query()->findOrFail($first);
        $this->assertSame(['win' => 10, 'loss' => 5], $revision1->reward_snapshot);
        $this->assertNotNull($revision1->game_ruleset_id);
        $this->assertSame('pve-0.2', $revision1->type_chart_version);

        $published = $this->publishRuleset(function (array $p): array {
            $p['battle']['rewards']['pve'] = ['win' => 50, 'loss' => 25];
            $p['battle']['pve_min_trainer_level'] = 50;

            return $p;
        });

        // Settlement of the running match: pinned amount, no re-check against the raised minimum level.
        $revision1->forceFill(['status' => PveBattle::STATUS_FINISHED, 'outcome' => 'win', 'finished_at' => now()])->save();
        $result = app(CompletePveBattleService::class)->completeIfNeeded($user->fresh(), $revision1->fresh());
        $this->assertSame(10, $result['xp_awarded']);
        $again = app(CompletePveBattleService::class)->completeIfNeeded($user->fresh(), $revision1->fresh());
        $this->assertTrue($again['duplicate']);

        // The next match is held to the new revision (here: the raised minimum level refuses it).
        $this->postJson('/api/pve/battles', ['owned_creature_id' => $owned->id], $headers)->assertStatus(422);
        $this->assertSame($published->id, (int) DB::table('game_ruleset_active')->value('ruleset_id'));
    }

    #[DataProvider('sources')]
    public function test_a_legacy_match_without_a_reward_snapshot_pays_the_legacy_amount(string $source): void
    {
        $this->seedCombatCatalog();
        if ($source === 'database') {
            $this->seedBaselineRuleset();
        }
        config(['game_rules.source' => $source]);
        $user = $this->makePlayer();
        $owned = OwnedCreature::factory()->create([
            'user_id' => $user->id,
            'creature_id' => Creature::query()->where('slug', 'charmander')->value('id'),
            'level' => 5,
            'is_active' => true,
        ]);
        $id = $this->postJson('/api/pve/battles', ['owned_creature_id' => $owned->id], $this->bearerFor($user))
            ->assertCreated()->json('data.id');
        // Whatever the source says, a pre-pin match pays the legacy amount: poison the live value.
        config(['game.battle.rewards.pve.win' => 999]);
        $battle = PveBattle::query()->findOrFail($id);
        $battle->forceFill(['status' => PveBattle::STATUS_FINISHED, 'outcome' => 'win', 'finished_at' => now(), 'reward_snapshot' => null])->save();

        $result = app(CompletePveBattleService::class)->completeIfNeeded($user->fresh(), $battle->fresh());

        $this->assertSame(10, $result['xp_awarded']);
    }

    /** @return array<string, array{string}> */
    public static function sources(): array
    {
        return ['config source' => ['config'], 'database source' => ['database']];
    }
}
