<?php

declare(strict_types=1);

namespace App\Infrastructure\External\PokeApi\Enums;

/**
 * Laravel cache store used for PokéAPI HTTP response bodies.
 * Default Array keeps bulky JSON off Redis/Upstash during bulk imports.
 */
enum PokeApiCacheStore: string
{
    case Array = 'array';
    case Redis = 'redis';
    case File = 'file';

    /**
     * Unknown or empty values fall back to Array, the choice that cannot fill a shared store.
     */
    public static function fromConfig(?string $value): self
    {
        $normalized = strtolower(trim((string) $value));

        return self::tryFrom($normalized) ?? self::Array;
    }

    public function isProcessLocal(): bool
    {
        return $this === self::Array;
    }
}
