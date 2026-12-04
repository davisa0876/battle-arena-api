<?php

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The optional administration switches accepted by the deploy parameter validator. */
class ValidateSamAdminParametersTest extends TestCase
{
    private const BASE = 'AppKeyParameterName=/a DatabaseAppUrlParameterName=/b DatabaseMigratorUrlParameterName=/c '
        .'RedisApiUrlParameterName=/d ResendApiKeyParameterName=/e AssetsBucketName=bucket '
        .'RealtimeFunctionName=battle-arena-realtime-realtime AppUrl=https://example.com FrontendOrigins=https://example.com '
        .'PublicWebSocketUrl=wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod '
        .'OpenApiServerUrl=https://abc.execute-api.us-east-1.amazonaws.com MailFromAddress=a@example.com SanctumStatefulDomains=example.com';

    /** @return array<string, array{string, bool}> */
    public static function cases(): array
    {
        return [
            'omitted' => ['', true],
            'secret only, admin off' => ['AdminOriginSecretParameterName=/app/admin-origin AdminEnabled=false', true],
            'enabled with secret' => ['AdminEnabled=true AdminOriginSecretParameterName=/app/admin-origin', true],
            'enabled without secret' => ['AdminEnabled=true', false],
            'secret value instead of a name' => ['AdminOriginSecretParameterName=abc123', false],
            'unknown switch value' => ['AdminEnabled=yes', false],
        ];
    }

    #[DataProvider('cases')]
    public function test_administration_parameters(string $extra, bool $accepted): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Runs under Linux bash (container and CI).');
        }

        $process = proc_open(
            ['bash', 'scripts/validate-sam-parameter-overrides.sh'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3),
            ['PATH' => (string) getenv('PATH'), 'SAM_PARAMS' => trim(self::BASE.' '.$extra)],
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame($accepted, proc_close($process) === 0, $output);
    }
}
