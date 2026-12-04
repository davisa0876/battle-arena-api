<?php

use App\Domain\Battle\TypeChartChecksum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expand step for ADM-04: columns that will pin a match to its rules, rewards and type chart, and
 * sealing of the type charts. Nothing reads the new columns yet. Existing values are not rewritten;
 * only active matches receive the chart they resolve with today.
 */
return new class extends Migration
{
    private const NEUTRAL = 'neutral';

    /** Rules version a snapshot without one is resolved with (BattleRules::defaults() at this date). */
    private const LEGACY_RULES_VERSION = 'pve-0.1';

    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            throw new RuntimeException('Type chart sealing is only implemented for pgsql and sqlite.');
        }
        if (DB::table('type_effectiveness')->where('ruleset', self::NEUTRAL)->exists()) {
            throw new RuntimeException('The reserved type chart "neutral" already has rows.');
        }

        Schema::create('type_chart_versions', function (Blueprint $table) {
            $table->id();
            $table->string('version', 64)->unique();
            $table->char('checksum', 64);
            $table->unsignedInteger('row_count');
            $table->timestamp('sealed_at');
        });

        Schema::table('pve_battles', function (Blueprint $table) {
            $table->foreignId('game_ruleset_id')->nullable()->constrained('game_rulesets')->restrictOnDelete();
            $table->json('reward_snapshot')->nullable();
            $table->string('type_chart_version', 64)->nullable();
        });

        Schema::table('pvp_battles', function (Blueprint $table) {
            $table->foreignId('game_ruleset_id')->nullable()->constrained('game_rulesets')->restrictOnDelete();
            $table->string('type_chart_version', 64)->nullable();
        });

        $sealed = $this->sealExistingCharts();
        $this->pinActiveMatches('pve_battles', $sealed);
        $this->pinActiveMatches('pvp_battles', $sealed);

        $driver === 'pgsql' ? $this->guardPostgres() : $this->guardSqlite();
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS type_effectiveness_sealed ON type_effectiveness');
            DB::unprepared('DROP TRIGGER IF EXISTS type_effectiveness_truncate_guard ON type_effectiveness');
        } else {
            foreach (['insert', 'update', 'delete'] as $operation) {
                DB::unprepared("DROP TRIGGER IF EXISTS type_effectiveness_sealed_{$operation}");
            }
        }

        Schema::table('pve_battles', function (Blueprint $table) {
            $table->dropForeign(['game_ruleset_id']);
            $table->dropColumn(['game_ruleset_id', 'reward_snapshot', 'type_chart_version']);
        });

        Schema::table('pvp_battles', function (Blueprint $table) {
            $table->dropForeign(['game_ruleset_id']);
            $table->dropColumn(['game_ruleset_id', 'type_chart_version']);
        });

        Schema::dropIfExists('type_chart_versions');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS type_effectiveness_guard(); DROP FUNCTION IF EXISTS type_chart_versions_guard(); DROP FUNCTION IF EXISTS type_chart_truncate_guard();');
        }
    }

    /**
     * @return list<string> names of the charts that have rows
     */
    private function sealExistingCharts(): array
    {
        $versions = DB::table('type_effectiveness')->distinct()->orderBy('ruleset')->pluck('ruleset')->all();

        foreach ([...$versions, self::NEUTRAL] as $version) {
            $rows = DB::table('type_effectiveness')
                ->where('ruleset', $version)
                ->get(['attacking_type_slug', 'defending_type_slug', 'multiplier'])
                ->map(static fn (object $row): array => (array) $row)
                ->all();

            DB::table('type_chart_versions')->insert([
                'version' => $version,
                'checksum' => TypeChartChecksum::of($rows),
                'row_count' => count($rows),
                'sealed_at' => now(),
            ]);
        }

        return array_map('strval', $versions);
    }

    /**
     * Gives every active match the chart it loads today: the one named by its rules snapshot when that
     * chart has rows, otherwise the neutral one.
     *
     * @param  list<string>  $charts
     */
    private function pinActiveMatches(string $table, array $charts): void
    {
        DB::table($table)->where('status', 'active')->orderBy('id')->chunk(200, function ($battles) use ($table, $charts): void {
            foreach ($battles as $battle) {
                $snapshot = json_decode((string) $battle->rules_snapshot, true);
                $version = (string) (is_array($snapshot) ? ($snapshot['rules_version'] ?? self::LEGACY_RULES_VERSION) : self::LEGACY_RULES_VERSION);

                DB::table($table)->where('id', $battle->id)->update([
                    'type_chart_version' => in_array($version, $charts, true) ? $version : self::NEUTRAL,
                ]);
            }
        });
    }

    private function guardPostgres(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION type_effectiveness_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    IF EXISTS (SELECT 1 FROM type_chart_versions WHERE version = OLD.ruleset) THEN
                        RAISE EXCEPTION 'sealed type charts are immutable';
                    END IF;
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                IF EXISTS (SELECT 1 FROM type_chart_versions WHERE version = NEW.ruleset) THEN
                    RAISE EXCEPTION 'sealed type charts are immutable';
                END IF;
                RETURN NEW;
            END $$;

            CREATE TRIGGER type_effectiveness_sealed BEFORE INSERT OR UPDATE OR DELETE ON type_effectiveness
                FOR EACH ROW EXECUTE FUNCTION type_effectiveness_guard();

            CREATE FUNCTION type_chart_versions_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'type chart versions are immutable';
            END $$;

            CREATE TRIGGER type_chart_versions_guard BEFORE UPDATE OR DELETE ON type_chart_versions
                FOR EACH ROW EXECUTE FUNCTION type_chart_versions_guard();

            CREATE FUNCTION type_chart_truncate_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME = 'type_chart_versions' OR EXISTS (SELECT 1 FROM type_chart_versions) THEN
                    RAISE EXCEPTION 'sealed type charts are immutable';
                END IF;
                RETURN NULL;
            END $$;

            CREATE TRIGGER type_effectiveness_truncate_guard BEFORE TRUNCATE ON type_effectiveness
                FOR EACH STATEMENT EXECUTE FUNCTION type_chart_truncate_guard();

            CREATE TRIGGER type_chart_versions_truncate_guard BEFORE TRUNCATE ON type_chart_versions
                FOR EACH STATEMENT EXECUTE FUNCTION type_chart_truncate_guard();
            SQL);
    }

    private function guardSqlite(): void
    {
        $sealed = static fn (string $row): string => "EXISTS (SELECT 1 FROM type_chart_versions WHERE version = {$row}.ruleset)";
        $conditions = [
            'insert' => $sealed('NEW'),
            'update' => $sealed('OLD').' OR '.$sealed('NEW'),
            'delete' => $sealed('OLD'),
        ];

        foreach ($conditions as $operation => $condition) {
            DB::unprepared("CREATE TRIGGER type_effectiveness_sealed_{$operation} BEFORE ".strtoupper($operation)." ON type_effectiveness
                WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'sealed type charts are immutable'); END");
        }

        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared('CREATE TRIGGER type_chart_versions_guard_'.strtolower($operation)." BEFORE {$operation} ON type_chart_versions
                BEGIN SELECT RAISE(ABORT, 'type chart versions are immutable'); END");
        }
    }
};
