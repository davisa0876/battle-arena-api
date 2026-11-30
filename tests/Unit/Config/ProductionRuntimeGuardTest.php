<?php

namespace Tests\Unit\Config;

use App\Application\Config\ProductionRuntimeGuard;
use RuntimeException;
use Tests\TestCase;

class ProductionRuntimeGuardTest extends TestCase
{
    public function test_it_is_a_no_op_outside_production(): void
    {
        $this->assertFalse($this->app->isProduction());

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_it_rejects_unsafe_production_application_settings(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $_ENV['PRODUCTION_RUNTIME_GUARD'] = 'true';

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
        $_ENV['PRODUCTION_RUNTIME_GUARD'] = 'true';

        config([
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
            'game.avatar.disk' => 'profiles',
            'filesystems.disks.profiles.endpoint' => null,
            'filesystems.disks.profiles.key' => null,
            'filesystems.disks.profiles.secret' => null,
            'mail.default' => 'resend',
            'services.resend.key' => 're_test_placeholder',
        ]);

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_migration_runtime_only_requires_database_basics(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $_ENV['PRODUCTION_RUNTIME_GUARD'] = 'true';

        config([
            'app.debug' => false,
            'cache.default' => 'array',
            'session.driver' => 'array',
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => 'pgsql://migrator@example.neon.tech/db?sslmode=require',
            'pvp.realtime.driver' => 'redis',
            'mail.default' => 'smtp',
        ]);

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        $this->addToAssertionCount(1);
    }

    public function test_it_rejects_unresolved_bref_ssm_placeholders(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        $_ENV['PRODUCTION_RUNTIME_GUARD'] = 'true';

        config([
            'app.debug' => false,
            'app.key' => 'bref-ssm:/path/app-key',
            'database.default' => 'pgsql',
            'database.connections.pgsql.url' => 'bref-ssm:/path/db',
            'database.connections.pgsql.search_path' => null,
            'database.connections.pgsql.sslmode' => 'require',
            'database.redis.client' => 'predis',
            'database.redis.default.database' => 0,
            'database.redis.default.url' => 'bref-ssm:/path/redis',
            'database.redis.cache.database' => 0,
            'database.redis.options.prefix' => 'battle-arena:laravel:',
            'cache.prefix' => 'cache:',
            'cache.default' => 'redis',
            'session.driver' => 'redis',
            'queue.default' => 'sync',
            'pvp.realtime.driver' => 'lambda',
            'game.avatar.disk' => 'profiles',
            'filesystems.disks.profiles.endpoint' => null,
            'filesystems.disks.profiles.key' => null,
            'filesystems.disks.profiles.secret' => null,
            'mail.default' => 'resend',
            'services.resend.key' => 'bref-ssm:/path/resend',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bref-ssm');

        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();
    }
}
