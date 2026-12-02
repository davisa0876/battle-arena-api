<?php

namespace Tests\Feature\Database;

use App\Support\MigrateStatusOutput;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Uses a fresh sqlite :memory: connection per test (no RefreshDatabase).
 * RefreshDatabase wraps work in a transaction, which breaks empty-schema
 * simulation via dropAllTables (VACUUM) and migrate --force re-runs.
 */
class MigrateStatusEmptyDatabaseTest extends TestCase
{
    public function test_migrate_status_fails_with_missing_table_message_on_empty_repository(): void
    {
        $this->assertFalse(Schema::hasTable('migrations'));

        $exit = Artisan::call('migrate:status', ['--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertTrue(
            MigrateStatusOutput::isMissingMigrationTable($output),
            "Expected missing-table classification for: {$output}",
        );
    }

    public function test_migrate_status_succeeds_after_migrations_ran(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]));
        $this->assertTrue(Schema::hasTable('migrations'));

        $exit = Artisan::call('migrate:status', ['--no-interaction' => true]);

        $this->assertSame(0, $exit);
        $this->assertFalse(MigrateStatusOutput::isMissingMigrationTable(Artisan::output()));
    }

    public function test_migrate_force_creates_repository_after_missing_table_status(): void
    {
        $this->assertFalse(Schema::hasTable('migrations'));

        $statusBefore = Artisan::call('migrate:status', ['--no-interaction' => true]);
        $this->assertSame(1, $statusBefore);
        $this->assertTrue(MigrateStatusOutput::isMissingMigrationTable(Artisan::output()));

        $migrate = Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
        $this->assertSame(0, $migrate);
        $this->assertTrue(Schema::hasTable('migrations'));

        $statusAfter = Artisan::call('migrate:status', ['--no-interaction' => true]);
        $this->assertSame(0, $statusAfter);
    }
}
