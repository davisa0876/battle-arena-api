<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Classifies `php artisan migrate:status` output for AWS migrate workflows.
 */
final class MigrateStatusOutput
{
    public static function isMissingMigrationTable(string $haystack): bool
    {
        return preg_match('/migration table not found\.?/i', $haystack) === 1;
    }
}
