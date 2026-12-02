<?php

declare(strict_types=1);

/**
 * Parse a Bref console Lambda response payload file.
 * Exit 0 only when exitCode === 0 and no error fields are present.
 * Prints Artisan output to stdout.
 *
 * Usage: php scripts/parse-bref-console-payload.php /path/to/payload.json
 */
$path = $argv[1] ?? '';
if ($path === '' || ! is_file($path)) {
    fwrite(STDERR, "Payload file required.\n");
    exit(1);
}

$raw = file_get_contents($path);
$data = json_decode((string) $raw, true);
if (! is_array($data)) {
    fwrite(STDERR, "Bref payload is not JSON.\n");
    exit(1);
}

if (array_key_exists('errorType', $data) || array_key_exists('errorMessage', $data)) {
    fwrite(STDERR, (string) ($data['errorMessage'] ?? 'Lambda error payload')."\n");
    exit(1);
}

$exit = $data['exitCode'] ?? null;
$output = (string) ($data['output'] ?? '');
echo $output;
if ($output !== '' && ! str_ends_with($output, "\n")) {
    echo "\n";
}

if ($exit === null) {
    fwrite(STDERR, "Bref payload missing exitCode.\n");
    exit(1);
}

if ((int) $exit !== 0) {
    fwrite(STDERR, "Artisan exitCode={$exit}\n");
    exit(1);
}

exit(0);
