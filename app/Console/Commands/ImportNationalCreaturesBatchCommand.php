<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\CatalogImportProgressService;
use App\Application\Catalog\ProductionCatalogBootstrapService;
use App\Domain\Catalog\Models\CatalogImportCheckpoint;
use Illuminate\Console\Command;
use Throwable;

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
            $progress->reset(CatalogImportCheckpoint::KEY_CREATURES_NATIONAL);
            $this->warn('Cleared creatures.national checkpoint.');
        }

        try {
            $result = $bootstrap->importCreatureBatch(
                batchSize: max(1, (int) $this->option('batch')),
                resolveEvolutionsWhenComplete: true,
            );
        } catch (Throwable $exception) {
            $existing = $progress->get(CatalogImportCheckpoint::KEY_CREATURES_NATIONAL);
            $progress->remember(
                CatalogImportCheckpoint::KEY_CREATURES_NATIONAL,
                CatalogImportCheckpoint::STATUS_FAILED,
                (int) ($existing?->total_expected ?? 0),
                (int) ($existing?->present_count ?? 0),
                (int) ($existing?->missing_count ?? 0),
                lastError: $exception->getMessage(),
                meta: array_merge(
                    is_array($existing?->meta) ? $existing->meta : [],
                    ['phase' => 'creatures'],
                ),
            );
            $this->error($exception->getMessage());
            $this->line('BA_STATUS=FAILED');

            return self::FAILURE;
        }

        $this->table(
            ['Metric', 'Value'],
            [
                ['Status', $result['status']],
                ['Total species', $result['total']],
                ['Present', $result['present']],
                ['Missing', $result['missing']],
                ['Batch size', $result['batch_size']],
                ['Imported', $result['imported']],
                ['Updated', $result['updated']],
                ['Failed/skipped', $result['failed']],
            ],
        );

        foreach (array_slice($result['errors'], 0, 20) as $error) {
            $this->warn($error);
        }

        $this->line('BA_STATUS='.strtoupper($result['status']));

        return self::SUCCESS;
    }
}
