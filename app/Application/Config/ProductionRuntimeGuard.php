<?php

namespace App\Application\Config;

use Illuminate\Support\ConfigurationUrlParser;
use RuntimeException;

/**
 * Fail-fast checks for production Lambda runtimes. Local and testing are untouched.
 *
 * The migration function (BATTLE_ARENA_RUNTIME=migrate) only validates database
 * basics so it never needs Redis, mail or avatar configuration.
 */
final class ProductionRuntimeGuard
{
    public const RUNTIME_MIGRATE = 'migrate';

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
        return $this->raw('BATTLE_ARENA_RUNTIME') === self::RUNTIME_MIGRATE;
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

        $dbUrl = (string) config('database.connections.pgsql.url', '');
        $failures = [...$failures, ...$this->secretFailures('DB_URL', $dbUrl)];

        if ($this->databaseTlsMissing(
            $dbUrl,
            (string) config('database.connections.pgsql.sslmode', ''),
        )) {
            $failures[] = 'DB_URL / DB_SSLMODE must enforce sslmode=require after URL parsing';
        }

        return $failures;
    }

    /**
     * Requirements of the serverless production topology: Neon over TLS (pooled, so no search_path
     * startup option), Upstash over TLS on database 0 with namespaced keys, synchronous queue (no
     * worker), Lambda realtime delivery (no long-lived subscriber), S3 through the execution role
     * and Resend mail. Secrets must have been resolved from SSM by bref-ssm.
     *
     * Failure messages name settings only, never values.
     *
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

        $realtimeFunction = trim((string) config('pvp.realtime.lambda.function', ''));
        if ($realtimeFunction === '') {
            $failures[] = 'PVP_REALTIME_LAMBDA_FUNCTION must be set when using the lambda driver';
        }

        $publicWsUrl = trim((string) ($this->raw('PUBLIC_WS_URL') ?? ''));
        if ($publicWsUrl === '' || ! str_starts_with($publicWsUrl, 'wss://')) {
            $failures[] = 'PUBLIC_WS_URL must be a wss:// URL in production';
        }

        if ((string) config('game.avatar.disk') !== 'profiles') {
            $failures[] = 'PROFILES_DISK must be profiles';
        }

        if (filled(config('filesystems.disks.profiles.endpoint'))) {
            $failures[] = 'AWS_ENDPOINT must be unset so S3 uses the AWS SDK default credential chain';
        }

        // Disk config must not pin static keys; Lambda role credentials come from the SDK chain.
        if (filled(config('filesystems.disks.profiles.key')) || filled(config('filesystems.disks.profiles.secret'))) {
            $failures[] = 'S3 disk credentials must be unset so the AWS SDK default credential chain is used';
        }

        if ((string) config('mail.default') !== 'resend') {
            $failures[] = 'MAIL_MAILER must be resend';
        }

        $appKey = (string) config('app.key', '');
        $dbUrl = (string) config('database.connections.pgsql.url', '');
        $redisUrl = (string) config('database.redis.default.url', '');
        $resendKey = (string) config('services.resend.key', '');

        foreach ([
            'APP_KEY' => $appKey,
            'DB_URL' => $dbUrl,
            'REDIS_URL' => $redisUrl,
            'RESEND_API_KEY' => $resendKey,
        ] as $name => $value) {
            $failures = [...$failures, ...$this->secretFailures($name, $value)];
        }

        if ($this->databaseTlsMissing(
            $dbUrl,
            (string) config('database.connections.pgsql.sslmode', ''),
        )) {
            $failures[] = 'DB_URL / DB_SSLMODE must enforce sslmode=require after URL parsing';
        }

        if ($this->redisUrlMissingTls($redisUrl)) {
            $failures[] = 'REDIS_URL must use rediss:// (TLS) in production';
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function secretFailures(string $name, string $value): array
    {
        if ($value === '' || trim($value) === '') {
            return ["{$name} must be set"];
        }

        if ($this->looksLikeUnresolvedBrefSecret($value)) {
            return ["{$name} must be resolved at runtime (bref-ssm), not left as a literal reference"];
        }

        return [];
    }

    private function looksLikeUnresolvedBrefSecret(string $value): bool
    {
        return str_starts_with($value, 'bref-ssm:');
    }

    /**
     * Effective sslmode after Laravel merges DB_URL query options over DB_SSLMODE.
     */
    private function databaseTlsMissing(string $url, string $configuredSslmode): bool
    {
        if ($url === '' || $this->looksLikeUnresolvedBrefSecret($url)) {
            return false;
        }

        $parsed = (new ConfigurationUrlParser)->parseConfiguration([
            'url' => $url,
            'sslmode' => $configuredSslmode,
        ]);

        return (string) ($parsed['sslmode'] ?? '') !== 'require';
    }

    private function redisUrlMissingTls(string $url): bool
    {
        if ($url === '' || $this->looksLikeUnresolvedBrefSecret($url)) {
            return false;
        }

        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));

        return $scheme !== 'rediss';
    }

    /**
     * Reads the process environment directly; these flags are not exposed through config().
     */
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
