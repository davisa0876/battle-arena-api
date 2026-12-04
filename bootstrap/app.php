<?php

use App\Http\Middleware\Admin\AdminResponseHeaders;
use App\Http\Middleware\Admin\EnsureAdminEnabled;
use App\Http\Middleware\Admin\EnsureAdminPermission;
use App\Http\Middleware\Admin\PreventAdminRequestForgery;
use App\Http\Middleware\Admin\UseAdminSession;
use App\Http\Middleware\Admin\VerifyAdminOrigin;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\UseLambdaSourceIp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Laravel\Telescope\TelescopeServiceProvider;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Registered outside the `api` group: administrators must not pass through Sanctum's
        // stateful player session.
        then: static function (): void {
            Route::middleware('admin')->prefix('api/admin')->name('admin.')->group(base_path('routes/admin/auth.php'));
            Route::middleware('admin')->prefix('api/admin')->name('admin.')->group(base_path('routes/admin/rules.php'));
        },
    )
    ->withSchedule(function (Schedule $schedule): void {
        // Telescope is a dev-only package; production (--no-dev) builds do not have the command.
        if (class_exists(TelescopeServiceProvider::class)) {
            $schedule->command('telescope:prune')->daily();
        }
        // Safe no-op while PVP_TURN_TIMEOUT_ENABLED=false; never mass-forfeit on backlog alone.
        $schedule->command('pvp:adjudicate-action-deadlines')->everyMinute()->withoutOverlapping();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Must run before TrustProxies and the rate limiters.
        $middleware->prepend(UseLambdaSourceIp::class);

        $middleware->statefulApi();

        // This is a JSON API: there is no web login page to redirect guests to.
        $middleware->redirectGuestsTo(static fn (): ?string => null);

        // Order matters: the session config swap must precede StartSession.
        $middleware->group('admin', [
            EnsureAdminEnabled::class,
            VerifyAdminOrigin::class,
            AssignRequestId::class,
            SetLocale::class,
            AdminResponseHeaders::class,
            UseAdminSession::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            PreventAdminRequestForgery::class,
            SubstituteBindings::class,
        ]);
        $middleware->alias(['admin.permission' => EnsureAdminPermission::class]);

        $middleware->api(prepend: [
            HandleCors::class,
            AssignRequestId::class,
            SetLocale::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request, Throwable $e): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(static function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => __('api.unauthenticated')], 401);
            }

            return null;
        });
    })->create();
