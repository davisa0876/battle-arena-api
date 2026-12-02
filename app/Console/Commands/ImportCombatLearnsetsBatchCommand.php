<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\CatalogImportProgressService;
use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Application\Catalog\ProductionCatalogBootstrapService;
use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use Illuminate\Console\Command;
use Laravel\Telescope\Telescope;
use Throwable;

/**
 * One bounded step of the production learnset import, driven by the BA_STATUS line. The default
 * batch is small because every creature needs several provider requests within one invocation.
 */
final class ImportCombatLearnsetsBatchCommand extends Command
{
    protected $signature = 'combat:import-learnsets-batch
                            {--batch=5 : Max creatures missing learnsets to process in this batch (Lambda timeout-safe)}
                            {--reset-checkpoint : Clear combat.learnsets checkpoint before running}';

    protected $description = 'Import combat moves/learnsets for the next bounded batch of creatures missing learnsets (idempotent)';

    public function handle(
        ProductionCatalogBootstrapService $bootstrap,
        CatalogImportProgressService $progress,
    ): int {
        // Bulk provider payloads exceed the default memory limit, more so while Telescope records them.
        if (function_exists('ini_set')) {
            @ini_set('memory_limit', '512M');
        }
        if (class_exists(Telescope::class)) {
            Telescope::stopRecording();
        }

        if ($this->option('reset-checkpoint')) {
            $progress->reset(CatalogImportCheckpointKey::CombatLearnsets);
            $this->warn('Cleared combat.learnsets checkpoint.');
        }

        try {
            $result = $bootstrap->importCombatBatch(max(1, (int) $this->option('batch')));
        } catch (Throwable $exception) {
            $existing = $progress->get(CatalogImportCheckpointKey::CombatLearnsets);
            $progress->remember(
                CatalogImportCheckpointKey::CombatLearnsets,
                CatalogImportStatus::Failed,
                $existing === null ? 0 : (int) $existing->total_expected,
                $existing === null ? 0 : (int) $existing->present_count,
                $existing === null ? 0 : (int) $existing->missing_count,
                lastError: $exception->getMessage(),
                // Preserve skipped_creature_ids / progress meta across infrastructure failures.
                meta: array_merge(
                    is_array($existing?->meta) ? $existing->meta : [],
                    ['phase' => 'combat'],
                ),
            );
            $this->error($exception->getMessage());
            $this->line(BatchWorkflowStatus::Failed->toBaStatusLine());

            return self::FAILURE;
        }

        $this->table(
            ['Metric', 'Value'],
            [
                ['Status', $result['status']],
                ['Creatures', $result['total_creatures']],
                ['With learnsets', $result['with_learnsets']],
                ['Missing', $result['missing']],
                ['Batch size', $result['batch_size']],
                ['Moves upserted', $result['moves_upserted']],
                ['Learnable links', $result['learnable_links']],
                ['Type rows', $result['type_rows']],
                ['Skipped', $result['skipped_creatures']],
            ],
        );

        foreach (array_slice($result['errors'], 0, 20) as $error) {
            $this->warn($error);
        }

        $status = BatchWorkflowStatus::from($result['status']);
        $this->line($status->toBaStatusLine());

        return self::SUCCESS;
    }
}
