<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsPrePinMatches;
use Tests\TestCase;

/**
 * Upgrades a populated database. No RefreshDatabase: each test migrates its own :memory: schema.
 */
class MatchPinMigrationTest extends TestCase
{
    use BuildsPrePinMatches;

    public function test_upgrade_keeps_existing_values_and_pins_the_chart_of_active_matches(): void
    {
        $this->migrateBeforePins();
        $this->insertChartCell('pve-0.1');
        $ids = $this->insertMatches();
        $before = $this->matchData();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame($before, $this->matchData());
        $this->assertLegacyPins($ids);
        $this->assertSame(
            ['neutral' => 0, 'pve-0.1' => 1],
            DB::table('type_chart_versions')->orderBy('version')->pluck('row_count', 'version')->map(fn ($n): int => (int) $n)->all(),
        );
    }

    public function test_migration_can_be_rolled_back_and_reapplied(): void
    {
        $this->migrateBeforePins();
        $this->insertChartCell('pve-0.1');
        $ids = $this->insertMatches();
        $before = $this->matchData();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->artisan('migrate:rollback', ['--force' => true, '--path' => 'database/migrations/2026_12_03_300000_add_match_rule_pins_and_type_chart_versions.php'])->assertSuccessful();

        $this->assertFalse(Schema::hasTable('type_chart_versions'));
        $this->assertFalse(Schema::hasColumn('pve_battles', 'type_chart_version'));
        $this->assertSame($before, $this->matchData());
        DB::table('type_effectiveness')->update(['multiplier' => 2]);

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->assertLegacyPins($ids);
    }

    public function test_migration_refuses_rows_under_the_reserved_neutral_name(): void
    {
        $this->migrateBeforePins();
        $this->insertChartCell('neutral');

        $this->assertThrows(fn () => $this->artisan('migrate', ['--force' => true])->run(), \RuntimeException::class);
        $this->assertFalse(Schema::hasTable('type_chart_versions'));
    }
}
