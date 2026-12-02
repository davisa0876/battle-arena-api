<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\CatalogImportProgressService;
use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Application\Catalog\ProductionCatalogBootstrapService;
use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use Illuminate\Console\Command;
use Throwable;

/**
 * One bounded step of the production national import. A workflow invokes it repeatedly and reads the
 * final BA_STATUS line to decide whether to continue.
 */
final class ImportNationalCreaturesBatchCommand extends Command
{
    protected $signature = 'catalog:import-national-batch
                            {--batch=15 : Max missing species to import in this Lambda-safe batch}
                            {--reset-checkpoint : Clear creatures.national checkpoint before running}';

    protected $description = 'Import the next bounded batch of missing national-dex creatures (idempotent, sync, production-safe)';

    public function handle(
        ProductionCatalogBootstrapService $bootstrap,
        CatalogImportProgressService $progress,
    ): int {
        if ($this->option('reset-checkpoint')) {
            $progress->reset(CatalogImportCheckpointKey::CreaturesNational);
            $this->warn('Cleared creatures.national checkpoint.');
        }

        try {
            $result = $bootstrap->importCreatureBatch(
                batchSize: max(1, (int) $this->option('batch')),
                resolveEvolutionsWhenComplete: true,
            );
        } catch (Throwable $exception) {
            // Record the failure without losing the counters or the permanent-skip list.
            $existing = $progress->get(CatalogImportCheckpointKey::CreaturesNational);
            $progress->remember(
                CatalogImportCheckpointKey::CreaturesNational,
                CatalogImportStatus::Failed,
                $existing === null ? 0 : (int) $existing->total_expected,
                $existing === null ? 0 : (int) $existing->present_count,
                $existing === null ? 0 : (int) $existing->missing_count,
                lastError: $exception->getMessage(),
                meta: array_merge(
                    is_array($existing?->meta) ? $existing->meta : [],
                    ['phase' => 'creatures'],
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
                ['Total species', $result['total']],
                ['Present', $result['present']],
                ['Missing', $result['missing']],
                ['Permanently skipped species', $result['skipped_species']],
                ['Batch size', $result['batch_size']],
                ['Imported', $result['imported']],
                ['Updated', $result['updated']],
                ['Failed/skipped', $result['failed']],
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
