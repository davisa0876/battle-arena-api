<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Domain\Catalog\Models\CatalogImportCheckpoint;
use Illuminate\Support\Carbon;

final class CatalogImportProgressService
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function remember(
        string $key,
        string $status,
        int $totalExpected,
        int $presentCount,
        int $missingCount,
        int $batchSize = 0,
        int $batchSucceeded = 0,
        int $batchFailed = 0,
        ?string $lastError = null,
        array $meta = [],
    ): CatalogImportCheckpoint {
        /** @var CatalogImportCheckpoint $checkpoint */
        $checkpoint = CatalogImportCheckpoint::query()->updateOrCreate(
            ['key' => $key],
            [
                'status' => $status,
                'total_expected' => $totalExpected,
                'present_count' => $presentCount,
                'missing_count' => $missingCount,
                'last_batch_size' => $batchSize,
                'last_batch_succeeded' => $batchSucceeded,
                'last_batch_failed' => $batchFailed,
                'last_error' => $lastError,
                'meta' => $meta === [] ? null : $meta,
                'last_batch_at' => Carbon::now(),
            ],
        );

        return $checkpoint;
    }

    public function reset(string $key): void
    {
        CatalogImportCheckpoint::query()->whereKey($key)->delete();
    }

    public function get(string $key): ?CatalogImportCheckpoint
    {
        return CatalogImportCheckpoint::query()->find($key);
    }
}
