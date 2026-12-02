<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\CatalogImportProgressService;
use App\Domain\Catalog\Models\CatalogImportCheckpoint;
use Illuminate\Console\Command;

final class ResetCatalogImportCheckpointCommand extends Command
{
    protected $signature = 'catalog:checkpoint-reset
                            {keys?* : Checkpoint keys (default: creatures.national combat.learnsets)}';

    protected $description = 'Clear production catalog import checkpoints without importing data';

    public function handle(CatalogImportProgressService $progress): int
    {
        $keys = $this->argument('keys');
        if ($keys === []) {
            $keys = [
                CatalogImportCheckpoint::KEY_CREATURES_NATIONAL,
                CatalogImportCheckpoint::KEY_COMBAT_LEARNSETS,
            ];
        }

        foreach ($keys as $key) {
            $progress->reset((string) $key);
            $this->info("Reset checkpoint: {$key}");
        }

        $this->line('BA_STATUS=COMPLETE');

        return self::SUCCESS;
    }
}
