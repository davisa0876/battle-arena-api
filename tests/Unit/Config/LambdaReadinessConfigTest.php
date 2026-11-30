<?php

namespace Tests\Unit\Config;

use Aws\S3\S3Client;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Guards configuration that only matters on AWS Lambda (Bref), where credentials are
 * temporary role credentials and storage/ is relocated to /tmp at runtime.
 */
class LambdaReadinessConfigTest extends TestCase
{
    #[Test]
    public function test_s3_disks_resolve_lambda_role_credentials_via_default_provider_chain(): void
    {
        $previous = [];
        foreach (['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN'] as $key) {
            $previous[$key] = $_ENV[$key] ?? false;
        }

        try {
            // Simulate Lambda-injected execution-role temporary credentials.
            putenv('AWS_ACCESS_KEY_ID=ASIAEXAMPLETEMPORARY');
            putenv('AWS_SECRET_ACCESS_KEY=temporary-secret');
            putenv('AWS_SESSION_TOKEN=temporary-session-token');
            $_ENV['AWS_ACCESS_KEY_ID'] = 'ASIAEXAMPLETEMPORARY';
            $_ENV['AWS_SECRET_ACCESS_KEY'] = 'temporary-secret';
            $_ENV['AWS_SESSION_TOKEN'] = 'temporary-session-token';

            foreach (['s3', 'profiles'] as $disk) {
                $diskConfig = config("filesystems.disks.{$disk}");
                unset($diskConfig['key'], $diskConfig['secret'], $diskConfig['token']);
                $diskConfig['endpoint'] = null;
                $diskConfig['bucket'] = 'bucket';
                $diskConfig['region'] = 'us-east-1';

                /** @var S3Client $client */
                $client = Storage::build($diskConfig)->getClient();
                $credentials = $client->getCredentials()->wait();

                $this->assertSame('ASIAEXAMPLETEMPORARY', $credentials->getAccessKeyId(), "{$disk} did not use env credentials");
                $this->assertSame('temporary-session-token', $credentials->getSecurityToken(), "{$disk} dropped AWS_SESSION_TOKEN");
            }
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === false) {
                    putenv($key);
                    unset($_ENV[$key]);
                } else {
                    putenv("{$key}={$value}");
                    $_ENV[$key] = $value;
                }
            }
        }
    }

    #[Test]
    public function test_s3_disks_forward_explicit_credentials_for_custom_endpoints(): void
    {
        foreach (['s3', 'profiles'] as $disk) {
            config([
                "filesystems.disks.{$disk}.key" => 'ASIAEXAMPLE',
                "filesystems.disks.{$disk}.secret" => 'secret',
                "filesystems.disks.{$disk}.token" => 'session-token',
                "filesystems.disks.{$disk}.endpoint" => 'http://minio:9000',
                "filesystems.disks.{$disk}.bucket" => 'bucket',
                "filesystems.disks.{$disk}.use_path_style_endpoint" => true,
            ]);

            /** @var S3Client $client */
            $client = Storage::build(config("filesystems.disks.{$disk}"))->getClient();
            $credentials = $client->getCredentials()->wait();

            $this->assertSame('session-token', $credentials->getSecurityToken(), "{$disk} disk drops AWS_SESSION_TOKEN");
        }
    }

    #[Test]
    public function test_openapi_spec_is_read_from_the_application_package(): void
    {
        $path = (string) config('l5-swagger.defaults.paths.docs');

        $this->assertSame(base_path('storage/api-docs'), $path);

        // storage/api-docs/* is gitignored; CI/fresh checkouts must sync before the file exists.
        $this->assertSame(0, Artisan::call('openapi:sync'));
        $this->assertFileExists($path.'/api-docs.yaml');
    }
}
