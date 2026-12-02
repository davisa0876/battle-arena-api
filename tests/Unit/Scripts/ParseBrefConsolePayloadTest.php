<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ParseBrefConsolePayloadTest extends TestCase
{
    #[Test]
    public function test_it_accepts_successful_bref_payloads(): void
    {
        $path = sys_get_temp_dir().'/ba-bref-ok.json';
        file_put_contents($path, json_encode([
            'exitCode' => 0,
            'output' => "Ran migrations.\nBA_STATUS=COMPLETE\n",
        ], JSON_THROW_ON_ERROR));

        [$code, $stdout, $stderr] = $this->runParser($path);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('BA_STATUS=COMPLETE', $stdout);
        $this->assertSame('', trim($stderr));
    }

    #[Test]
    public function test_it_rejects_function_error_payloads_and_nonzero_exit_codes(): void
    {
        $errorPath = sys_get_temp_dir().'/ba-bref-error.json';
        file_put_contents($errorPath, json_encode([
            'errorType' => 'CommandFailed',
            'errorMessage' => 'Migrator exploded',
        ], JSON_THROW_ON_ERROR));

        [$errorCode, , $errorStderr] = $this->runParser($errorPath);
        $this->assertSame(1, $errorCode);
        $this->assertStringContainsString('Migrator exploded', $errorStderr);

        $nonzeroPath = sys_get_temp_dir().'/ba-bref-nonzero.json';
        file_put_contents($nonzeroPath, json_encode([
            'exitCode' => 2,
            'output' => 'nope',
        ], JSON_THROW_ON_ERROR));

        [$nonzeroCode, , $nonzeroStderr] = $this->runParser($nonzeroPath);
        $this->assertSame(1, $nonzeroCode);
        $this->assertStringContainsString('exitCode=2', $nonzeroStderr);
    }

    /**
     * @return array{0:int,1:string,2:string}
     */
    private function runParser(string $path): array
    {
        $script = dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'parse-bref-console-payload.php';
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($path);
        $stdout = [];
        $stderrFile = sys_get_temp_dir().'/ba-bref-stderr.txt';
        @unlink($stderrFile);
        exec($command.' 2>'.escapeshellarg($stderrFile), $stdout, $code);

        return [$code, implode("\n", $stdout), is_file($stderrFile) ? (string) file_get_contents($stderrFile) : ''];
    }
}
