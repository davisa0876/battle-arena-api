<?php

namespace App\Application\Battles;

use App\Domain\Battle\Models\CreatureLearnableMove;
use App\Domain\Battle\Models\Move;
use App\Domain\Battle\Models\TypeChartVersion;
use App\Domain\Battle\Models\TypeEffectiveness;
use App\Domain\Battle\TypeChartChecksum;
use App\Domain\Creatures\Models\Creature;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Fixture-based, idempotent bootstrap of the PvE combat catalog (no network):
 *  - upserts the MVP moves from database/data/pve_mvp_moves.json,
 *  - inserts and seals the type chart from database/data/type_effectiveness_gen9.json (never rewritten),
 *  - attaches **all** type-matching MVP moves (normal fallbacks only when no typed match) to every
 *    catalog creature. No artificial 4-move loadout cap — PvP uses owned collection creatures.
 *
 * Prefer {@see CombatMovesImportService} for live PokéAPI learnsets; keep this for CI / --fixture.
 */
class SeedCombatDataService
{
    public const MOVES_FIXTURE = 'database/data/pve_mvp_moves.json';

    public const TYPES_FIXTURE = 'database/data/type_effectiveness_gen9.json';

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly PveRulesProvider $rules,
    ) {}

    /**
     * @return array{moves: int, type_rows: int, learnable_moves: int, creatures: int}
     */
    public function seed(): array
    {
        return $this->db->transaction(function (): array {
            $moves = $this->seedMoves();
            $typeRows = $this->seedTypeChart();
            [$learnable, $creatures] = $this->seedLearnableMoves();

            return [
                'moves' => $moves,
                'type_rows' => $typeRows,
                'learnable_moves' => $learnable,
                'creatures' => $creatures,
            ];
        });
    }

    /**
     * Ensures the sealed type chart only; safe to run before every production combat batch.
     * Used by the live PokéAPI combat importer (type chart stays fixture-only Gen 9).
     */
    public function seedTypeChartOnly(): int
    {
        return $this->db->transaction(fn (): int => $this->seedTypeChart());
    }

    private function seedMoves(): int
    {
        $supported = (array) config('game.pve.mvp_move_slugs', []);
        $count = 0;

        foreach ($this->readFixture(self::MOVES_FIXTURE) as $row) {
            Move::query()->updateOrCreate(
                ['slug' => (string) $row['slug']],
                [
                    'provider' => 'pokeapi',
                    'external_id' => $row['external_id'] ?? null,
                    'name' => (string) $row['name'],
                    'power' => $row['power'] ?? null,
                    'accuracy' => $row['accuracy'] ?? null,
                    'pp' => (int) $row['pp'],
                    'damage_class' => (string) $row['damage_class'],
                    'type_slug' => (string) $row['type_slug'],
                    'priority' => (int) ($row['priority'] ?? 0),
                    'version_group' => $this->rules->versionGroup(),
                    // An empty allow-list marks every fixture move as supported.
                    'is_mvp_supported' => $supported === [] || in_array($row['slug'], $supported, true),
                ],
            );
            $count++;
        }

        return $count;
    }

    /**
     * Insert-only: the chart of the current rules version is written once and sealed. A later run
     * with the same chart writes nothing; a different chart needs a new rules version.
     *
     * @return int rows in the chart
     */
    private function seedTypeChart(): int
    {
        $version = $this->rules->rulesVersion();
        if ($version === TypeChartVersion::NEUTRAL) {
            throw new RuntimeException('The type chart name "neutral" is reserved.');
        }

        $rows = array_map(static fn (array $row): array => [
            'ruleset' => $version,
            'attacking_type_slug' => (string) $row['attacking_type_slug'],
            'defending_type_slug' => (string) $row['defending_type_slug'],
            'multiplier' => (float) $row['multiplier'],
        ], $this->readFixture(self::TYPES_FIXTURE));
        $checksum = TypeChartChecksum::of($rows);
        $differs = "Type chart {$version} differs from the stored one; publish the change under a new rules version.";

        $sealed = TypeChartVersion::query()->where('version', $version)->first();
        if ($sealed !== null) {
            if ($sealed->checksum !== $checksum) {
                throw new RuntimeException($differs);
            }

            return count($rows);
        }

        $stored = TypeEffectiveness::query()->where('ruleset', $version)->get()->toArray();
        if ($stored === []) {
            $now = now();
            TypeEffectiveness::query()->insert(array_map(
                static fn (array $row): array => $row + ['created_at' => $now, 'updated_at' => $now],
                $rows,
            ));
        } elseif (TypeChartChecksum::of($stored) !== $checksum) {
            throw new RuntimeException($differs);
        }

        TypeChartVersion::query()->create([
            'version' => $version,
            'checksum' => $checksum,
            'row_count' => count($rows),
            'sealed_at' => now(),
        ]);

        return count($rows);
    }

    /**
     * @return array{0: int, 1: int} [learnable rows ensured, creatures processed]
     */
    private function seedLearnableMoves(): array
    {
        $mvpMoves = Move::query()
            ->where('is_mvp_supported', true)
            ->whereIn('damage_class', ['physical', 'special'])
            ->where('power', '>', 0)
            ->orderBy('id')
            ->get();

        $versionGroup = $this->rules->versionGroup();
        $ensured = 0;
        $creatures = 0;

        // Full catalog: every supported typed MVP move (no 4-move cap).
        Creature::query()->with('types')->orderBy('id')->chunkById(200, function ($chunk) use (
            $mvpMoves,
            $versionGroup,
            &$ensured,
            &$creatures,
        ): void {
            foreach ($chunk as $creature) {
                /** @var Creature $creature */
                $types = $creature->types->pluck('slug')->all();

                $matching = $mvpMoves->filter(fn (Move $m): bool => in_array($m->type_slug, $types, true));
                $fallback = $mvpMoves->filter(fn (Move $m): bool => $m->type_slug === 'normal');
                $picked = ($matching->isNotEmpty() ? $matching : $fallback)->unique('id');
                $pickedIds = $picked->pluck('id')->map(static fn ($id): int => (int) $id)->all();

                foreach ($picked as $move) {
                    CreatureLearnableMove::query()->updateOrCreate(
                        ['creature_id' => $creature->id, 'move_id' => $move->id, 'version_group' => $versionGroup],
                        ['learn_level' => 1, 'learn_method' => 'level-up'],
                    );
                    $ensured++;
                }

                // Drop stale rows from older capped/merge policies (e.g. normals glued onto typed sets).
                CreatureLearnableMove::query()
                    ->where('creature_id', $creature->id)
                    ->where('version_group', $versionGroup)
                    ->when(
                        $pickedIds !== [],
                        fn ($q) => $q->whereNotIn('move_id', $pickedIds),
                        fn ($q) => $q,
                    )
                    ->delete();

                $creatures++;
            }
        });

        return [$ensured, $creatures];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readFixture(string $relativePath): array
    {
        $path = base_path($relativePath);
        if (! File::isFile($path)) {
            throw new RuntimeException("Missing combat fixture: {$relativePath}");
        }

        $decoded = json_decode((string) File::get($path), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_values($decoded) : [];
    }
}
