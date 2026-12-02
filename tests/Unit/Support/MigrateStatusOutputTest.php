<?php

namespace Tests\Unit\Support;

use App\Support\MigrateStatusOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MigrateStatusOutputTest extends TestCase
{
    #[Test]
    #[DataProvider('missingTableProvider')]
    public function test_it_detects_missing_migration_table_messages(string $output): void
    {
        $this->assertTrue(MigrateStatusOutput::isMissingMigrationTable($output));
    }

    #[Test]
    #[DataProvider('otherFailureProvider')]
    public function test_it_does_not_treat_other_errors_as_missing_table(string $output): void
    {
        $this->assertFalse(MigrateStatusOutput::isMissingMigrationTable($output));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function missingTableProvider(): array
    {
        return [
            'laravel status' => ["\n  Migration table not found.\n"],
            'bref wrapped' => ["Command failed: Migration table not found."],
            'case insensitive' => ['ERROR: migration table not found'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function otherFailureProvider(): array
    {
        return [
            'connection' => ['SQLSTATE[08006] connection refused'],
            'permission' => ['permission denied for schema public'],
            'ran table' => ["Migration name\n2026_01_01_000000_create_users .... Ran"],
            'empty' => [''],
        ];
    }
}
