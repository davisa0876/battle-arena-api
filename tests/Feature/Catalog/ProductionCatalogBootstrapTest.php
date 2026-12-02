<?php

namespace Tests\Feature\Catalog;

use App\Application\Catalog\Enums\BatchWorkflowStatus;
use App\Application\Catalog\ProductionCatalogBootstrapService;
use App\Domain\Battle\Models\CreatureLearnableMove;
use App\Domain\Battle\Models\Move;
use App\Domain\Battle\Models\TypeEffectiveness;
use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use App\Domain\Catalog\Models\CatalogImportCheckpoint;
use App\Domain\Creatures\Models\Creature;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Batched production catalog import and its guards, with PokeAPI faked over HTTP.
 */
class ProductionCatalogBootstrapTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_is_forbidden_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertTrue($this->app->isProduction());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DatabaseSeeder is forbidden in production');

        // Call run() directly: $this->seed()/artisan may swallow or remap exceptions.
        (new DatabaseSeeder)->setContainer($this->app)->run();
    }

    public function test_national_batch_imports_only_missing_species_and_reports_progress(): void
    {
        \Illuminate\Support\Facades\Cache::flush();

        $speciesIndex = [
            'count' => 3,
            'next' => null,
            'results' => [
                ['name' => 'bulbasaur', 'url' => 'https://pokeapi.co/api/v2/pokemon-species/1/'],
                ['name' => 'ivysaur', 'url' => 'https://pokeapi.co/api/v2/pokemon-species/2/'],
                ['name' => 'venusaur', 'url' => 'https://pokeapi.co/api/v2/pokemon-species/3/'],
            ],
        ];

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($speciesIndex) {
            $url = $request->url();
            if (preg_match('#/pokemon-species/(\d+)/?#', $url, $matches) === 1) {
                $id = (int) $matches[1];
                $from = match ($id) {
                    1 => null,
                    2 => 1,
                    3 => 2,
                    default => null,
                };

                return Http::response($this->speciesFixture($id, $from), 200);
            }
            if (str_contains($url, '/pokemon-species?')) {
                return Http::response($speciesIndex, 200);
            }
            if (preg_match('#/pokemon/(\d+)/?#', $url, $matches) === 1) {
                $id = (int) $matches[1];
                $name = match ($id) {
                    1 => 'bulbasaur',
                    2 => 'ivysaur',
                    3 => 'venusaur',
                    default => "pokemon-{$id}",
                };

                return Http::response($this->pokemonFixture($id, $name), 200);
            }

            return Http::response(['message' => 'unfaked '.$url], 500);
        });

        Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 1,
            'species_external_id' => 1,
            'slug' => 'bulbasaur',
            'is_default_form' => true,
        ]);

        $first = $this->app->make(ProductionCatalogBootstrapService::class)->importCreatureBatch(1, false);
        $this->assertSame(BatchWorkflowStatus::Continue->value, $first['status']);
        $this->assertSame(1, $first['batch_size']);
        $this->assertSame(2, $first['present']);

        $checkpoint = CatalogImportCheckpoint::query()->find(CatalogImportCheckpointKey::CreaturesNational->value);
        $this->assertNotNull($checkpoint);
        $this->assertSame(CatalogImportStatus::InProgress, $checkpoint->status);

        $second = $this->app->make(ProductionCatalogBootstrapService::class)->importCreatureBatch(5, true);
        $this->assertSame(BatchWorkflowStatus::Complete->value, $second['status']);
        $this->assertSame(0, $second['missing']);
        $this->assertDatabaseCount('creatures', 3);

        $ivysaur = Creature::query()->where('slug', 'ivysaur')->firstOrFail();
        $this->assertNotNull($ivysaur->evolves_from_id);
    }

    public function test_permanently_missing_species_are_recorded_once_and_do_not_stall_the_import(): void
    {
        $this->fakeSpeciesDex(fn (int $id): int => $id === 1 ? 404 : 500);
        $bootstrap = app(ProductionCatalogBootstrapService::class);

        $first = $bootstrap->importCreatureBatch(batchSize: 1, resolveEvolutionsWhenComplete: false);

        $this->assertSame(BatchWorkflowStatus::Continue->value, $first['status']);
        $this->assertSame(1, $first['skipped_species']);
        $this->assertSame(1, $first['missing']);
        $checkpoint = CatalogImportCheckpoint::query()->find(CatalogImportCheckpointKey::CreaturesNational->value);
        $this->assertSame([1], $checkpoint->meta['skipped_species_ids']);

        // The next batch moves on to species 2, whose failure is transient: it fails and stays retryable.
        $this->artisan('catalog:import-national-batch', ['--batch' => 1])->assertFailed();

        $checkpoint->refresh();
        $this->assertSame(CatalogImportStatus::Failed, $checkpoint->status);
        $this->assertSame([1], $checkpoint->meta['skipped_species_ids']);
    }

    public function test_the_import_completes_when_only_permanently_missing_species_remain(): void
    {
        $this->fakeSpeciesDex(fn (int $id): int => 404);
        $bootstrap = app(ProductionCatalogBootstrapService::class);

        $result = $bootstrap->importCreatureBatch(batchSize: 40, resolveEvolutionsWhenComplete: false);

        $this->assertSame(BatchWorkflowStatus::Complete->value, $result['status']);
        $this->assertSame(2, $result['skipped_species']);
        $again = $bootstrap->importCreatureBatch(batchSize: 40, resolveEvolutionsWhenComplete: false);
        $this->assertSame(BatchWorkflowStatus::Complete->value, $again['status']);
        $this->assertSame(2, $again['skipped_species']);
        $this->assertSame(2, $bootstrap->validate(requireCompleteCatalog: true)['metrics']['species_permanently_skipped']);
    }

    public function test_rate_limits_are_not_treated_as_permanent(): void
    {
        $this->fakeSpeciesDex(fn (int $id): int => 429);

        $this->artisan('catalog:import-national-batch', ['--batch' => 40])->assertFailed();

        $checkpoint = CatalogImportCheckpoint::query()->find(CatalogImportCheckpointKey::CreaturesNational->value);
        $this->assertSame([], $checkpoint->meta['skipped_species_ids'] ?? []);
    }

    /**
     * Two-species national dex whose species requests answer with the given HTTP status.
     *
     * @param  \Closure(int): int  $status
     */
    private function fakeSpeciesDex(\Closure $status): void
    {
        config([
            'creatures.providers.pokeapi.cache_ttl_seconds' => 0,
            'creatures.providers.pokeapi.retry_times' => 1,
            'creatures.providers.pokeapi.retry_sleep_ms' => 0,
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($status) {
            if (preg_match('#/pokemon-species/(\d+)/?$#', $request->url(), $matches) === 1) {
                return Http::response([], $status((int) $matches[1]));
            }

            return Http::response(['count' => 2, 'next' => null, 'results' => [
                ['name' => 'one', 'url' => 'https://pokeapi.co/api/v2/pokemon-species/1/'],
                ['name' => 'two', 'url' => 'https://pokeapi.co/api/v2/pokemon-species/2/'],
            ]], 200);
        });
    }

    public function test_validate_production_detects_empty_catalog(): void
    {
        $result = $this->app->make(ProductionCatalogBootstrapService::class)->validate(false);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['failures']);
    }

    public function test_combat_batch_does_not_permanently_skip_on_transient_failures(): void
    {
        config([
            'creatures.providers.pokeapi.base_url' => 'http://pokeapi.test',
            'creatures.providers.pokeapi.request_delay_ms' => 0,
            'creatures.providers.pokeapi.cache_ttl_seconds' => 60,
            'creatures.providers.pokeapi.cache_store' => 'array',
            'game.pve.version_group' => 'scarlet-violet',
        ]);
        $this->app->forgetInstance(\App\Infrastructure\External\PokeApi\PokeApiClient::class);

        $creature = Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 25,
            'species_external_id' => 25,
            'slug' => 'pikachu',
            'is_default_form' => true,
        ]);

        Http::fake([
            'pokeapi.test/pokemon/25' => Http::response('ERR DB capacity quota exceeded', 500),
        ]);

        $result = $this->app->make(ProductionCatalogBootstrapService::class)->importCombatBatch(5);
        $this->assertSame(BatchWorkflowStatus::Continue->value, $result['status']);

        $checkpoint = CatalogImportCheckpoint::query()->find(CatalogImportCheckpointKey::CombatLearnsets->value);
        $this->assertNotNull($checkpoint);
        $this->assertSame(CatalogImportStatus::InProgress, $checkpoint->status);
        $this->assertSame([], $checkpoint->meta['skipped_creature_ids'] ?? []);
        $this->assertSame([(int) $creature->id], $checkpoint->meta['transient_fail_creature_ids'] ?? []);
    }

    public function test_validate_production_command_passes_with_minimal_reference_data(): void
    {
        Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 25,
            'species_external_id' => 25,
            'slug' => 'pikachu',
            'is_default_form' => true,
            'evolves_from_species_external_id' => null,
            'evolves_from_id' => null,
        ]);
        Move::query()->create([
            'slug' => 'tackle',
            'provider' => 'pokeapi',
            'name' => 'Tackle',
            'pp' => 35,
            'damage_class' => 'physical',
            'type_slug' => 'normal',
            'priority' => 0,
            'version_group' => 'scarlet-violet',
            'is_mvp_supported' => true,
        ]);
        TypeEffectiveness::query()->create([
            'ruleset' => 'pve-0.1',
            'attacking_type_slug' => 'normal',
            'defending_type_slug' => 'rock',
            'multiplier' => 0.5,
        ]);
        CreatureLearnableMove::query()->create([
            'creature_id' => Creature::query()->firstOrFail()->id,
            'move_id' => Move::query()->firstOrFail()->id,
            'learn_method' => 'level-up',
            'learn_level' => 1,
            'version_group' => 'scarlet-violet',
        ]);

        $exit = Artisan::call('catalog:validate-production');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('BA_STATUS=COMPLETE', Artisan::output());
    }

    /**
     * @return array<string, mixed>
     */
    private function speciesFixture(int $id, ?int $evolvesFrom): array
    {
        return [
            'id' => $id,
            'name' => "species-{$id}",
            'evolves_from_species' => $evolvesFrom === null ? null : [
                'name' => "species-{$evolvesFrom}",
                'url' => "https://pokeapi.co/api/v2/pokemon-species/{$evolvesFrom}/",
            ],
            'varieties' => [[
                'is_default' => true,
                'pokemon' => [
                    'name' => "pokemon-{$id}",
                    'url' => "https://pokeapi.co/api/v2/pokemon/{$id}/",
                ],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pokemonFixture(int $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'height' => 7,
            'weight' => 69,
            'stats' => [
                ['base_stat' => 45, 'stat' => ['name' => 'hp']],
                ['base_stat' => 49, 'stat' => ['name' => 'attack']],
                ['base_stat' => 49, 'stat' => ['name' => 'defense']],
                ['base_stat' => 65, 'stat' => ['name' => 'special-attack']],
                ['base_stat' => 65, 'stat' => ['name' => 'special-defense']],
                ['base_stat' => 45, 'stat' => ['name' => 'speed']],
            ],
            'types' => [
                ['slot' => 1, 'type' => ['name' => 'grass']],
            ],
            'sprites' => [
                'other' => [
                    'official-artwork' => [
                        'front_default' => "https://raw.githubusercontent.com/PokeAPI/sprites/master/sprites/pokemon/other/official-artwork/{$id}.png",
                    ],
                ],
            ],
            'cries' => ['latest' => null, 'legacy' => null],
        ];
    }
}
