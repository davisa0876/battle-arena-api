<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\CatalogImportProgressService;
use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use Illuminate\Console\Command;

/**
 * Clears checkpoints, including permanent-skip lists, so skipped entries are retried.
 */
final class ResetCatalogImportCheckpointCommand extends Command
{
    protected $signature = 'catalog:checkpoint-reset
                            {keys?* : Checkpoint keys (default: creatures.national combat.learnsets)}';

    protected $description = 'Clear production catalog import checkpoints without importing data';

    public function handle(CatalogImportProgressService $progress): int
    {
        $keys = $this->argument('keys');
        if ($keys === []) {
            $keys = array_map(
                static fn (CatalogImportCheckpointKey $key): string => $key->value,
                CatalogImportCheckpointKey::cases(),
            );
        }

        foreach ($keys as $key) {
            $progress->reset((string) $key);
            $this->info("Reset checkpoint: {$key}");
        }

        $this->line(BatchWorkflowStatus::Complete->toBaStatusLine());

        return self::SUCCESS;
    }
}
