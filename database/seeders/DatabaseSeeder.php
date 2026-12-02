<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Local/testing fixtures only. Production reference data is loaded via
     * catalog:import-national-batch and combat:import-learnsets-batch.
     */
    public function run(): void
    {
        // Prefer isProduction(): phpunit forces APP_ENV=testing via env, while
        // detectEnvironment()/isProduction() reflect the active application env.
        if (app()->isProduction()) {
            throw new RuntimeException(
                'DatabaseSeeder is forbidden in production. Use catalog/combat import Artisan commands instead.',
            );
        }

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);
    }
}
