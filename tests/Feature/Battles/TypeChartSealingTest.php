<?php

namespace Tests\Feature\Battles;

use App\Application\Battles\PveRulesProvider;
use App\Application\Battles\SeedCombatDataService;
use App\Domain\Battle\Models\Move;
use App\Domain\Battle\Models\TypeChartVersion;
use App\Domain\Battle\Models\TypeEffectiveness;
use App\Domain\Battle\TypeChartChecksum;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TypeChartSealingTest extends TestCase
{
    use RefreshDatabase;

    private const CELL = ['attacking_type_slug' => 'fire', 'defending_type_slug' => 'grass'];

    public function test_import_writes_the_chart_once_and_seals_it(): void
    {
        $first = $this->importer()->seedTypeChartOnly();
        $rows = fn (): string => TypeEffectiveness::query()->orderBy('id')->get()->toJson();
        $before = $rows();

        $this->travel(1)->hours();
        $second = $this->importer()->seedTypeChartOnly();

        $this->assertSame($first, $second);
        $this->assertSame($before, $rows());
        $sealed = TypeChartVersion::query()->where('version', 'pve-0.2')->sole();
        $this->assertSame($first, $sealed->row_count);
        $this->assertSame(TypeChartChecksum::of(TypeEffectiveness::query()->get()->toArray()), $sealed->checksum);
        $this->assertSame(2.0, app(PveRulesProvider::class)->chart('pve-0.2')->multiplier('fire', ['grass']));
    }

    public function test_sealed_rows_and_versions_refuse_every_write(): void
    {
        $this->importer()->seedTypeChartOnly();
        $cell = fn () => DB::table('type_effectiveness')->where(self::CELL);
        $insert = fn (string $chart) => fn () => DB::table('type_effectiveness')->insert(
            ['ruleset' => $chart, 'attacking_type_slug' => 'x', 'defending_type_slug' => 'y', 'multiplier' => 1],
        );

        $this->assertThrows(fn () => $cell()->update(['multiplier' => 1]), QueryException::class);
        $this->assertThrows(fn () => $cell()->update(['ruleset' => 'elsewhere']), QueryException::class);
        $this->assertThrows(fn () => $cell()->delete(), QueryException::class);
        $this->assertThrows($insert('pve-0.2'), QueryException::class);
        $this->assertThrows($insert(TypeChartVersion::NEUTRAL), QueryException::class);
        $this->assertThrows(fn () => DB::table('type_chart_versions')->update(['row_count' => 0]), QueryException::class);
        $this->assertThrows(fn () => DB::table('type_chart_versions')->delete(), QueryException::class);
        $this->assertSame(2.0, (float) $cell()->value('multiplier'));
    }

    public function test_a_chart_that_differs_from_the_sealed_one_is_rejected_without_writing(): void
    {
        config(['game.pve.rules_version' => 'pve-other']);
        TypeChartVersion::query()->create([
            'version' => 'pve-other', 'checksum' => TypeChartChecksum::of([]), 'row_count' => 0, 'sealed_at' => now(),
        ]);

        $this->assertThrows(fn () => $this->importer()->seed(), RuntimeException::class, 'new rules version');
        $this->assertSame(0, TypeEffectiveness::query()->count());
        $this->assertSame(0, Move::query()->count(), 'The whole seed runs in one transaction.');
    }

    public function test_unsealed_rows_are_never_changed(): void
    {
        TypeEffectiveness::query()->create(['ruleset' => 'pve-0.2', 'multiplier' => 0.5] + self::CELL);

        $this->assertThrows(fn () => $this->importer()->seedTypeChartOnly(), RuntimeException::class);
        $this->assertSame(0.5, TypeEffectiveness::query()->sole()->multiplier);
        $this->assertFalse(TypeChartVersion::query()->where('version', 'pve-0.2')->exists());
    }

    public function test_a_new_rules_version_receives_its_own_chart(): void
    {
        $this->importer()->seedTypeChartOnly();
        config(['game.pve.rules_version' => 'pve-0.3']);

        $rows = $this->importer()->seedTypeChartOnly();

        $this->assertSame(2 * $rows, TypeEffectiveness::query()->count());
        $checksums = TypeChartVersion::query()->whereIn('version', ['pve-0.2', 'pve-0.3'])->pluck('checksum')->unique();
        $this->assertCount(1, $checksums);
    }

    public function test_the_neutral_name_is_reserved_and_empty(): void
    {
        $this->assertSame(0, TypeChartVersion::query()->where('version', TypeChartVersion::NEUTRAL)->sole()->row_count);
        config(['game.pve.rules_version' => TypeChartVersion::NEUTRAL]);

        $this->assertThrows(fn () => $this->importer()->seedTypeChartOnly(), RuntimeException::class, 'reserved');
    }

    private function importer(): SeedCombatDataService
    {
        return app(SeedCombatDataService::class);
    }
}
