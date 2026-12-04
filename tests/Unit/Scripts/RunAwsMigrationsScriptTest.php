<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real migration shell script under bash with a mock console invoker, so no AWS access is
 * needed. Writes temporary files under the system temp directory.
 */
class RunAwsMigrationsScriptTest extends TestCase
{
    #[Test]
    public function test_migrate_and_init_php_helpers_avoid_composer_autoload(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['is-missing-migration-table.php', 'parse-bref-console-payload.php'] as $relative) {
            $source = (string) file_get_contents($root.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.$relative);
            $this->assertStringNotContainsString(
                'vendor/autoload.php',
                $source,
                "{$relative} must run without Composer vendor/ on migrate/init runners.",
            );
        }
    }

    #[Test]
    public function test_empty_database_continues_without_error_annotations(): void
    {
        [$code, $combined] = $this->runMigrationsWorkflow('empty');

        $this->assertSame(0, $code, $combined);
        $this->assertStringContainsString('empty database; continuing', $combined);
        $this->assertStringContainsString('AWS migrations completed successfully', $combined);
        $this->assertStringNotContainsString('::error::', $combined);
    }

    #[Test]
    public function test_successful_status_then_migrate_completes(): void
    {
        [$code, $combined] = $this->runMigrationsWorkflow('ready');

        $this->assertSame(0, $code, $combined);
        $this->assertStringContainsString('AWS migrations completed successfully', $combined);
        $this->assertStringNotContainsString('empty database; continuing', $combined);
        $this->assertStringNotContainsString('::error::', $combined);
    }

    #[Test]
    public function test_database_connection_errors_fail_with_annotation(): void
    {
        [$code, $combined] = $this->runMigrationsWorkflow('db-error');

        $this->assertNotSame(0, $code, $combined);
        $this->assertStringContainsString('::error::migrate:status failed during before check.', $combined);
        $this->assertStringContainsString('connection refused', $combined);
    }

    /**
     * @return array{0:int,1:string}
     */
    private function runMigrationsWorkflow(string $mode): array
    {
        $bash = $this->resolveBash();
        $root = dirname(__DIR__, 3);
        // System temp, not storage/: the local Lambda container's code tree is read-only.
        $workDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ba-script-tests';
        if (! is_dir($workDir)) {
            mkdir($workDir, 0777, true);
        }

        $token = bin2hex(random_bytes(4));
        $migrationScript = $root.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'run-aws-migrations.sh';
        $mock = $this->writeMockInvoker($workDir, $mode, $token);
        $runner = $workDir.DIRECTORY_SEPARATOR."ba-run-aws-wrapper-{$token}.sh";
        $combinedFile = $workDir.DIRECTORY_SEPARATOR."ba-run-aws-mig-{$token}.txt";

        $mockQ = $this->bashSingleQuote($this->toBashPath($mock));
        $scriptQ = $this->bashSingleQuote($this->toBashPath($migrationScript));
        $outQ = $this->bashSingleQuote($this->toBashPath($combinedFile));

        $wrapper = <<<BASH
#!/usr/bin/env bash
set +e
export FUNCTION_NAME=test-migrate-fn
export INVOKE_BREF_CONSOLE={$mockQ}
bash {$scriptQ} >{$outQ} 2>&1
code=\$?
set -e
exit "\$code"
BASH;
        file_put_contents($runner, str_replace("\r\n", "\n", $wrapper));
        $this->assertFileExists($runner);

        $code = $this->runBashScript($bash, $runner);
        $combined = is_file($combinedFile) ? (string) file_get_contents($combinedFile) : '';

        @unlink($combinedFile);
        @unlink($mock);
        @unlink($runner);

        return [$code, $combined];
    }

    private function runBashScript(string $bash, string $scriptPath): int
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // Prefer argv array so Windows does not re-quote through cmd.exe.
        $proc = proc_open([$bash, $this->toBashPath($scriptPath)], $descriptors, $pipes);
        if (! is_resource($proc)) {
            $this->fail('Unable to start bash for run-aws-migrations.sh');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        if ($code === 127) {
            $this->fail("bash could not execute {$scriptPath}. stdout={$stdout} stderr={$stderr}");
        }

        return $code;
    }

    private function writeMockInvoker(string $workDir, string $mode, string $token): string
    {
        $path = $workDir.DIRECTORY_SEPARATOR."ba-mock-invoke-{$token}.sh";
        $state = $this->toBashPath($workDir.DIRECTORY_SEPARATOR."ba-mock-state-{$token}.txt");

        $script = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
STATE_FILE='__STATE__'
MODE='__MODE__'
: "${CLI:?}"
OUT_FILE="${OUT_FILE:-$(mktemp)}"
n=0
if [ -f "$STATE_FILE" ]; then
  n="$(cat "$STATE_FILE")"
fi
n=$((n + 1))
echo "$n" > "$STATE_FILE"

write_ok() {
  local text="$1"
  printf '%s' "{\"exitCode\":0,\"output\":$(php -r 'echo json_encode($argv[1]);' "$text")}" > "$OUT_FILE"
  printf '%s\n' "$text"
  exit 0
}

write_function_error() {
  local message="$1"
  printf '%s' "{\"errorType\":\"Exception\",\"errorMessage\":$(php -r 'echo json_encode($argv[1]);' "$message")}" > "$OUT_FILE"
  echo "FunctionError present in invoke metadata"
  echo "Lambda FunctionError set — Artisan command failed." >&2
  echo "$message" >&2
  exit 1
}

case "$MODE" in
  empty)
    case "$n" in
      1) write_function_error 'Migration table not found.' ;;
      2)
        if [ "$CLI" != 'migrate --force --no-interaction' ]; then
          echo "unexpected CLI on migrate step: $CLI" >&2
          exit 2
        fi
        write_ok 'Migrated successfully.'
        ;;
      3) write_ok 'All migrations have been run.' ;;
      *) echo "unexpected invoke #$n cli=$CLI" >&2; exit 2 ;;
    esac
    ;;
  ready)
    case "$n" in
      1) write_ok 'All migrations have been run.' ;;
      2)
        if [ "$CLI" != 'migrate --force --no-interaction' ]; then
          echo "unexpected CLI on migrate step: $CLI" >&2
          exit 2
        fi
        write_ok 'Nothing to migrate.'
        ;;
      3) write_ok 'All migrations have been run.' ;;
      *) echo "unexpected invoke #$n cli=$CLI" >&2; exit 2 ;;
    esac
    ;;
  db-error)
    write_function_error 'SQLSTATE[08006] connection refused'
    ;;
  *)
    echo "unknown mock mode: $MODE" >&2
    exit 2
    ;;
esac
BASH;

        $script = str_replace(
            ['__STATE__', '__MODE__'],
            [$state, $mode],
            $script,
        );
        file_put_contents($path, str_replace("\r\n", "\n", $script));

        return $path;
    }

    private function bashSingleQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    private function toBashPath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        if (preg_match('#^([A-Za-z]):/(.*)$#', $normalized, $matches) === 1) {
            return '/'.strtolower($matches[1]).'/'.$matches[2];
        }

        return $normalized;
    }

    private function resolveBash(): string
    {
        // Prefer Git Bash on Windows — a WSL `bash` on PATH cannot see Windows paths.
        $candidates = [
            'C:\\Program Files\\Git\\bin\\bash.exe',
            'C:\\Program Files\\Git\\usr\\bin\\bash.exe',
            'bash',
        ];
        $probe = $this->toBashPath(dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'run-aws-migrations.sh');
        foreach ($candidates as $candidate) {
            // Absolute candidates exist only on Windows; probing them elsewhere raises a spawn warning.
            if (str_contains($candidate, '\\') && ! is_file($candidate)) {
                continue;
            }
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open([$candidate, '-lc', 'test -f '.$this->bashSingleQuote($probe).' && echo ok'], $descriptors, $pipes);
            if (! is_resource($proc)) {
                continue;
            }
            fclose($pipes[0]);
            $out = trim((string) stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code === 0 && $out === 'ok') {
                return $candidate;
            }
        }

        $this->markTestSkipped('bash with Windows/repo path visibility is required to exercise scripts/run-aws-migrations.sh');
    }
}
