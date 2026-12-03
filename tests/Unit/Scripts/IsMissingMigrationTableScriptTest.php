<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class IsMissingMigrationTableScriptTest extends TestCase
{
    #[Test]
    public function test_script_does_not_require_composer_autoload(): void
    {
        $script = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'is-missing-migration-table.php';
        $source = (string) file_get_contents($script);

        $this->assertStringNotContainsString('vendor/autoload.php', $source);
        $this->assertStringContainsString("require_once dirname(__DIR__).'/app/Support/MigrateStatusOutput.php'", $source);
    }

    #[Test]
    public function test_script_classifies_without_vendor_directory(): void
    {
        $root = dirname(__DIR__, 3);
        $sandbox = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ba-no-vendor-'.bin2hex(random_bytes(4));
        $scriptsDir = $sandbox.DIRECTORY_SEPARATOR.'scripts';
        $supportDir = $sandbox.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Support';
        mkdir($scriptsDir, 0777, true);
        mkdir($supportDir, 0777, true);

        try {
            copy(
                $root.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'MigrateStatusOutput.php',
                $supportDir.DIRECTORY_SEPARATOR.'MigrateStatusOutput.php',
            );
            copy(
                $root.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'is-missing-migration-table.php',
                $scriptsDir.DIRECTORY_SEPARATOR.'is-missing-migration-table.php',
            );

            $this->assertDirectoryDoesNotExist($sandbox.DIRECTORY_SEPARATOR.'vendor');

            $missingPath = $sandbox.DIRECTORY_SEPARATOR.'missing.txt';
            file_put_contents($missingPath, "Migration table not found.\n");
            [$missingCode, , $missingErr] = $this->runClassifier(
                $scriptsDir.DIRECTORY_SEPARATOR.'is-missing-migration-table.php',
                $missingPath,
            );
            $this->assertSame(0, $missingCode, $missingErr);

            $otherPath = $sandbox.DIRECTORY_SEPARATOR.'other.txt';
            file_put_contents($otherPath, "SQLSTATE[08006] connection refused\n");
            [$otherCode] = $this->runClassifier(
                $scriptsDir.DIRECTORY_SEPARATOR.'is-missing-migration-table.php',
                $otherPath,
            );
            $this->assertSame(1, $otherCode);
        } finally {
            $this->deleteTree($sandbox);
        }
    }

    /**
     * @return array{0:int,1:string,2:string}
     */
    private function runClassifier(string $script, string $inputPath): array
    {
        $stderrFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ba-missing-mig-stderr-'.bin2hex(random_bytes(4)).'.txt';
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($inputPath);
        $stdout = [];
        exec($command.' 2>'.escapeshellarg($stderrFile), $stdout, $code);

        $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
        if (is_file($stderrFile)) {
            unlink($stderrFile);
        }

        return [$code, implode("\n", $stdout), $stderr];
    }

    private function deleteTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path.DIRECTORY_SEPARATOR.$item;
            if (is_dir($full)) {
                $this->deleteTree($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($path);
    }
}
