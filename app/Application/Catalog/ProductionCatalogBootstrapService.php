<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Application\Battles\CombatMovesImportService;
use App\Application\Battles\SeedCombatDataService;
use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Application\Creatures\Services\CreatureImportService;
use App\Domain\Battle\Models\CreatureLearnableMove;
use App\Domain\Battle\Models\Move;
use App\Domain\Battle\Models\TypeEffectiveness;
use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use App\Domain\Creatures\Models\Creature;
use RuntimeException;

/**
 * Production-safe, idempotent national catalog bootstrap under sync queue + Lambda timeouts.
 * Development seeders/fixtures are never used here except the Gen-9 type chart fixture
 * (authoritative rules data, not player/dev accounts).
 */
final class ProductionCatalogBootstrapService
{
    public function __construct(
        private readonly CreatureImportService $creatures,
        private readonly CombatMovesImportService $combat,
        private readonly SeedCombatDataService $typeChart,
        private readonly CatalogImportProgressService $progress,
    ) {}

    /**
     * Imports the next slice of missing national-dex species. Callers repeat until `status` is
     * `complete`; each call is bounded (1..40 species) to fit one Lambda invocation.
     *
     * Progress is derived from the creatures table, so reruns are safe. The checkpoint adds the
     * species that must be skipped. If every species in a batch fails transiently, the provider
     * exception propagates and the checkpoint is left unchanged.
     *
     * @return array{
     *   status: 'continue'|'complete',
     *   total: int,
     *   present: int,
     *   missing: int,
     *   batch_size: int,
     *   imported: int,
     *   updated: int,
     *   skipped_species: int,
     *   failed: int,
     *   errors: list<string>
     * }
     */
    public function importCreatureBatch(int $batchSize, bool $resolveEvolutionsWhenComplete = true): array
    {
        $batchSize = max(1, min(40, $batchSize));
        $allIds = $this->creatures->listNationalDexSpeciesIds();
        $total = count($allIds);

        $presentIds = Creature::query()
            ->where('provider', 'pokeapi')
            ->whereNotNull('species_external_id')
            ->whereIn('species_external_id', $allIds)
            ->pluck('species_external_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $absent = array_values(array_diff($allIds, $presentIds));
        $present = $total - count($absent);
        // Species that can never be imported must not stay at the head of every batch.
        $skipped = array_values(array_intersect($this->skippedSpeciesIds(), $absent));
        $missing = array_values(array_diff($absent, $skipped));

        if ($missing === []) {
            if ($resolveEvolutionsWhenComplete) {
                $this->creatures->resolveEvolutionLinks();
            }

            $this->progress->remember(
                CatalogImportCheckpointKey::CreaturesNational,
                CatalogImportStatus::Complete,
                $total,
                $present,
                0,
                meta: ['phase' => 'creatures', 'skipped_species_ids' => $skipped],
            );

            return [
                'status' => BatchWorkflowStatus::Complete->value,
                'total' => $total,
                'present' => $present,
                'skipped_species' => count($skipped),
                'missing' => 0,
                'batch_size' => 0,
                'imported' => 0,
                'updated' => 0,
                'failed' => 0,
                'errors' => [],
            ];
        }

        $batch = array_slice($missing, 0, $batchSize);
        $summary = $this->creatures->importSpeciesIds($batch, resolveEvolutions: false);

        // Recount from the database rather than trusting the batch summary.
        $presentAfter = Creature::query()
            ->where('provider', 'pokeapi')
            ->whereNotNull('species_external_id')
            ->whereIn('species_external_id', $allIds)
            ->count();
        $presentAfterIds = Creature::query()
            ->where('provider', 'pokeapi')
            ->whereIn('species_external_id', $allIds)
            ->pluck('species_external_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $skipped = array_values(array_diff(
            array_unique([...$skipped, ...$summary['permanent_skip_ids']]),
            $presentAfterIds,
        ));
        $missingAfter = count(array_diff($allIds, $presentAfterIds, $skipped));
        $complete = $missingAfter === 0;

        if ($complete && $resolveEvolutionsWhenComplete) {
            $this->creatures->resolveEvolutionLinks();
        }

        $this->progress->remember(
            CatalogImportCheckpointKey::CreaturesNational,
            $complete ? CatalogImportStatus::Complete : CatalogImportStatus::InProgress,
            $total,
            $presentAfter,
            $missingAfter,
            count($batch),
            $summary['imported'] + $summary['updated'],
            $summary['failed'] + $summary['skipped'],
            $summary['errors'][0] ?? null,
            ['phase' => 'creatures', 'batch_ids' => $batch, 'skipped_species_ids' => $skipped],
        );

        return [
            'status' => ($complete ? BatchWorkflowStatus::Complete : BatchWorkflowStatus::Continue)->value,
            'total' => $total,
            'present' => $presentAfter,
            'skipped_species' => count($skipped),
            'missing' => $missingAfter,
            'batch_size' => count($batch),
            'imported' => $summary['imported'],
            'updated' => $summary['updated'],
            'failed' => $summary['failed'] + $summary['skipped'],
            'errors' => $summary['errors'],
        ];
    }

    /**
     * Imports learnsets for the next slice of creatures that have none. Requires the creature
     * catalog; also ensures the type chart is seeded.
     *
     * @return array{
     *   status: 'continue'|'complete',
     *   total_creatures: int,
     *   with_learnsets: int,
     *   missing: int,
     *   batch_size: int,
     *   creatures: int,
     *   moves_upserted: int,
     *   learnable_links: int,
     *   type_rows: int,
     *   skipped_creatures: int,
     *   errors: list<string>
     * }
     */
    public function importCombatBatch(int $batchSize): array
    {
        $batchSize = max(1, min(40, $batchSize));
        $typeRows = $this->typeChart->seedTypeChartOnly();

        $creatureIds = Creature::query()
            ->where('provider', 'pokeapi')
            ->whereNotNull('external_id')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $total = count($creatureIds);
        if ($total === 0) {
            throw new RuntimeException('No pokeapi creatures present; import the national catalog first.');
        }

        $withLearnsets = CreatureLearnableMove::query()
            ->whereIn('creature_id', $creatureIds)
            ->distinct()
            ->count('creature_id');

        // A creature counts as covered once it has any learnable move, in any version group.
        $covered = CreatureLearnableMove::query()
            ->whereIn('creature_id', $creatureIds)
            ->distinct()
            ->pluck('creature_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $existing = $this->progress->get(CatalogImportCheckpointKey::CombatLearnsets);
        /** @var list<int> $skippedIds */
        $skippedIds = array_values(array_map(
            'intval',
            (array) (($existing?->meta['skipped_creature_ids'] ?? [])),
        ));

        $missingIds = array_values(array_diff($creatureIds, $covered, $skippedIds));
        if ($missingIds === []) {
            $this->progress->remember(
                CatalogImportCheckpointKey::CombatLearnsets,
                CatalogImportStatus::Complete,
                $total,
                $withLearnsets,
                0,
                meta: [
                    'phase' => 'combat',
                    'type_rows' => $typeRows,
                    'skipped_creature_ids' => $skippedIds,
                ],
            );

            return [
                'status' => BatchWorkflowStatus::Complete->value,
                'total_creatures' => $total,
                'with_learnsets' => $withLearnsets,
                'missing' => 0,
                'batch_size' => 0,
                'creatures' => 0,
                'moves_upserted' => 0,
                'learnable_links' => 0,
                'type_rows' => $typeRows,
                'skipped_creatures' => count($skippedIds),
                'errors' => [],
            ];
        }

        $batchIds = array_slice($missingIds, 0, $batchSize);
        $slugs = Creature::query()
            ->whereIn('id', $batchIds)
            ->orderBy('id')
            ->pluck('slug')
            ->map(static fn ($slug): string => (string) $slug)
            ->all();

        $result = $this->combat->importFromPokeApi(creatureLimit: null, slugs: $slugs);

        // Only permanently skip creatures with durable empty learnsets / 404s.
        // Transient infra failures (Redis quota, 5xx, timeouts) must remain retryable.
        $skippedIds = array_values(array_unique([
            ...$skippedIds,
            ...($result['permanent_skip_creature_ids'] ?? []),
        ]));

        $coveredAfter = CreatureLearnableMove::query()
            ->whereIn('creature_id', $creatureIds)
            ->distinct()
            ->pluck('creature_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $withAfter = count($coveredAfter);
        $remaining = count(array_values(array_diff($creatureIds, $coveredAfter, $skippedIds)));
        $complete = $remaining === 0;

        $this->progress->remember(
            CatalogImportCheckpointKey::CombatLearnsets,
            $complete ? CatalogImportStatus::Complete : CatalogImportStatus::InProgress,
            $total,
            $withAfter,
            $remaining,
            count($slugs),
            max(0, $result['creatures'] - $result['skipped_creatures']),
            $result['skipped_creatures'],
            $result['errors'][0] ?? null,
            [
                'phase' => 'combat',
                'batch_slugs' => $slugs,
                'type_rows' => $typeRows,
                'skipped_creature_ids' => $skippedIds,
                'transient_fail_creature_ids' => $result['transient_fail_creature_ids'] ?? [],
            ],
        );

        return [
            'status' => ($complete ? BatchWorkflowStatus::Complete : BatchWorkflowStatus::Continue)->value,
            'total_creatures' => $total,
            'with_learnsets' => $withAfter,
            'missing' => $remaining,
            'batch_size' => count($slugs),
            'creatures' => $result['creatures'],
            'moves_upserted' => $result['moves_upserted'],
            'learnable_links' => $result['learnable_links'],
            'type_rows' => $typeRows,
            'skipped_creatures' => count($skippedIds),
            'errors' => $result['errors'],
        ];
    }

    /**
     * Read-only integrity report over the imported catalog.
     *
     * With $requireCompleteCatalog, permanently skipped species count as accounted for, but every
     * imported creature must have a learnset (creatures skipped by the combat import still fail).
     *
     * @return array{ok: bool, failures: list<string>, metrics: array<string, int>}
     */
    public function validate(bool $requireCompleteCatalog): array
    {
        $failures = [];
        $nationalIds = [];
        try {
            $nationalIds = $this->creatures->listNationalDexSpeciesIds();
        } catch (\Throwable $e) {
            if ($requireCompleteCatalog) {
                $failures[] = 'Unable to list national dex species IDs: '.$e->getMessage();
            }
        }

        $expected = count($nationalIds);
        $creatures = Creature::query()->where('provider', 'pokeapi')->where('is_default_form', true)->count();
        $withSpecies = Creature::query()->where('provider', 'pokeapi')->whereNotNull('species_external_id')->count();
        $evolvedLinked = Creature::query()
            ->where('provider', 'pokeapi')
            ->whereNotNull('evolves_from_species_external_id')
            ->whereNotNull('evolves_from_id')
            ->count();
        $needsLink = Creature::query()
            ->where('provider', 'pokeapi')
            ->whereNotNull('evolves_from_species_external_id')
            ->whereNull('evolves_from_id')
            ->count();
        $moves = Move::query()->count();
        $typeRows = TypeEffectiveness::query()->count();
        $learnsets = CreatureLearnableMove::query()->count();
        $creaturesWithLearnsets = CreatureLearnableMove::query()->distinct()->count('creature_id');

        if ($creatures < 1) {
            $failures[] = 'No pokeapi default-form creatures in catalog.';
        }
        $skippedSpecies = count(array_intersect($this->skippedSpeciesIds(), $nationalIds));
        if ($requireCompleteCatalog && $expected > 0 && $withSpecies + $skippedSpecies < $expected) {
            $failures[] = "National catalog incomplete: {$withSpecies}/{$expected} species present ({$skippedSpecies} permanently skipped).";
        }
        if ($needsLink > 0) {
            $failures[] = "Evolution links unresolved for {$needsLink} creature(s).";
        }
        if ($typeRows < 1) {
            $failures[] = 'Type effectiveness chart is empty.';
        }
        if ($moves < 1) {
            $failures[] = 'Combat moves catalog is empty.';
        }
        if ($learnsets < 1 || $creaturesWithLearnsets < 1) {
            $failures[] = 'Learnable move links are missing.';
        }
        if ($requireCompleteCatalog && $withSpecies > 0 && $creaturesWithLearnsets < $withSpecies) {
            $failures[] = "Learnsets incomplete: {$creaturesWithLearnsets}/{$withSpecies} creatures have learnable moves.";
        }

        return [
            'ok' => $failures === [],
            'failures' => $failures,
            'metrics' => [
                'national_expected' => $expected,
                'creatures_default_forms' => $creatures,
                'creatures_with_species_id' => $withSpecies,
                'species_permanently_skipped' => $skippedSpecies,
                'evolution_links_resolved' => $evolvedLinked,
                'evolution_links_missing' => $needsLink,
                'moves' => $moves,
                'type_effectiveness_rows' => $typeRows,
                'learnable_move_rows' => $learnsets,
                'creatures_with_learnsets' => $creaturesWithLearnsets,
            ],
        ];
    }

    /**
     * Species recorded as permanently unimportable in the PostgreSQL checkpoint.
     * `catalog:import-national-batch --reset-checkpoint` clears the list to retry them.
     *
     * @return list<int>
     */
    private function skippedSpeciesIds(): array
    {
        $checkpoint = $this->progress->get(CatalogImportCheckpointKey::CreaturesNational);

        return array_values(array_map(
            static fn ($id): int => (int) $id,
            (array) ($checkpoint?->meta['skipped_species_ids'] ?? []),
        ));
    }
}
