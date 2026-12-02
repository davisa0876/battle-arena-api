<?php

namespace Tests\Unit\Config;

use App\Application\Config\ProductionRuntimeGuard;
use RuntimeException;
use Tests\TestCase;

class ProductionRuntimeGuardTest extends TestCase
{
    /** @var list<string> */
    private array $envKeysToRestore = [];

    /** @var array<string, string|null> */
    private array $previousEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->envKeysToRestore as $key) {
            $previous = $this->previousEnv[$key] ?? null;
            if ($previous === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $previous;
                $_SERVER[$key] = $previous;
                putenv("{$key}={$previous}");
            }
        }

        parent::tearDown();
    }

    public function test_it_is_a_no_op_outside_production(): void
    {
        $this->assertFalse($this->app->isProduction());

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_it_rejects_unsafe_production_application_settings(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        config([
            'app.debug' => false,
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => 'pgsql://app@example/db',
            'database.connections.pgsql.search_path' => 'public',
            'database.connections.pgsql.sslmode' => 'prefer',
            'database.redis.client' => 'phpredis',
            'database.redis.default.database' => 1,
            'database.redis.default.url' => 'redis://example',
            'database.redis.cache.database' => 1,
            'database.redis.options.prefix' => 'wrong:',
            'cache.prefix' => 'wrong-cache:',
            'cache.default' => 'database',
            'session.driver' => 'database',
            'queue.default' => 'redis',
            'pvp.realtime.driver' => 'redis',
            'game.avatar.disk' => 'profiles_local',
            'filesystems.disks.profiles.endpoint' => 'http://minio:9000',
            'filesystems.disks.profiles.key' => 'local',
            'filesystems.disks.profiles.secret' => 'local',
            'mail.default' => 'smtp',
            'services.resend.key' => null,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsafe production configuration');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }

    public function test_it_accepts_safe_production_application_settings(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        $this->configureSafeProductionApplication();

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_it_accepts_lambda_execution_role_environment_variables(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');
        // AWS Lambda injects these from the execution role; disk config must omit them.
        $this->setEnv('AWS_ACCESS_KEY_ID', 'ASIAEXAMPLETEMPORARY');
        $this->setEnv('AWS_SECRET_ACCESS_KEY', 'temporary-secret');
        $this->setEnv('AWS_SESSION_TOKEN', 'temporary-session-token');
        $this->setEnv('AWS_LAMBDA_FUNCTION_NAME', 'battle-arena-api');

        $this->configureSafeProductionApplication();

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_migration_runtime_uses_explicit_designation_not_cache_drivers(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');
        $this->setEnv('BATTLE_ARENA_RUNTIME', ProductionRuntimeGuard::RUNTIME_MIGRATE);

        config([
            'app.debug' => false,
            // Deliberately redis — designation must not depend on array cache/session.
            'cache.default' => 'redis',
            'session.driver' => 'redis',
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => 'pgsql://migrator@example.neon.tech/db?sslmode=require',
            'database.connections.pgsql.sslmode' => 'require',
            'pvp.realtime.driver' => 'redis',
            'mail.default' => 'smtp',
        ]);

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_array_cache_alone_does_not_select_migration_runtime(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        config([
            'app.debug' => false,
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => 'pgsql://app@example.neon.tech/db?sslmode=require',
            'database.connections.pgsql.search_path' => null,
            'database.connections.pgsql.sslmode' => 'require',
            'database.redis.client' => 'predis',
            'database.redis.default.database' => 0,
            'database.redis.default.url' => 'rediss://default:token@example.upstash.io:6379',
            'database.redis.cache.database' => 0,
            'database.redis.options.prefix' => 'battle-arena:laravel:',
            'cache.prefix' => 'cache:',
            'queue.default' => 'sync',
            'pvp.realtime.driver' => 'lambda',
            'game.avatar.disk' => 'profiles',
            'filesystems.disks.profiles.endpoint' => null,
            'filesystems.disks.profiles.key' => null,
            'filesystems.disks.profiles.secret' => null,
            'mail.default' => 'resend',
            'services.resend.key' => 're_test_placeholder',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CACHE_STORE must be redis');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }

    public function test_it_rejects_unresolved_bref_ssm_placeholders(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        $this->configureSafeProductionApplication([
            'app.key' => 'bref-ssm:/path/app-key',
            'database.connections.pgsql.url' => 'bref-ssm:/path/db',
            'database.redis.default.url' => 'bref-ssm:/path/redis',
            'services.resend.key' => 'bref-ssm:/path/resend',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bref-ssm');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }

    public function test_it_rejects_missing_and_empty_required_secrets(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        $this->configureSafeProductionApplication([
            'app.key' => '',
            'database.connections.pgsql.url' => '   ',
            'database.redis.default.url' => '',
            'services.resend.key' => null,
        ]);

        try {
            $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
            $this->fail('Expected RuntimeException for missing secrets');
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
            $this->assertStringContainsString('APP_KEY must be set', $message);
            $this->assertStringContainsString('DB_URL must be set', $message);
            $this->assertStringContainsString('REDIS_URL must be set', $message);
            $this->assertStringContainsString('RESEND_API_KEY must be set', $message);
        }
    }

    public function test_it_rejects_database_url_that_overrides_sslmode_after_parsing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        $this->configureSafeProductionApplication([
            'database.connections.pgsql.url' => 'pgsql://app@example.neon.tech/db?sslmode=disable',
            'database.connections.pgsql.sslmode' => 'require',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sslmode=require after URL parsing');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }

    public function test_it_rejects_redis_url_without_tls_scheme_after_parsing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        $this->configureSafeProductionApplication([
            'database.redis.default.url' => 'redis://default:token@example.upstash.io:6379',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REDIS_URL must use rediss://');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }

    public function test_it_rejects_missing_public_ws_url_and_realtime_function(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');

        $this->configureSafeProductionApplication([
            'pvp.realtime.lambda.function' => '',
        ]);
        // Must run after configureSafeProductionApplication, which seeds a valid wss:// URL.
        $this->setEnv('PUBLIC_WS_URL', 'http://localhost:8081');

        try {
            $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
            $this->fail('Expected RuntimeException for realtime production wiring');
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
            $this->assertStringContainsString('PVP_REALTIME_LAMBDA_FUNCTION must be set', $message);
            $this->assertStringContainsString('PUBLIC_WS_URL must be a wss:// URL', $message);
        }
    }

    public function test_migration_runtime_rejects_empty_database_url(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->setEnv('PRODUCTION_RUNTIME_GUARD', 'true');
        $this->setEnv('BATTLE_ARENA_RUNTIME', ProductionRuntimeGuard::RUNTIME_MIGRATE);

        config([
            'app.debug' => false,
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => '',
            'database.connections.pgsql.sslmode' => 'require',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_URL must be set');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configureSafeProductionApplication(array $overrides = []): void
    {
        $this->setEnv(
            'PUBLIC_WS_URL',
            'wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod',
        );

        config(array_replace_recursive([
            'app.debug' => false,
            'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => 'pgsql://app@example.neon.tech/db?sslmode=require',
            'database.connections.pgsql.search_path' => null,
            'database.connections.pgsql.sslmode' => 'require',
            'database.redis.client' => 'predis',
            'database.redis.default.database' => 0,
            'database.redis.default.url' => 'rediss://default:token@example.upstash.io:6379',
            'database.redis.cache.database' => 0,
            'database.redis.options.prefix' => 'battle-arena:laravel:',
            'cache.prefix' => 'cache:',
            'cache.default' => 'redis',
            'session.driver' => 'redis',
            'queue.default' => 'sync',
            'pvp.realtime.driver' => 'lambda',
            'pvp.realtime.lambda.function' => 'battle-arena-realtime-realtime',
            'game.avatar.disk' => 'profiles',
            'filesystems.disks.profiles.endpoint' => null,
            'filesystems.disks.profiles.key' => null,
            'filesystems.disks.profiles.secret' => null,
            'mail.default' => 'resend',
            'services.resend.key' => 're_test_placeholder',
        ], $overrides));
    }

    private function setEnv(string $key, string $value): void
    {
        if (! in_array($key, $this->envKeysToRestore, true)) {
            $this->envKeysToRestore[] = $key;
            $this->previousEnv[$key] = array_key_exists($key, $_ENV) && is_string($_ENV[$key])
                ? $_ENV[$key]
                : null;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
}
