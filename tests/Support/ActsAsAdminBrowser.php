<?php

namespace Tests\Support;

use App\Application\Admin\Auth\AdminAccountService;
use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/** Drives /api/admin with real cookies and CSRF tokens, as a browser would. */
trait ActsAsAdminBrowser
{
    protected const PASSWORD = 'correct-horse-battery-staple';

    protected ?string $adminCookie = null;

    protected ?string $csrf = null;

    protected function setUpAdmin(): void
    {
        // The array driver cannot survive the per-request session reset.
        config(['admin.enabled' => true, 'session.driver' => 'database']);
    }

    protected function makeAdmin(AdminRole $role = AdminRole::SuperAdmin, string $email = 'root@example.com'): AdminUser
    {
        return app(AdminAccountService::class)->create('Root', $email, self::PASSWORD, $role);
    }

    /** Emulates a new PHP request: nothing resolved earlier may leak into the next one. */
    protected function freshRequestState(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
    }

    /** @param  array<string, mixed>  $data */
    protected function admin(string $method, string $uri, array $data = [], bool $withCsrf = true): TestResponse
    {
        $this->freshRequestState();
        $this->defaultCookies = [];
        $this->unencryptedCookies = $this->adminCookie === null
            ? []
            : [(string) config('admin.session.cookie') => $this->adminCookie];

        $headers = $withCsrf && $this->csrf !== null ? ['X-CSRF-TOKEN' => $this->csrf] : [];
        $response = $this->withCredentials()->json($method, '/api/admin'.$uri, $data, $headers);
        $this->flushHeaders();

        $cookie = $response->getCookie((string) config('admin.session.cookie'), false);
        if ($cookie !== null) {
            $this->adminCookie = $cookie->getValue();
        }
        $this->csrf = $response->json('data.csrf_token') ?? $response->json('meta.csrf_token') ?? $this->csrf;

        return $response;
    }

    protected function passwordStep(string $email = 'root@example.com', string $password = self::PASSWORD): TestResponse
    {
        if ($this->csrf === null) {
            $this->admin('GET', '/csrf-cookie')->assertOk();
        }

        return $this->admin('POST', '/login', ['email' => $email, 'password' => $password]);
    }

    protected function currentCode(AdminUser $admin): string
    {
        // Forget the burned time step so several sign-ins fit in one 30 second window.
        $admin->refresh()->forceFill(['mfa_last_used_step' => null])->save();

        return (new Google2FA)->getCurrentOtp((string) $admin->mfa_secret);
    }

    protected function signIn(AdminUser $admin): TestResponse
    {
        $this->passwordStep($admin->email)->assertOk();

        return $this->admin('POST', '/mfa/verify', ['code' => $this->currentCode($admin)])->assertOk();
    }
}
