<?php

namespace App\Application\Config;

use RuntimeException;

/**
 * Fail-fast checks for production Lambda runtimes. Local and testing are untouched.
 *
 * The migration function (CACHE_STORE=array) only validates database basics so it
 * never needs Redis, mail or avatar configuration.
 */
final class ProductionRuntimeGuard
{
    /**
     * @throws RuntimeException
     */
    public function assertSafe(): void
    {
        if (! app()->isProduction() || ! $this->shouldEnforce()) {
            return;
        }

        $failures = $this->isMigrationOnlyRuntime()
            ? $this->migrationFailures()
            : $this->applicationFailures();

        if ($failures === []) {
            return;
        }

        throw new RuntimeException('Unsafe production configuration: '.implode('; ', $failures));
    }

    /**
     * Enforce on Lambda. Builds must set PRODUCTION_RUNTIME_GUARD=false when they
     * temporarily use APP_ENV=production for package:discover / route:cache.
     * Tests opt in with PRODUCTION_RUNTIME_GUARD=true.
     */
    private function shouldEnforce(): bool
    {
        $explicit = $this->raw('PRODUCTION_RUNTIME_GUARD');
        if ($explicit !== null) {
            return filter_var($explicit, FILTER_VALIDATE_BOOLEAN);
        }

        return filled($this->raw('AWS_LAMBDA_FUNCTION_NAME'))
            || filled($this->raw('LAMBDA_TASK_ROOT'));
    }

    private function isMigrationOnlyRuntime(): bool
    {
        return (string) config('cache.default') === 'array'
            && (string) config('session.driver') === 'array';
    }

    /**
     * @return list<string>
     */
    private function migrationFailures(): array
    {
        $failures = [];

        if ((string) config('database.default') !== 'pgsql') {
            $failures[] = 'DB_CONNECTION must be pgsql';
        }

        if ((bool) config('app.debug')) {
            $failures[] = 'APP_DEBUG must be false';
        }

        if ($this->looksLikeUnresolvedBrefSecret((string) config('database.connections.pgsql.url', ''))) {
            $failures[] = 'DB_URL must be resolved at runtime (bref-ssm), not left as a literal reference';
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function applicationFailures(): array
    {
        $failures = [];

        if ((bool) config('app.debug')) {
            $failures[] = 'APP_DEBUG must be false';
        }

        if ((string) config('database.default') !== 'pgsql') {
            $failures[] = 'DB_CONNECTION must be pgsql';
        }

        if (config('database.connections.pgsql.search_path') !== null) {
            $failures[] = 'pgsql search_path must be omitted for Neon pooled connections';
        }

        if ((string) config('database.connections.pgsql.sslmode') !== 'require') {
            $failures[] = 'DB_SSLMODE must be require';
        }

        if ((string) config('database.redis.client') !== 'predis') {
            $failures[] = 'REDIS_CLIENT must be predis';
        }

        if ((int) config('database.redis.default.database') !== 0) {
            $failures[] = 'REDIS_DB must be 0';
        }

        if ((int) config('database.redis.cache.database') !== 0) {
            $failures[] = 'REDIS_CACHE_DB must be 0';
        }

        if ((string) config('database.redis.options.prefix') !== 'battle-arena:laravel:') {
            $failures[] = 'REDIS_PREFIX must be battle-arena:laravel:';
        }

        if ((string) config('cache.prefix') !== 'cache:') {
            $failures[] = 'CACHE_PREFIX must be cache:';
        }

        if ((string) config('cache.default') !== 'redis') {
            $failures[] = 'CACHE_STORE must be redis';
        }

        if ((string) config('session.driver') !== 'redis') {
            $failures[] = 'SESSION_DRIVER must be redis';
        }

        if ((string) config('queue.default') !== 'sync') {
            $failures[] = 'QUEUE_CONNECTION must be sync';
        }

        if ((string) config('pvp.realtime.driver') !== 'lambda') {
            $failures[] = 'PVP_REALTIME_DRIVER must be lambda';
        }

        if ((string) config('game.avatar.disk') !== 'profiles') {
            $failures[] = 'PROFILES_DISK must be profiles';
        }

        if (filled(config('filesystems.disks.profiles.endpoint'))) {
            $failures[] = 'AWS_ENDPOINT must be unset so S3 uses IAM role credentials';
        }

        if (filled(config('filesystems.disks.profiles.key')) || filled(config('filesystems.disks.profiles.secret'))) {
            $failures[] = 'AWS access keys must be unset so S3 uses the Lambda execution role';
        }

        if ((string) config('mail.default') !== 'resend') {
            $failures[] = 'MAIL_MAILER must be resend';
        }

        if (! filled(config('services.resend.key'))) {
            $failures[] = 'RESEND_API_KEY must be set';
        }

        foreach ([
            'APP_KEY' => (string) config('app.key', ''),
            'DB_URL' => (string) config('database.connections.pgsql.url', ''),
            'REDIS_URL' => (string) config('database.redis.default.url', ''),
            'RESEND_API_KEY' => (string) config('services.resend.key', ''),
        ] as $name => $value) {
            if ($this->looksLikeUnresolvedBrefSecret($value)) {
                $failures[] = "{$name} must be resolved at runtime (bref-ssm), not left as a literal reference";
            }
        }

        if ($this->redisUrlMissingTls((string) config('database.redis.default.url', ''))) {
            $failures[] = 'REDIS_URL must use rediss:// (TLS) in production';
        }

        return $failures;
    }

    private function looksLikeUnresolvedBrefSecret(string $value): bool
    {
        return str_starts_with($value, 'bref-ssm:');
    }

    private function redisUrlMissingTls(string $url): bool
    {
        if ($url === '' || $this->looksLikeUnresolvedBrefSecret($url)) {
            return false;
        }

        return ! str_starts_with($url, 'rediss://');
    }

    private function raw(string $key): ?string
    {
        if (array_key_exists($key, $_ENV)) {
            return is_string($_ENV[$key]) ? $_ENV[$key] : null;
        }

        if (array_key_exists($key, $_SERVER) && is_string($_SERVER[$key])) {
            return $_SERVER[$key];
        }

        $value = getenv($key);

        return is_string($value) ? $value : null;
    }
}
