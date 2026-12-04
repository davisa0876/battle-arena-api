<?php

namespace App\Providers;

use App\Application\Config\ProductionRuntimeGuard;
use App\Application\Creatures\Contracts\CreatureCatalogProvider;
use App\Application\GameRules\GameRulesProvider;
use App\Domain\OwnedCreatures\Models\OwnedCreature;
use App\Http\Middleware\Admin\VerifyAdminOrigin;
use App\Infrastructure\External\PokeApi\Enums\PokeApiCacheStore;
use App\Infrastructure\External\PokeApi\PokeApiClient;
use App\Infrastructure\External\PokeApi\PokeApiCombatMapper;
use App\Infrastructure\External\PokeApi\PokeApiCreatureMapper;
use App\Infrastructure\External\PokeApi\PokeApiCreatureProvider;
use App\Policies\OwnedCreaturePolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        $this->app->singleton(PokeApiClient::class, function () {
            $config = config('creatures.providers.pokeapi');

            return new PokeApiClient(
                baseUrl: (string) $config['base_url'],
                timeoutSeconds: (float) $config['timeout_seconds'],
                retryTimes: (int) $config['retry_times'],
                retrySleepMs: (int) $config['retry_sleep_ms'],
                requestDelayMs: (int) $config['request_delay_ms'],
                cacheTtlSeconds: (int) $config['cache_ttl_seconds'],
                cacheStore: PokeApiCacheStore::fromConfig(
                    isset($config['cache_store']) ? (string) $config['cache_store'] : null,
                ),
                retrySleepMaxMs: (int) ($config['retry_sleep_max_ms'] ?? 2000),
                retryJitterMs: (int) ($config['retry_jitter_ms'] ?? 100),
            );
        });

        $this->app->singleton(PokeApiCreatureMapper::class);
        $this->app->singleton(PokeApiCombatMapper::class);
        $this->app->when(VerifyAdminOrigin::class)->needs('$production')->give(fn (): bool => $this->app->environment('production'));

        $this->app->scoped(GameRulesProvider::class);

        $this->app->bind(CreatureCatalogProvider::class, PokeApiCreatureProvider::class);
    }

    public function boot(): void
    {
        // Fail the boot rather than serve traffic with an unsafe production configuration.
        $this->app->make(ProductionRuntimeGuard::class)->assertSafe();

        Gate::policy(OwnedCreature::class, OwnedCreaturePolicy::class);

        $this->configureRateLimiting();
        $this->configureAdminRateLimiting();
        $this->configureAuthNotifications();
    }

    /**
     * Login is keyed by email and IP; anonymous flows by IP; authenticated flows by user id.
     * The client IP relies on UseLambdaSourceIp in production.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('auth-login', fn (Request $request): Limit => Limit::perMinute((int) config('game.rate_limits.login'))
            ->by(mb_strtolower((string) $request->input('email')).'|'.$request->ip()));

        RateLimiter::for('auth-register', fn (Request $request): Limit => Limit::perMinute((int) config('game.rate_limits.register'))
            ->by($request->ip()));

        RateLimiter::for('auth-recovery', fn (Request $request): Limit => Limit::perMinute((int) config('game.rate_limits.password_recovery'))
            ->by($request->ip()));

        RateLimiter::for('auth-verification', fn (Request $request): Limit => Limit::perMinute((int) config('game.rate_limits.email_verification'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('pve-actions', fn (Request $request): Limit => Limit::perMinute(60)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('realtime-tickets', fn (Request $request): Limit => Limit::perMinute((int) config('realtime.rate_limit_per_minute'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('pvp-mutations', fn (Request $request): Limit => Limit::perMinute((int) config('pvp.rate_limits.mutations_per_minute'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('pvp-grants', fn (Request $request): Limit => Limit::perMinute((int) config('pvp.rate_limits.grants_per_minute'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }

    private function configureAdminRateLimiting(): void
    {
        // Per account+IP and per IP, so one address cannot spray many accounts.
        RateLimiter::for('admin-login', fn (Request $request): array => [
            Limit::perMinute((int) config('admin.rate_limits.login_per_minute'))
                ->by(mb_strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute((int) config('admin.rate_limits.login_per_minute_per_ip'))->by((string) $request->ip()),
        ]);

        // Keyed by the pending administrator, so rotating IPs does not buy more code guesses.
        RateLimiter::for('admin-mfa', function (Request $request): Limit {
            $pending = $request->hasSession() ? $request->session()->get('admin.pending.id') : null;

            return Limit::perMinute((int) config('admin.rate_limits.mfa_per_minute'))
                ->by(is_int($pending) ? 'admin:'.$pending : 'ip:'.$request->ip());
        });

        // Publication and rollback guess a six digit code: key by administrator, not by address.
        RateLimiter::for('admin-stepup', fn (Request $request): Limit => Limit::perMinute((int) config('admin.rate_limits.mfa_per_minute'))
            ->by('admin-stepup:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('admin-session', fn (Request $request): Limit => Limit::perMinute((int) config('admin.rate_limits.session_per_minute'))
            ->by((string) $request->ip()));
    }

    /**
     * Verification mails keep Laravel's signed API URL (works for web and mobile; the endpoint
     * redirects browsers to the frontend). Reset links point at the frontend reset screen.
     */
    private function configureAuthNotifications(): void
    {
        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            return config('game.frontend.reset_password_url').'?'.http_build_query([
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ]);
        });
    }
}
