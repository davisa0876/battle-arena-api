<?php

namespace App\Infrastructure\External\PokeApi;

use App\Application\Creatures\Exceptions\CreatureProviderException;
use App\Infrastructure\External\PokeApi\Enums\PokeApiCacheStore;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Read-only PokeAPI HTTP client used by catalog imports; live battles never call it.
 *
 * Courtesy delay before every uncached request, bounded retries and a response cache. The cache
 * defaults to the in-process array store (invocation-scoped on Lambda) because bulk responses
 * exhausted the Redis quota. Cache failures are logged and never fail a request.
 */
final class PokeApiClient
{
    public const CACHE_KEY_PREFIX = 'pokeapi:';

    public function __construct(
        private readonly string $baseUrl,
        private readonly float $timeoutSeconds,
        private readonly int $retryTimes,
        private readonly int $retrySleepMs,
        private readonly int $requestDelayMs,
        private readonly int $cacheTtlSeconds,
        private readonly PokeApiCacheStore $cacheStore = PokeApiCacheStore::Array,
        private readonly int $retrySleepMaxMs = 2000,
        private readonly int $retryJitterMs = 100,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getPokemon(int $externalId): array
    {
        return $this->getJson("/pokemon/{$externalId}", self::CACHE_KEY_PREFIX."pokemon:{$externalId}");
    }

    /**
     * @return array<string, mixed>
     */
    public function getPokemonSpecies(int $speciesExternalId): array
    {
        return $this->getJson("/pokemon-species/{$speciesExternalId}", self::CACHE_KEY_PREFIX."species:{$speciesExternalId}");
    }

    /**
     * @param  int|string  $idOrSlug  PokéAPI move id or slug
     * @return array<string, mixed>
     */
    public function getMove(int|string $idOrSlug): array
    {
        $key = is_int($idOrSlug) ? (string) $idOrSlug : mb_strtolower(trim($idOrSlug));

        return $this->getJson("/move/{$key}", self::CACHE_KEY_PREFIX."move:{$key}");
    }

    /**
     * National dex species IDs (stable catalog universe for Battle Arena).
     *
     * @return list<int>
     */
    public function listSpeciesExternalIds(): array
    {
        $payload = $this->getJson('/pokemon-species?limit=1&offset=0', self::CACHE_KEY_PREFIX.'species:count');
        $count = (int) ($payload['count'] ?? 0);
        if ($count < 1) {
            throw new CreatureProviderException('PokéAPI returned an empty pokemon-species catalog.');
        }

        $ids = [];
        $offset = 0;
        $limit = 200;

        while ($offset < $count) {
            $page = $this->getJson(
                "/pokemon-species?limit={$limit}&offset={$offset}",
                self::CACHE_KEY_PREFIX."species:page:{$offset}:{$limit}",
            );

            foreach ($page['results'] ?? [] as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $url = (string) ($row['url'] ?? '');
                if (preg_match('#/pokemon-species/(\d+)/?#', $url, $matches) !== 1) {
                    continue;
                }

                $ids[] = (int) $matches[1];
            }

            $offset += $limit;
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    public function cacheStore(): PokeApiCacheStore
    {
        return $this->cacheStore;
    }

    public function cacheStoreName(): string
    {
        return $this->cacheStore->value;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws CreatureProviderException message includes the HTTP status, which
     *                                   CreatureProviderException::isPermanent() relies on
     */
    private function getJson(string $path, string $cacheKey): array
    {
        if ($this->cacheTtlSeconds > 0) {
            $cached = $this->readCache($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        if ($this->requestDelayMs > 0) {
            usleep($this->requestDelayMs * 1000);
        }

        try {
            $response = Http::baseUrl(rtrim($this->baseUrl, '/'))
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->retry(
                    times: max(0, $this->retryTimes),
                    sleepMilliseconds: function (int $attempt): int {
                        return $this->retryDelayMilliseconds($attempt);
                    },
                    when: function (Throwable $exception): bool {
                        return $this->shouldRetry($exception);
                    },
                    throw: false,
                )
                ->get($path);
        } catch (ConnectionException $exception) {
            throw new CreatureProviderException(
                "PokéAPI connection failed for {$path}: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        if ($response->clientError()) {
            throw new CreatureProviderException(
                "PokéAPI returned HTTP {$response->status()} for {$path}."
            );
        }

        if ($response->failed()) {
            throw new CreatureProviderException(
                "PokéAPI request failed with HTTP {$response->status()} for {$path}."
            );
        }

        /** @var array<string, mixed> $payload */
        $payload = $response->json();

        if (! is_array($payload)) {
            throw new CreatureProviderException(
                "PokéAPI returned a non-JSON payload for {$path}."
            );
        }

        if ($this->cacheTtlSeconds > 0) {
            $this->writeCache($cacheKey, $payload);
        }

        return $payload;
    }

    /**
     * Connection errors, 408, 425, 429 and 5xx are worth retrying; other client errors are final.
     */
    private function shouldRetry(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->response?->status();
        if ($status === null) {
            return false;
        }

        // Retry timeouts/rate limits/server errors only — never permanent 404/410.
        return $status >= 500 || in_array($status, [408, 425, 429], true);
    }

    /**
     * Exponential backoff with bounded jitter: base * 2^(attempt-1) + random(0..jitter),
     * capped at the configured maximum so retries cannot consume the invocation's time budget.
     */
    private function retryDelayMilliseconds(int $attempt): int
    {
        $base = max(0, $this->retrySleepMs);
        $max = max($base, $this->retrySleepMaxMs);
        $exp = $base * (2 ** max(0, $attempt - 1));
        $jitter = $this->retryJitterMs > 0 ? random_int(0, $this->retryJitterMs) : 0;

        return (int) min($max, $exp + $jitter);
    }

    private function cache(): CacheRepository
    {
        return Cache::store($this->cacheStore->value);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCache(string $cacheKey): ?array
    {
        try {
            /** @var array<string, mixed>|null $cached */
            $cached = $this->cache()->get($cacheKey);

            return is_array($cached) ? $cached : null;
        } catch (Throwable $exception) {
            Log::warning('pokeapi.cache_get_failed', [
                'store' => $this->cacheStore->value,
                'key' => $cacheKey,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeCache(string $cacheKey, array $payload): void
    {
        try {
            $this->cache()->put($cacheKey, $payload, $this->cacheTtlSeconds);
        } catch (Throwable $exception) {
            // Never fail imports because a response cache backend is full or unavailable.
            Log::warning('pokeapi.cache_put_failed', [
                'store' => $this->cacheStore->value,
                'key' => $cacheKey,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
