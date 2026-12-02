<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class InvokeBrefConsoleScriptTest extends TestCase
{
    #[Test]
    public function test_it_waits_longer_than_console_lambda_timeout_and_disables_cli_retries(): void
    {
        $root = getenv('BA_REPO_ROOT') ?: dirname(__DIR__, 3);
        $script = file_get_contents($root.'/scripts/invoke-bref-console.sh');
        $this->assertIsString($script);

        $this->assertStringContainsString('--cli-read-timeout 360', $script);
        $this->assertStringContainsString('--cli-connect-timeout 15', $script);
        $this->assertStringContainsString('AWS_MAX_ATTEMPTS=1', $script);
        $this->assertStringContainsString('aws lambda invoke', $script);
        $this->assertStringContainsString('parse-bref-console-payload.php', $script);
        $this->assertStringContainsString('FunctionError', $script);
        // Must remain a single synchronous invoke (no async / Event / qualifier retries).
        $this->assertStringNotContainsString('--invocation-type Event', $script);
        $this->assertStringNotContainsString('--invocation-type DryRun', $script);
    }
}
