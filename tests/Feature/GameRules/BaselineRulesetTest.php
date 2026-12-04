<?php

namespace Tests\Feature\GameRules;

use App\Application\GameRules\ActiveRulesetReader;
use App\Application\GameRules\BaselineRulesetSeeder;
use App\Application\GameRules\Enums\BaselineSeedStatus;
use App\Domain\Admin\Models\AuditLog;
use App\Domain\GameRules\Enums\RulesetSource;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\Exceptions\InvalidGameRulesetException;
use App\Domain\GameRules\GameRuleset;
use App\Domain\GameRules\Models\ActiveGameRuleset;
use App\Domain\GameRules\Models\GameRulesetRecord;
use App\Domain\Progression\Models\PlayerProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsRulesetParity;
use Tests\TestCase;

class BaselineRulesetTest extends TestCase
{
    use AssertsRulesetParity;
    use RefreshDatabase;

    public function test_migration_alone_stores_and_activates_nothing(): void
    {
        $this->assertSame(0, GameRulesetRecord::query()->count());
        $this->assertNull(app(ActiveRulesetReader::class)->record());
    }

    public function test_stored_baseline_behaves_exactly_like_configuration(): void
    {
        $result = app(BaselineRulesetSeeder::class)->seed();

        $this->assertSame(BaselineSeedStatus::Created, $result->status);
        $record = GameRulesetRecord::query()->sole();
        $this->assertSame(
            [1, 1, RulesetStatus::Published, RulesetSource::Baseline],
            [$record->revision, $record->schema_version, $record->status, $record->source],
        );
        $this->assertSame($record->id, ActiveGameRuleset::query()->sole()->ruleset_id);
        $this->assertParityWithConfig(app(ActiveRulesetReader::class)->verified($record));
    }

    /** Pins the values captured from main, so an accidental balance change cannot pass as parity. */
    public function test_baseline_holds_the_current_main_values(): void
    {
        $ruleset = app(BaselineRulesetSeeder::class)->fromConfig();

        $this->assertSame('4.2.0', $ruleset->publicRulesVersion);
        $this->assertSame('pve-0.2', $ruleset->combatRulesVersion);
        $this->assertSame(50, $ruleset->payload['progression']['xp_increment_per_level']);
        $this->assertSame(100, $ruleset->payload['progression']['max_level']);
        $this->assertSame(
            ['pve' => ['win' => 10, 'loss' => 5], 'pvp' => ['win' => 20, 'loss' => 10]],
            $ruleset->payload['battle']['rewards'],
        );
        $this->assertNull($ruleset->payload['selection']['stage_3']['unlock_level']);
        $this->assertNull($ruleset->payload['pve']['max_moves']);
        $this->assertSame(1.0, $ruleset->payload['pve']['random_damage_min']);
    }

    public function test_operational_settings_are_not_part_of_the_ruleset(): void
    {
        $payload = app(BaselineRulesetSeeder::class)->fromConfig()->payload;

        $this->assertSame(['progression', 'selection', 'battle', 'pve', 'starters'], array_keys($payload));
        $this->assertArrayNotHasKey('learn_methods', $payload['pve']);
        $this->assertArrayNotHasKey('version_group', $payload['pve']);
        $this->assertArrayNotHasKey('mvp_move_slugs', $payload['pve']);
    }

    public function test_an_unclassified_config_key_is_refused_rather_than_dropped(): void
    {
        config(['game.pve.new_tuning_value' => 3]);

        $this->expectException(InvalidGameRulesetException::class);
        app(BaselineRulesetSeeder::class)->fromConfig();
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidValues(): array
    {
        return [
            'numeric string' => ['progression.xp_increment_per_level', '50'],
            'negative reward' => ['battle.rewards.pve.loss', -5],
            'probability above one' => ['pve.defense.dodge.success_chance', 1.5],
            'non finite number' => ['pve.stab', INF],
            'inverted damage range' => ['pve.random_damage_min', 2.0],
            'unknown default difficulty' => ['pve.default_difficulty', 'impossible'],
            'empty starter list' => ['starters.creature_slugs', []],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_values_are_rejected(string $path, mixed $value): void
    {
        $ruleset = app(BaselineRulesetSeeder::class)->fromConfig();
        $payload = $ruleset->payload;
        data_set($payload, $path, $value);

        $this->expectException(InvalidGameRulesetException::class);
        GameRuleset::fromPayload(1, '4.2.0', 'pve-0.2', $payload);
    }

    public function test_unsupported_schema_version_is_rejected(): void
    {
        $this->expectException(InvalidGameRulesetException::class);
        GameRuleset::fromPayload(2, '4.2.0', 'pve-0.2', app(BaselineRulesetSeeder::class)->fromConfig()->payload);
    }

    public function test_a_stored_payload_that_no_longer_matches_its_checksum_is_refused(): void
    {
        $record = app(BaselineRulesetSeeder::class)->seed()->record;
        $record->checksum = str_repeat('0', 64);

        $this->expectException(InvalidGameRulesetException::class);
        app(ActiveRulesetReader::class)->verified($record);
    }

    public function test_seeding_again_changes_nothing(): void
    {
        $seeder = app(BaselineRulesetSeeder::class);
        $seeder->seed();

        $this->assertSame(BaselineSeedStatus::AlreadyActive, $seeder->seed()->status);
        $this->assertSame(1, GameRulesetRecord::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'rules.baseline_published')->count());
    }

    public function test_seeding_never_overwrites_an_active_ruleset(): void
    {
        app(BaselineRulesetSeeder::class)->seed();
        $before = (array) DB::table('game_rulesets')->first();
        $pointer = (array) DB::table('game_ruleset_active')->first();

        config(['game.battle.rewards.pve.win' => 999]);

        $this->assertSame(BaselineSeedStatus::DiffersFromConfig, app(BaselineRulesetSeeder::class)->seed()->status);
        $this->assertSame($before, (array) DB::table('game_rulesets')->first());
        $this->assertSame($pointer, (array) DB::table('game_ruleset_active')->first());
        $this->assertSame(1, GameRulesetRecord::query()->count());
    }

    public function test_seeding_refuses_to_guess_when_the_pointer_is_missing(): void
    {
        app(BaselineRulesetSeeder::class)->seed();
        DB::table('game_ruleset_active')->delete();

        $this->expectException(RuntimeException::class);
        app(BaselineRulesetSeeder::class)->seed();
    }

    public function test_check_option_reports_state_without_writing(): void
    {
        $this->artisan('game-rules:seed-baseline', ['--check' => true])->assertFailed();
        $this->assertSame(0, GameRulesetRecord::query()->count());

        $this->artisan('game-rules:seed-baseline')->assertSuccessful();
        $this->artisan('game-rules:seed-baseline', ['--check' => true])->assertSuccessful();

        config(['game.battle.rewards.pve.win' => 999]);
        $this->artisan('game-rules:seed-baseline', ['--check' => true])->assertFailed();
        $this->artisan('game-rules:seed-baseline')->assertSuccessful();
    }

    public function test_seeding_leaves_player_xp_and_levels_alone(): void
    {
        $user = User::factory()->create();
        // Deliberately inconsistent with the curve: a recalculation would be visible.
        PlayerProgress::query()->updateOrCreate(['user_id' => $user->id], ['level' => 7, 'total_xp' => 123]);
        $before = (array) DB::table('player_progress')->where('user_id', $user->id)->first();

        app(BaselineRulesetSeeder::class)->seed();

        $this->assertSame($before, (array) DB::table('player_progress')->where('user_id', $user->id)->first());
        $this->assertSame(0, DB::table('player_xp_events')->count());
    }
}
