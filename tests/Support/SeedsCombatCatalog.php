<?php

namespace Tests\Support;

use App\Application\Battles\SeedCombatDataService;
use App\Domain\Creatures\Models\Creature;
use App\Domain\Creatures\Models\CreatureType;

/**
 * Three starter creatures with fixed stats plus the fixture moves, learnsets and type chart.
 */
trait SeedsCombatCatalog
{
    protected function seedCombatCatalog(): void
    {
        foreach ([
            ['slug' => 'charmander', 'type' => 'fire', 'external_id' => 4],
            ['slug' => 'squirtle', 'type' => 'water', 'external_id' => 7],
            ['slug' => 'bulbasaur', 'type' => 'grass', 'external_id' => 1],
        ] as $row) {
            $type = CreatureType::query()->firstOrCreate(['slug' => $row['type']], ['name' => ucfirst($row['type'])]);
            $creature = Creature::factory()->create([
                'slug' => $row['slug'],
                'name' => ucfirst($row['slug']),
                'external_id' => $row['external_id'],
                'species_external_id' => $row['external_id'],
                'base_hp' => 45,
                'base_attack' => 52,
                'base_defense' => 43,
                'base_special_attack' => 60,
                'base_special_defense' => 50,
                'base_speed' => 65,
            ]);
            $creature->types()->sync([$type->id => ['slot' => 1]]);
        }

        app(SeedCombatDataService::class)->seed();
    }
}
