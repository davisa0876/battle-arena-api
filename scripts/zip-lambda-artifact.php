<?php

declare(strict_types=1);

/**
 * Zip the current working directory into argv[1] (used when `zip` is unavailable).
 */

$out = $argv[1] ?? '';
if ($out === '') {
    fwrite(STDERR, "usage: php zip-lambda-artifact.php <out.zip>\n");
    exit(2);
}

$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "cannot create zip: {$out}\n");
    exit(1);
}

$root = getcwd() ?: '.';
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (! $file->isFile()) {
        continue;
    }
    $path = $file->getPathname();
    $zip->addFile($path, substr($path, strlen($root) + 1));
}

$zip->close();
fwrite(STDOUT, $out.PHP_EOL);
