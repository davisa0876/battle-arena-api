<?php

declare(strict_types=1);

/**
 * Exit 0 when stdin/arg looks like Laravel's empty-DB migrate:status error.
 * Usage: php scripts/is-missing-migration-table.php <<< "$output"
 *        php scripts/is-missing-migration-table.php /path/to/output.txt
 */
require dirname(__DIR__).'/vendor/autoload.php';

use App\Support\MigrateStatusOutput;

$haystack = '';
if (($argv[1] ?? null) !== null && is_file($argv[1])) {
    $haystack = (string) file_get_contents($argv[1]);
} else {
    $haystack = (string) stream_get_contents(STDIN);
}

exit(MigrateStatusOutput::isMissingMigrationTable($haystack) ? 0 : 1);
