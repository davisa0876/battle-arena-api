<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Application\Catalog\ProductionCatalogBootstrapService;
use Illuminate\Console\Command;

/**
 * Read-only gate after a production import; exits non-zero when the catalog is not usable.
 */
final class ValidateProductionCatalogCommand extends Command
{
    protected $signature = 'catalog:validate-production
                            {--require-complete : Fail unless the full national catalog and learnsets are present}';

    protected $description = 'Validate production reference data (creatures, evolutions, moves, type chart, learnsets)';

    public function handle(ProductionCatalogBootstrapService $bootstrap): int
    {
        $result = $bootstrap->validate(requireCompleteCatalog: (bool) $this->option('require-complete'));

        $rows = [];
        foreach ($result['metrics'] as $key => $value) {
            $rows[] = [$key, $value];
        }
        $this->table(['Metric', 'Value'], $rows);

        if (! $result['ok']) {
            foreach ($result['failures'] as $failure) {
                $this->error($failure);
            }
            $this->line(BatchWorkflowStatus::Failed->toBaStatusLine());

            return self::FAILURE;
        }

        $this->info('Production catalog validation passed.');
        $this->line(BatchWorkflowStatus::Complete->toBaStatusLine());

        return self::SUCCESS;
    }
}
