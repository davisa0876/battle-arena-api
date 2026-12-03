<?php

namespace Tests\Feature\Admin;

use App\Application\Admin\Audit\AuditLogger;
use App\Application\Admin\Auth\AdminAccountService;
use App\Application\Admin\Auth\LastSuperAdminException;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Http\Middleware\Admin\EnsureAdminAuthenticated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\Support\ActsAsAdminBrowser;
use Tests\Support\MakesPlayers;
use Tests\TestCase;

class AdminIsolationAndRbacTest extends TestCase
{
    use ActsAsAdminBrowser;
    use MakesPlayers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();

        Route::middleware(['admin', EnsureAdminAuthenticated::class, 'admin.permission:rules.publish'])
            ->get('/api/admin/_test/publish', fn () => response()->json(['ok' => true]));
    }

    public function test_player_token_and_player_session_cannot_reach_admin_routes(): void
    {
        $this->makePlayer([], ['email' => 'root@example.com']);
        $token = $this->postJson('/api/login', ['email' => 'root@example.com', 'password' => 'password', 'device_name' => 'x'])
            ->json('meta.token');

        $this->freshRequestState();
        $this->withToken($token)->getJson('/api/admin/me')->assertUnauthorized();
        $this->flushHeaders();

        $this->freshRequestState();
        $login = $this->withHeaders($this->webHeaders())
            ->postJson('/api/login', ['email' => 'root@example.com', 'password' => 'password'])->assertOk();
        $player = $login->getCookie((string) config('session.cookie'), false);
        $this->flushHeaders();

        $this->freshRequestState();
        $this->withCredentials()->withHeaders($this->webHeaders())
            ->withUnencryptedCookie((string) config('session.cookie'), (string) $player?->getValue())
            ->getJson('/api/admin/me')->assertUnauthorized();
    }

    public function test_admin_session_cannot_reach_player_routes(): void
    {
        $this->signIn($this->makeAdmin());
        $adminCookie = (string) $this->adminCookie;

        // Even if a client replays the admin cookie under the player cookie name.
        foreach ([(string) config('admin.session.cookie'), (string) config('session.cookie')] as $name) {
            $this->freshRequestState();
            $this->defaultCookies = [];
            $this->unencryptedCookies = [$name => $adminCookie];
            $this->withCredentials()->withHeaders($this->webHeaders())->getJson('/api/me')->assertUnauthorized();
            $this->flushHeaders();
        }

        $this->admin('GET', '/me')->assertOk();
    }

    public function test_admin_and_player_logouts_are_independent(): void
    {
        $this->makePlayer([], ['email' => 'ash@example.com']);
        $playerCookie = (string) config('session.cookie');

        $this->freshRequestState();
        $player = (string) $this->withHeaders($this->webHeaders())
            ->postJson('/api/login', ['email' => 'ash@example.com', 'password' => 'password'])
            ->assertOk()->getCookie($playerCookie, false)?->getValue();
        $this->flushHeaders();

        $asPlayer = function (string $method, string $uri) use ($playerCookie, &$player) {
            $this->freshRequestState();
            $this->defaultCookies = [];
            $this->unencryptedCookies = [$playerCookie => $player];
            $response = $this->withCredentials()->withHeaders($this->webHeaders())->json($method, $uri);
            $this->flushHeaders();
            $player = (string) ($response->getCookie($playerCookie, false)?->getValue() ?? $player);

            return $response;
        };

        $admin = $this->makeAdmin();
        $this->signIn($admin);
        $this->admin('POST', '/logout')->assertOk();
        $asPlayer('GET', '/api/me')->assertOk();

        $this->signIn($admin);
        $asPlayer('POST', '/api/logout')->assertOk();
        $this->admin('GET', '/me')->assertOk();
    }

    public function test_every_admin_route_uses_the_admin_stack_and_none_is_unexpected(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/admin') && ! str_contains($route->uri(), '_test'));

        $this->assertEqualsCanonicalizing(
            [
                'api/admin/csrf-cookie', 'api/admin/login', 'api/admin/mfa/verify', 'api/admin/me', 'api/admin/logout',
                'api/admin/dashboard', 'api/admin/audit-logs',
                'api/admin/game-rules', 'api/admin/game-rules/active', 'api/admin/game-rules/{ruleset}',
                'api/admin/game-rules/{ruleset}/impact', 'api/admin/game-rules/{ruleset}/compare/{other}',
                'api/admin/game-rules/drafts', 'api/admin/game-rules/drafts/{ruleset}',
                'api/admin/game-rules/drafts/{ruleset}/validate', 'api/admin/game-rules/drafts/{ruleset}/publish',
                'api/admin/game-rules/{ruleset}/rollback',
            ],
            $routes->map->uri()->values()->all(),
        );

        // Nothing under /api/admin is reachable without a session, except the sign-in routes themselves.
        $open = ['csrf-cookie', 'login', 'mfa/verify'];
        foreach ($routes as $route) {
            if (! in_array(substr($route->uri(), strlen('api/admin/')), $open, true)) {
                $this->assertContains(EnsureAdminAuthenticated::class, $route->gatherMiddleware(), $route->uri());
            }
        }

        foreach ($routes as $route) {
            $this->assertContains('admin', $route->gatherMiddleware());
            $this->assertNotContains('api', $route->gatherMiddleware());
        }

        $this->assertNotContains('admin', (array) config('sanctum.guard'));
    }

    public function test_roles_are_deny_by_default(): void
    {
        $super = $this->makeAdmin();
        $designer = $this->makeAdmin(AdminRole::GameDesigner, 'design@example.com');
        $support = $this->makeAdmin(AdminRole::Support, 'help@example.com');

        $this->assertEqualsCanonicalizing(array_column(AdminPermission::cases(), 'value'), $super->permissionKeys());
        $this->assertTrue($designer->hasPermission(AdminPermission::RulesEdit));
        $this->assertFalse($designer->hasPermission(AdminPermission::RulesPublish));
        $this->assertEqualsCanonicalizing(['catalog.view', 'dashboard.view'], $support->permissionKeys());

        $this->signIn($designer);
        $this->admin('GET', '/_test/publish')->assertForbidden();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'auth.permission_denied', 'actor_admin_id' => $designer->id]);

        $this->admin('POST', '/logout');
        $this->signIn($super);
        $this->admin('GET', '/_test/publish')->assertOk();
    }

    public function test_disabling_or_resetting_mfa_revokes_live_sessions(): void
    {
        $this->makeAdmin(email: 'keeper@example.com');
        $admin = $this->makeAdmin();
        $accounts = app(AdminAccountService::class);

        $this->signIn($admin);
        $accounts->resetMfa($admin->refresh());
        $this->admin('GET', '/me')->assertUnauthorized();

        $this->csrf = null;
        $this->passwordStep()->assertJsonPath('data.status', 'mfa_enrollment_required');
        $this->admin('POST', '/mfa/verify', ['code' => $this->currentCode($admin)])->assertOk();
        $accounts->disable($admin->refresh());
        $this->admin('GET', '/me')->assertUnauthorized();
    }

    public function test_the_last_active_super_admin_is_protected(): void
    {
        $only = $this->makeAdmin();
        $accounts = app(AdminAccountService::class);

        $this->assertThrows(fn () => $accounts->disable($only), LastSuperAdminException::class);
        $this->assertThrows(fn () => $accounts->removeRole($only, AdminRole::SuperAdmin), LastSuperAdminException::class);

        $second = $this->makeAdmin(email: 'second@example.com');
        $accounts->disable($only->refresh());
        $this->assertFalse($only->refresh()->is_active);
        $this->assertThrows(fn () => $accounts->disable($second), LastSuperAdminException::class);
    }

    public function test_audit_entries_are_append_only_and_redacted(): void
    {
        $log = app(AuditLogger::class)->record(
            AdminAuditAction::Login,
            AdminAuditOutcome::Success,
            changes: ['password' => 'p', 'nested' => ['mfa_secret' => 's', 'role' => 'support']],
        );

        $this->assertSame(['password' => '[redacted]', 'nested' => ['mfa_secret' => '[redacted]', 'role' => 'support']], $log->changes);
        $this->assertThrows(fn () => $log->update(['reason' => 'x']), LogicException::class);
        $this->assertThrows(fn () => $log->delete(), LogicException::class);
    }

    public function test_admin_create_command_prompts_for_the_password_and_enforces_length(): void
    {
        $this->artisan('admin:create', ['email' => 'New@Example.com'])
            ->expectsQuestion('Password', 'short')
            ->expectsQuestion('Confirm password', 'short')
            ->assertFailed();

        $this->artisan('admin:create', ['email' => 'New@Example.com', '--role' => 'support'])
            ->expectsQuestion('Password', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->assertSuccessful();

        $this->assertSame(['catalog.view', 'dashboard.view'], AdminUser::query()->where('email', 'new@example.com')->sole()->permissionKeys());
    }
}
