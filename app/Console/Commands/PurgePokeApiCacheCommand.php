<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Catalog\PokeApiCachePurgeService;
use Illuminate\Console\Command;

/**
 * Safe, targeted cleanup of legacy PokéAPI JSON cache keys in Redis.
 * Defaults to dry-run. Never runs FLUSHDB/FLUSHALL/cache:clear.
 */
final class PurgePokeApiCacheCommand extends Command
{
    protected $signature = 'cache:purge-pokeapi
                            {--execute : Actually delete matched keys (default is dry-run)}
                            {--scan-count=200 : SCAN COUNT hint (10-1000)}
                            {--delete-batch=100 : Max keys per UNLINK/DEL batch (1-500)}
                            {--max-keys=50000 : Safety cap on matched keys}
                            {--connection= : Redis connection name (defaults to cache store connection)}';

    protected $description = 'SCAN + bounded delete of pokeapi:* cache keys only (dry-run by default)';

    public function handle(PokeApiCachePurgeService $purge): int
    {
        $dryRun = ! $this->option('execute');

        if ($dryRun) {
            $this->warn('Dry-run only. Pass --execute to delete matched keys.');
        } else {
            $this->warn('EXECUTE mode: deleting matched pokeapi:* keys in bounded batches.');
        }

        $result = $purge->purge(
            dryRun: $dryRun,
            scanCount: max(10, (int) $this->option('scan-count')),
            deleteBatch: max(1, (int) $this->option('delete-batch')),
            maxKeys: max(1, (int) $this->option('max-keys')),
            connection: $this->option('connection') ? (string) $this->option('connection') : null,
        );

        $this->table(
            ['Metric', 'Value'],
            [
                ['Pattern', $result['pattern']],
                ['Scanned keys', $result['scanned']],
                ['Matched pokeapi keys', $result['matched']],
                ['Deleted', $result['deleted']],
                ['Dry run', $result['dry_run'] ? 'yes' : 'no'],
                ['Truncated by max-keys', $result['truncated'] ? 'yes' : 'no'],
            ],
        );

        if ($result['truncated']) {
            $this->warn('Stopped early due to --max-keys. Re-run to continue.');
        }

        return self::SUCCESS;
    }
}
