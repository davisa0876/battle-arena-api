<?php

declare(strict_types=1);

namespace App\Application\Catalog;

use App\Infrastructure\External\PokeApi\PokeApiClient;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Targeted Redis cleanup for legacy PokéAPI response keys written before
 * POKEAPI_CACHE_STORE=array. Uses SCAN + bounded UNLINK/DEL batches only.
 *
 * Never FLUSHDB / FLUSHALL / cache:clear.
 */
final class PokeApiCachePurgeService
{
    public const DEFAULT_MATCH = '*'.PokeApiClient::CACHE_KEY_PREFIX.'*';

    public const DEFAULT_COUNT = 200;

    public const DEFAULT_DELETE_BATCH = 100;

    public const DEFAULT_MAX_KEYS = 50_000;

    /**
     * Cursor-based SCAN, so Redis is never blocked. Dry run by default. `maxKeys` bounds one run;
     * `truncated` signals that matches remain.
     *
     * @return array{
     *   scanned: int,
     *   matched: int,
     *   deleted: int,
     *   dry_run: bool,
     *   pattern: string,
     *   truncated: bool
     * }
     */
    public function purge(
        bool $dryRun = true,
        int $scanCount = self::DEFAULT_COUNT,
        int $deleteBatch = self::DEFAULT_DELETE_BATCH,
        int $maxKeys = self::DEFAULT_MAX_KEYS,
        ?string $connection = null,
    ): array {
        if ($scanCount < 10 || $scanCount > 1000) {
            throw new InvalidArgumentException('scanCount must be between 10 and 1000.');
        }
        if ($deleteBatch < 1 || $deleteBatch > 500) {
            throw new InvalidArgumentException('deleteBatch must be between 1 and 500.');
        }
        if ($maxKeys < 1 || $maxKeys > 200_000) {
            throw new InvalidArgumentException('maxKeys must be between 1 and 200000.');
        }

        $redis = Redis::connection($connection ?? (string) config('cache.stores.redis.connection', 'cache'));
        $pattern = self::DEFAULT_MATCH;
        $cursor = '0';
        $scanned = 0;
        $matched = 0;
        $deleted = 0;
        $truncated = false;
        $pending = [];

        do {
            /** @var array{0: string|int, 1: list<string>}|list<mixed> $result */
            $result = $redis->scan($cursor, ['match' => $pattern, 'count' => $scanCount]);
            if (! is_array($result) || count($result) < 2) {
                throw new RuntimeException('Redis SCAN returned an unexpected payload.');
            }

            $cursor = (string) $result[0];
            /** @var list<string> $keys */
            $keys = array_values(array_filter(
                (array) $result[1],
                static fn (mixed $key): bool => is_string($key) && $key !== '',
            ));
            $scanned += count($keys);

            foreach ($keys as $key) {
                if (! str_contains($key, PokeApiClient::CACHE_KEY_PREFIX)) {
                    continue;
                }

                $matched++;
                if ($matched > $maxKeys) {
                    $truncated = true;
                    break 2;
                }

                if ($dryRun) {
                    continue;
                }

                $pending[] = $key;
                if (count($pending) >= $deleteBatch) {
                    $deleted += $this->deleteBatch($redis, $pending);
                    $pending = [];
                }
            }
        } while ($cursor !== '0');

        if (! $dryRun && $pending !== []) {
            $deleted += $this->deleteBatch($redis, $pending);
        }

        return [
            'scanned' => $scanned,
            'matched' => $matched,
            'deleted' => $dryRun ? 0 : $deleted,
            'dry_run' => $dryRun,
            'pattern' => $pattern,
            'truncated' => $truncated,
        ];
    }

    /**
     * Prefers UNLINK (asynchronous reclaim) and falls back to DEL where it is unavailable.
     * Accepts Laravel Redis Connection or a test double with the same command surface.
     *
     * @param  list<string>  $keys
     */
    private function deleteBatch(object $redis, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }

        try {
            /** @var mixed $unlinked */
            $unlinked = $redis->command('unlink', $keys);

            return (int) $unlinked;
        } catch (Throwable) {
            /** @var mixed $deleted */
            $deleted = $redis->del(...$keys);

            return (int) $deleted;
        }
    }
}
