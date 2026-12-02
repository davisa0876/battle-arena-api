<?php

namespace Tests\Unit\Domain\Catalog;

use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use App\Infrastructure\External\PokeApi\Enums\PokeApiCacheStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CatalogEnumsTest extends TestCase
{
    #[Test]
    public function test_catalog_and_workflow_enums_expose_stable_values(): void
    {
        $this->assertSame('creatures.national', CatalogImportCheckpointKey::CreaturesNational->value);
        $this->assertSame('combat.learnsets', CatalogImportCheckpointKey::CombatLearnsets->value);
        $this->assertSame('in_progress', CatalogImportStatus::InProgress->value);
        $this->assertSame('BA_STATUS=CONTINUE', BatchWorkflowStatus::Continue->toBaStatusLine());
        $this->assertSame('BA_STATUS=FAILED', BatchWorkflowStatus::Failed->toBaStatusLine());
    }

    #[Test]
    public function test_pokeapi_cache_store_defaults_unknown_values_to_array(): void
    {
        $this->assertSame(PokeApiCacheStore::Array, PokeApiCacheStore::fromConfig(null));
        $this->assertSame(PokeApiCacheStore::Array, PokeApiCacheStore::fromConfig('nope'));
        $this->assertSame(PokeApiCacheStore::Redis, PokeApiCacheStore::fromConfig('redis'));
        $this->assertTrue(PokeApiCacheStore::Array->isProcessLocal());
        $this->assertFalse(PokeApiCacheStore::Redis->isProcessLocal());
    }
}
