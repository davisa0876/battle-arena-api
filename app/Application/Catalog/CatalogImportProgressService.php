<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use App\Domain\Catalog\Models\CatalogImportCheckpoint;
use Illuminate\Support\Carbon;

/**
 * Persists one checkpoint row per import stream in PostgreSQL, so progress and skip lists survive
 * Lambda invocations and do not depend on Redis.
 */
final class CatalogImportProgressService
{
    /**
     * Upserts the checkpoint. `meta` is replaced, not merged: callers must carry skip lists forward.
     *
     * @param  array<string, mixed>  $meta
     */
    public function remember(
        CatalogImportCheckpointKey|string $key,
        CatalogImportStatus|string $status,
        int $totalExpected,
        int $presentCount,
        int $missingCount,
        int $batchSize = 0,
        int $batchSucceeded = 0,
        int $batchFailed = 0,
        ?string $lastError = null,
        array $meta = [],
    ): CatalogImportCheckpoint {
        $keyEnum = $key instanceof CatalogImportCheckpointKey
            ? $key
            : CatalogImportCheckpointKey::from($key);
        $statusEnum = $status instanceof CatalogImportStatus
            ? $status
            : CatalogImportStatus::from($status);

        /** @var CatalogImportCheckpoint $checkpoint */
        $checkpoint = CatalogImportCheckpoint::query()->updateOrCreate(
            ['key' => $keyEnum->value],
            [
                'status' => $statusEnum,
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

    /**
     * Deletes the checkpoint, including its permanent-skip list. Imported data is untouched.
     */
    public function reset(CatalogImportCheckpointKey|string $key): void
    {
        $keyEnum = $key instanceof CatalogImportCheckpointKey
            ? $key
            : CatalogImportCheckpointKey::from($key);

        CatalogImportCheckpoint::query()->whereKey($keyEnum->value)->delete();
    }

    public function get(CatalogImportCheckpointKey|string $key): ?CatalogImportCheckpoint
    {
        $keyEnum = $key instanceof CatalogImportCheckpointKey
            ? $key
            : CatalogImportCheckpointKey::from($key);

        return CatalogImportCheckpoint::query()->find($keyEnum->value);
    }
}
