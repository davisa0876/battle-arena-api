<?php

namespace Tests\Feature\Application\Battles;

use App\Application\Battles\CombatMovesImportService;
use App\Domain\Battle\Models\CreatureLearnableMove;
use App\Domain\Battle\Models\Move;
use App\Domain\Battle\Models\TypeEffectiveness;
use App\Domain\Creatures\Models\Creature;
use App\Infrastructure\External\PokeApi\PokeApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CombatMovesImportServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_fixture_import_seeds_moves_and_type_chart(): void
    {
        $result = app(CombatMovesImportService::class)->importFromFixtures();

        $this->assertSame('fixtures', $result['source']);
        $this->assertGreaterThan(0, $result['moves']);
        $this->assertGreaterThan(0, $result['type_rows']);
        $this->assertTrue(Move::query()->where('slug', 'tackle')->exists());
        $this->assertGreaterThan(0, TypeEffectiveness::query()->count());
    }

    #[Test]
    public function test_pokeapi_import_upserts_eligible_moves_and_learnset_for_version_group(): void
    {
        config([
            'creatures.providers.pokeapi.base_url' => 'http://pokeapi.test',
            'creatures.providers.pokeapi.request_delay_ms' => 0,
            'creatures.providers.pokeapi.cache_ttl_seconds' => 0,
            'game.pve.version_group' => 'scarlet-violet',
        ]);
        $this->app->forgetInstance(PokeApiClient::class);
        $this->app->forgetInstance(CombatMovesImportService::class);

        $creature = Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 359,
            'slug' => 'absol',
            'name' => 'Absol',
        ]);

        // Stale learnable from an older fixture policy — must be removed.
        $stale = Move::query()->create([
            'provider' => 'pokeapi',
            'external_id' => 9999,
            'slug' => 'stale-move',
            'name' => 'Stale',
            'power' => 40,
            'accuracy' => 100,
            'pp' => 20,
            'damage_class' => 'physical',
            'type_slug' => 'normal',
            'priority' => 0,
            'version_group' => 'scarlet-violet',
            'is_mvp_supported' => true,
        ]);
        CreatureLearnableMove::query()->create([
            'creature_id' => $creature->id,
            'move_id' => $stale->id,
            'version_group' => 'scarlet-violet',
            'learn_level' => 1,
            'learn_method' => 'level-up',
        ]);

        Http::fake([
            'pokeapi.test/pokemon/359' => Http::response([
                'id' => 359,
                'name' => 'absol',
                'moves' => [
                    [
                        'move' => ['name' => 'crunch', 'url' => 'https://pokeapi.co/api/v2/move/242/'],
                        'version_group_details' => [[
                            'level_learned_at' => 1,
                            'move_learn_method' => ['name' => 'level-up'],
                            'version_group' => ['name' => 'scarlet-violet'],
                        ]],
                    ],
                    [
                        'move' => ['name' => 'swords-dance', 'url' => 'https://pokeapi.co/api/v2/move/14/'],
                        'version_group_details' => [[
                            'level_learned_at' => 25,
                            'move_learn_method' => ['name' => 'level-up'],
                            'version_group' => ['name' => 'scarlet-violet'],
                        ]],
                    ],
                    [
                        'move' => ['name' => 'night-slash', 'url' => 'https://pokeapi.co/api/v2/move/400/'],
                        'version_group_details' => [[
                            'level_learned_at' => 0,
                            'move_learn_method' => ['name' => 'machine'],
                            'version_group' => ['name' => 'scarlet-violet'],
                        ]],
                    ],
                    [
                        'move' => ['name' => 'bite', 'url' => 'https://pokeapi.co/api/v2/move/44/'],
                        'version_group_details' => [[
                            'level_learned_at' => 10,
                            'move_learn_method' => ['name' => 'level-up'],
                            'version_group' => ['name' => 'diamond-pearl'],
                        ]],
                    ],
                ],
            ], 200),
            'pokeapi.test/move/242' => Http::response($this->movePayload(242, 'crunch', 'physical', 'dark', 80, 100, 15), 200),
            'pokeapi.test/move/14' => Http::response($this->movePayload(14, 'swords-dance', 'status', 'normal', null, null, 20), 200),
            'pokeapi.test/move/400' => Http::response($this->movePayload(400, 'night-slash', 'physical', 'dark', 70, 100, 15), 200),
        ]);

        $result = app(CombatMovesImportService::class)->importFromPokeApi();

        $this->assertSame('pokeapi', $result['source']);
        $this->assertSame(1, $result['creatures']);
        $this->assertSame(0, $result['skipped_creatures']);
        $this->assertSame([], $result['permanent_skip_creature_ids']);
        $this->assertSame([], $result['transient_fail_creature_ids']);
        // level-up only: machine move night-slash is ignored; status swords-dance still fetched then skipped.
        $this->assertSame(1, $result['moves_upserted']);
        $this->assertSame(1, $result['learnable_links']);
        $this->assertGreaterThan(0, $result['type_rows']);

        $this->assertTrue(Move::query()->where('slug', 'crunch')->where('is_mvp_supported', true)->exists());
        $this->assertFalse(Move::query()->where('slug', 'night-slash')->exists());
        $this->assertFalse(Move::query()->where('slug', 'swords-dance')->exists());
        $this->assertFalse(Move::query()->where('slug', 'bite')->exists());

        $linkedSlugs = CreatureLearnableMove::query()
            ->where('creature_id', $creature->id)
            ->where('version_group', 'scarlet-violet')
            ->with('move')
            ->get()
            ->pluck('move.slug')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['crunch'], $linkedSlugs);
        $this->assertFalse(
            CreatureLearnableMove::query()
                ->where('creature_id', $creature->id)
                ->where('move_id', $stale->id)
                ->exists()
        );

        Http::assertSentCount(3); // 1 pokemon + crunch + swords-dance (status fetched then skipped)
    }

    #[Test]
    public function test_import_moves_command_fixture_flag(): void
    {
        $this->artisan('combat:import-moves', ['--fixture' => true])
            ->assertSuccessful();

        $this->assertTrue(Move::query()->where('slug', 'tackle')->exists());
    }

    #[Test]
    public function test_transient_provider_failures_are_not_permanent_skips(): void
    {
        config([
            'creatures.providers.pokeapi.base_url' => 'http://pokeapi.test',
            'creatures.providers.pokeapi.request_delay_ms' => 0,
            'creatures.providers.pokeapi.cache_ttl_seconds' => 0,
            'creatures.providers.pokeapi.retry_times' => 1,
            'game.pve.version_group' => 'scarlet-violet',
        ]);
        $this->app->forgetInstance(PokeApiClient::class);
        $this->app->forgetInstance(CombatMovesImportService::class);

        $creature = Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 25,
            'slug' => 'pikachu',
        ]);

        Http::fake([
            'pokeapi.test/pokemon/25' => Http::response('capacity quota exceeded', 500),
        ]);

        $result = app(CombatMovesImportService::class)->importFromPokeApi(slugs: ['pikachu']);

        $this->assertSame(1, $result['skipped_creatures']);
        $this->assertSame([], $result['permanent_skip_creature_ids']);
        $this->assertSame([(int) $creature->id], $result['transient_fail_creature_ids']);
    }

    #[Test]
    public function test_reuses_persisted_moves_without_redownloading_payloads(): void
    {
        config([
            'creatures.providers.pokeapi.base_url' => 'http://pokeapi.test',
            'creatures.providers.pokeapi.request_delay_ms' => 0,
            'creatures.providers.pokeapi.cache_ttl_seconds' => 0,
            'game.pve.version_group' => 'scarlet-violet',
        ]);
        $this->app->forgetInstance(PokeApiClient::class);
        $this->app->forgetInstance(CombatMovesImportService::class);

        $creature = Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 4,
            'slug' => 'charmander',
        ]);

        Move::query()->create([
            'provider' => 'pokeapi',
            'external_id' => 52,
            'slug' => 'ember',
            'name' => 'Ember',
            'power' => 40,
            'accuracy' => 100,
            'pp' => 25,
            'damage_class' => 'special',
            'type_slug' => 'fire',
            'priority' => 0,
            'version_group' => 'scarlet-violet',
            'is_mvp_supported' => true,
        ]);

        Http::fake([
            'pokeapi.test/pokemon/4' => Http::response([
                'id' => 4,
                'name' => 'charmander',
                'moves' => [[
                    'move' => ['name' => 'ember', 'url' => 'https://pokeapi.co/api/v2/move/52/'],
                    'version_group_details' => [[
                        'level_learned_at' => 1,
                        'move_learn_method' => ['name' => 'level-up'],
                        'version_group' => ['name' => 'scarlet-violet'],
                    ]],
                ]],
            ], 200),
            'pokeapi.test/move/*' => Http::response('should not be called', 500),
        ]);

        $result = app(CombatMovesImportService::class)->importFromPokeApi(slugs: ['charmander']);

        $this->assertSame(0, $result['moves_upserted']);
        $this->assertSame(1, $result['learnable_links']);
        $this->assertSame([], $result['transient_fail_creature_ids']);
        Http::assertSentCount(1); // pokemon only — move/52 served from PostgreSQL
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/move/'));
    }

    #[Test]
    public function test_mid_import_timeout_does_not_leave_partial_learnset(): void
    {
        config([
            'creatures.providers.pokeapi.base_url' => 'http://pokeapi.test',
            'creatures.providers.pokeapi.request_delay_ms' => 0,
            'creatures.providers.pokeapi.cache_ttl_seconds' => 0,
            'creatures.providers.pokeapi.retry_times' => 1,
            'game.pve.version_group' => 'scarlet-violet',
        ]);
        $this->app->forgetInstance(PokeApiClient::class);
        $this->app->forgetInstance(CombatMovesImportService::class);

        $creature = Creature::factory()->create([
            'provider' => 'pokeapi',
            'external_id' => 4,
            'slug' => 'charmander',
        ]);

        Http::fake([
            'pokeapi.test/pokemon/4' => Http::response([
                'id' => 4,
                'name' => 'charmander',
                'moves' => [
                    [
                        'move' => ['name' => 'scratch', 'url' => 'https://pokeapi.co/api/v2/move/10/'],
                        'version_group_details' => [[
                            'level_learned_at' => 1,
                            'move_learn_method' => ['name' => 'level-up'],
                            'version_group' => ['name' => 'scarlet-violet'],
                        ]],
                    ],
                    [
                        'move' => ['name' => 'fire-spin', 'url' => 'https://pokeapi.co/api/v2/move/126/'],
                        'version_group_details' => [[
                            'level_learned_at' => 20,
                            'move_learn_method' => ['name' => 'level-up'],
                            'version_group' => ['name' => 'scarlet-violet'],
                        ]],
                    ],
                ],
            ], 200),
            'pokeapi.test/move/10' => Http::response($this->movePayload(10, 'scratch', 'physical', 'normal', 40, 100, 35), 200),
            'pokeapi.test/move/126' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out after 8000 milliseconds');
            },
        ]);

        $result = app(CombatMovesImportService::class)->importFromPokeApi(slugs: ['charmander']);

        $this->assertSame([(int) $creature->id], $result['transient_fail_creature_ids']);
        $this->assertSame([], $result['permanent_skip_creature_ids']);
        $this->assertSame(0, CreatureLearnableMove::query()->where('creature_id', $creature->id)->count());
        // Scratch may be upserted as a reusable Move row, but the learnset must not be committed.
        $this->assertTrue(Move::query()->where('slug', 'scratch')->exists());
        $this->assertFalse(Move::query()->where('slug', 'fire-spin')->exists());
    }

    /**
     * @return array<string, mixed>
     */
    private function movePayload(
        int $id,
        string $slug,
        string $damageClass,
        string $type,
        ?int $power,
        ?int $accuracy,
        int $pp,
    ): array {
        return [
            'id' => $id,
            'name' => $slug,
            'power' => $power,
            'accuracy' => $accuracy,
            'pp' => $pp,
            'priority' => 0,
            'damage_class' => ['name' => $damageClass],
            'type' => ['name' => $type],
            'names' => [
                ['name' => ucwords(str_replace('-', ' ', $slug)), 'language' => ['name' => 'en']],
            ],
        ];
    }
}
