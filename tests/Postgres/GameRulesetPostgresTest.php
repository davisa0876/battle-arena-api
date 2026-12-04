<?php

namespace Tests\Postgres;

use App\Application\Battles\SeedCombatDataService;
use App\Application\GameRules\ActiveRulesetReader;
use App\Application\GameRules\BaselineRulesetSeeder;
use App\Application\GameRules\Enums\BaselineSeedStatus;
use App\Application\GameRules\GameRulesProvider;
use App\Domain\Creatures\Models\Creature;
use App\Domain\OwnedCreatures\Models\OwnedCreature;
use App\Domain\Progression\Models\PlayerProgress;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AssertsRulesetParity;
use Tests\Support\BuildsPrePinMatches;
use Tests\TestCase;

/**
 * Ruleset behaviour that SQLite cannot prove: JSONB round-tripping, PL/pgSQL guards and upgrading
 * a populated schema. Not part of the default suite. Run against a disposable database:
 *
 *   RULESET_PG_TEST_DATABASE=<name ending in _test> vendor/bin/phpunit tests/Postgres
 *
 * Each test works in its own throwaway schema and drops only that schema.
 */
class GameRulesetPostgresTest extends TestCase
{
    use AssertsRulesetParity;
    use BuildsPrePinMatches;

    private const MIGRATION = '2026_12_03_200000_create_game_ruleset_tables.php';

    private const PIN_COLUMNS = ['game_ruleset_id', 'reward_snapshot', 'type_chart_version'];

    private ?string $schema = null;

    protected function setUp(): void
    {
        parent::setUp();

        $database = (string) getenv('RULESET_PG_TEST_DATABASE');
        if ($database === '') {
            $this->markTestSkipped('RULESET_PG_TEST_DATABASE is not set.');
        }
        $this->assertStringEndsWith('_test', $database, 'Refusing to run against a non-test database.');

        $schema = 'rules_'.Str::lower(Str::random(12));
        config([
            'database.connections.ruleset_pg' => array_replace(config('database.connections.pgsql'), [
                'url' => null, 'database' => $database, 'search_path' => $schema,
            ]),
            'database.default' => 'ruleset_pg',
        ]);
        DB::statement("CREATE SCHEMA {$schema}");
        $this->schema = $schema;
    }

    protected function tearDown(): void
    {
        if ($this->schema !== null) {
            DB::statement("DROP SCHEMA {$this->schema} CASCADE");
            DB::disconnect();
        }

        parent::tearDown();
    }

    public function test_fresh_install_round_trips_the_baseline_through_jsonb_without_drift(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        app(BaselineRulesetSeeder::class)->seed();

        $type = DB::selectOne(
            'select data_type from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?',
            [$this->schema, 'game_rulesets', 'payload'],
        );
        $this->assertSame('jsonb', $type->data_type);

        $reader = app(ActiveRulesetReader::class);
        $this->assertParityWithConfig($reader->verified($reader->record()));
        $this->assertSame(BaselineSeedStatus::AlreadyActive, app(BaselineRulesetSeeder::class)->seed()->status);
    }

    public function test_upgrading_a_populated_database_keeps_players_and_battle_snapshots(): void
    {
        $earlier = array_values(array_filter(
            glob(database_path('migrations/*.php')),
            static fn (string $path): bool => basename($path) < self::MIGRATION,
        ));
        $this->artisan('migrate', ['--force' => true, '--path' => $earlier, '--realpath' => true])->assertSuccessful();

        $user = User::factory()->create();
        PlayerProgress::query()->updateOrCreate(['user_id' => $user->id], ['level' => 7, 'total_xp' => 123]);
        $owned = OwnedCreature::factory()->create([
            'user_id' => $user->id, 'creature_id' => Creature::factory()->create()->id,
        ]);
        foreach (['{"rules_version": "pve-0.2", "stab": 1.5}', null] as $snapshot) {
            DB::table('pve_battles')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $user->id, 'owned_creature_id' => $owned->id,
                'status' => 'active', 'phase' => 'awaiting_player_attack', 'rules_version' => 'pve-0.2',
                'difficulty' => 'normal', 'rng_seed' => 'seed', 'rules_snapshot' => $snapshot,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $rows = fn (): array => [
            DB::table('player_progress')->orderBy('user_id')->get()->toJson(),
            DB::table('pve_battles')->orderBy('id')->get()
                ->map(static fn (object $row): array => array_diff_key((array) $row, array_flip(self::PIN_COLUMNS)))
                ->toJson(),
        ];
        $before = $rows();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        app(BaselineRulesetSeeder::class)->seed();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        app(BaselineRulesetSeeder::class)->seed();

        // Later migrations add match pin columns; every value that existed before must be untouched.
        $this->assertSame($before, $rows());
        $this->assertSame(1, DB::table('game_rulesets')->count());
    }

    public function test_postgres_pins_active_matches_without_rewriting_them(): void
    {
        $this->migrateBeforePins();
        $this->insertChartCell('pve-0.1');
        $ids = $this->insertMatches();
        $before = $this->matchData();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame($before, $this->matchData());
        $this->assertLegacyPins($ids);
    }

    public function test_postgres_seals_type_charts_and_the_importer_accepts_a_sealed_one(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $rows = app(SeedCombatDataService::class)->seedTypeChartOnly();

        // Decimals come back as strings here; the checksum must still match.
        $this->assertSame($rows, app(SeedCombatDataService::class)->seedTypeChartOnly());
        $this->assertSame($rows, DB::table('type_effectiveness')->count());

        $cell = fn () => DB::table('type_effectiveness')->where(['attacking_type_slug' => 'fire', 'defending_type_slug' => 'grass']);
        $this->assertThrows(fn () => $cell()->update(['multiplier' => 1]), QueryException::class);
        $this->assertThrows(fn () => $cell()->update(['ruleset' => 'elsewhere']), QueryException::class);
        $this->assertThrows(fn () => $cell()->delete(), QueryException::class);
        foreach (['pve-0.2', 'neutral'] as $chart) {
            $this->assertThrows(fn () => DB::table('type_effectiveness')->insert(
                ['ruleset' => $chart, 'attacking_type_slug' => 'x', 'defending_type_slug' => 'y', 'multiplier' => 1],
            ), QueryException::class);
        }
        $this->assertThrows(fn () => DB::table('type_chart_versions')->update(['row_count' => 0]), QueryException::class);
        $this->assertThrows(fn () => DB::table('type_chart_versions')->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::unprepared('TRUNCATE type_effectiveness'), QueryException::class);
        $this->assertThrows(fn () => DB::unprepared('TRUNCATE type_chart_versions CASCADE'), QueryException::class);

        $this->artisan('migrate:rollback', ['--force' => true, '--path' => 'database/migrations/2026_12_03_300000_add_match_rule_pins_and_type_chart_versions.php'])->assertSuccessful();
        $this->assertSame(1, $cell()->update(['multiplier' => 1]));
    }

    public function test_postgres_database_source_resolves_the_stored_ruleset_with_one_read(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $record = app(BaselineRulesetSeeder::class)->seed()->record;
        config(['game_rules.source' => 'database', 'game.battle.rewards.pve.win' => 999]);

        DB::enableQueryLog();
        $resolved = app(GameRulesProvider::class)->refresh();
        $reads = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'game_ruleset'))->count();

        $this->assertSame($record->id, $resolved->rulesetId);
        $this->assertSame(1, $reads);
        $this->assertSame(10, config('game.battle.rewards.pve.win'));
    }

    public function test_postgres_guards_published_rulesets_and_the_active_pointer(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $record = app(BaselineRulesetSeeder::class)->seed()->record;
        $query = fn () => DB::table('game_rulesets')->where('id', $record->id);

        $this->assertThrows(fn () => $query()->update(['payload' => '{}']), QueryException::class);
        $this->assertThrows(fn () => $query()->update(['status' => 'retired']), QueryException::class);
        $this->assertThrows(fn () => $query()->delete(), QueryException::class);
        $this->assertThrows(
            fn () => DB::table('game_ruleset_active')->update(['scope' => 'other']),
            QueryException::class,
        );
        $this->assertSame(1, $query()->count());
    }
}
