<?php

namespace Tests\Support;

use App\Domain\Creatures\Models\Creature;
use App\Domain\OwnedCreatures\Models\OwnedCreature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds a database as it stands before the match pin migration, with matches written the old way.
 */
trait BuildsPrePinMatches
{
    private const PIN_MIGRATION = '2026_12_03_300000_add_match_rule_pins_and_type_chart_versions.php';

    private function migrateBeforePins(): void
    {
        $earlier = array_values(array_filter(
            glob(database_path('migrations/*.php')),
            static fn (string $path): bool => basename($path) < self::PIN_MIGRATION,
        ));
        $this->artisan('migrate', ['--force' => true, '--path' => $earlier, '--realpath' => true])->assertSuccessful();
    }

    private function insertChartCell(string $ruleset): void
    {
        DB::table('type_effectiveness')->insert([
            'ruleset' => $ruleset, 'attacking_type_slug' => 'fire', 'defending_type_slug' => 'grass', 'multiplier' => 2,
        ]);
    }

    /**
     * @return array<string, string> battle ids keyed by case
     */
    private function insertMatches(): array
    {
        [$host, $guest] = User::factory()->count(2)->create()->all();
        $owned = OwnedCreature::factory()->create(['user_id' => $host->id, 'creature_id' => Creature::factory()->create()->id]);

        $ids = [];
        foreach ([
            'charted' => ['active', '{"rules_version": "pve-0.1"}'],
            'uncharted' => ['active', '{"rules_version": "pve-0.2"}'],
            'null_snapshot' => ['active', null],
            'seeder_snapshot' => ['active', '{"seed": "pvp_preview"}'],
            'finished' => ['finished', '{"rules_version": "pve-0.1"}'],
        ] as $case => [$status, $snapshot]) {
            $ids[$case] = (string) Str::uuid();
            DB::table('pve_battles')->insert([
                'id' => $ids[$case], 'user_id' => $host->id, 'owned_creature_id' => $owned->id, 'status' => $status,
                'phase' => 'awaiting_player_attack', 'rules_version' => 'pve-0.2', 'difficulty' => 'normal',
                'rng_seed' => 'seed', 'rules_snapshot' => $snapshot, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('battle_combatants')->insert([
                'battle_id' => $ids[$case], 'side' => 'player', 'creature_id' => $owned->creature_id, 'name' => 'A',
                'slug' => 'a', 'level' => 1, 'hp_current' => 1, 'hp_max' => 1, 'stamina_current' => 1,
                'stamina_max' => 1, 'stats_snapshot' => '{}', 'types_snapshot' => '[]',
            ]);
        }

        $room = (string) Str::uuid();
        DB::table('pvp_rooms')->insert(['id' => $room, 'host_user_id' => $host->id, 'status' => 'in_battle']);
        $ids['pvp'] = (string) Str::uuid();
        DB::table('pvp_battles')->insert([
            'id' => $ids['pvp'], 'room_id' => $room, 'status' => 'active', 'phase' => 'awaiting_attack',
            'host_user_id' => $host->id, 'guest_user_id' => $guest->id, 'current_attacker_user_id' => $host->id,
            'current_defender_user_id' => $guest->id, 'rng_seed' => 'seed', 'rules_version' => 'pve-0.1',
            'rules_snapshot' => '{"rules_version": "pve-0.1"}', 'reward_snapshot' => '{"win": 20, "loss": 10}',
            'started_at' => now(),
        ]);

        return $ids;
    }

    /**
     * Every pre-existing value of the tables the migration touches.
     */
    private function matchData(): string
    {
        $pins = ['game_ruleset_id', 'type_chart_version'];
        $data = [];
        foreach (['pve_battles', 'battle_combatants', 'pvp_battles', 'player_progress', 'owned_creatures', 'type_effectiveness'] as $table) {
            $data[$table] = DB::table($table)->orderBy($table === 'player_progress' ? 'user_id' : 'id')->get()
                ->map(static function (object $row) use ($table, $pins): array {
                    $row = array_diff_key((array) $row, array_flip($pins));
                    // PvE gains a reward snapshot column; PvP had one already.
                    if ($table === 'pve_battles') {
                        unset($row['reward_snapshot']);
                    }
                    ksort($row);

                    return $row;
                })->all();
        }

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function assertLegacyPins(array $ids): void
    {
        $pve = fn (string $case): ?string => DB::table('pve_battles')->where('id', $ids[$case])->value('type_chart_version');

        $this->assertSame('pve-0.1', $pve('charted'));
        $this->assertSame('neutral', $pve('uncharted'));
        // A snapshot without a rules version resolves with pve-0.1 today.
        $this->assertSame('pve-0.1', $pve('null_snapshot'));
        $this->assertSame('pve-0.1', $pve('seeder_snapshot'));
        $this->assertNull($pve('finished'));
        $this->assertSame('pve-0.1', DB::table('pvp_battles')->where('id', $ids['pvp'])->value('type_chart_version'));
        $this->assertSame(0, DB::table('pve_battles')->whereNotNull('reward_snapshot')->orWhereNotNull('game_ruleset_id')->count());
    }
}
