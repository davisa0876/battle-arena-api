<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\ActsAsAdminBrowser;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use ActsAsAdminBrowser;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
    }

    public function test_first_sign_in_enrolls_mfa_then_me_and_logout_work(): void
    {
        $admin = $this->makeAdmin();

        $login = $this->passwordStep()->assertOk()->assertJsonPath('data.status', 'mfa_enrollment_required');
        $secret = $login->json('data.enrollment.secret');
        $this->admin('GET', '/me')->assertUnauthorized();

        $this->admin('POST', '/mfa/verify', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()
            ->assertJsonPath('data.email', $admin->email)
            ->assertJsonCount(8, 'meta.recovery_codes')
            ->assertJsonMissingPath('data.mfa_secret');

        $this->admin('GET', '/me')->assertOk()
            ->assertJsonPath('data.roles', ['super_admin'])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Frame-Options', 'DENY');

        $this->admin('POST', '/logout')->assertOk();
        $this->admin('GET', '/me')->assertUnauthorized();
    }

    public function test_second_sign_in_requires_mfa_without_exposing_the_secret(): void
    {
        $admin = $this->makeAdmin();
        $this->signIn($admin);
        $this->admin('POST', '/logout')->assertOk();

        $this->passwordStep()->assertOk()
            ->assertJsonPath('data.status', 'mfa_required')
            ->assertJsonMissingPath('data.enrollment');
        $this->admin('GET', '/me')->assertUnauthorized();
    }

    public function test_bad_credentials_unknown_email_and_disabled_account_look_identical(): void
    {
        $this->makeAdmin();
        $disabled = $this->makeAdmin(email: 'off@example.com');
        $disabled->forceFill(['is_active' => false])->save();

        $messages = [];
        foreach ([['root@example.com', 'wrong'], ['ghost@example.com', 'wrong'], ['off@example.com', self::PASSWORD]] as [$email, $password]) {
            $messages[] = $this->passwordStep($email, $password)->assertUnprocessable()->json('errors.email');
        }

        $this->assertCount(1, array_unique(array_map('json_encode', $messages)));
    }

    public function test_mutations_require_the_csrf_token_even_from_the_same_origin(): void
    {
        $this->makeAdmin();
        $this->admin('GET', '/csrf-cookie')->assertOk();

        $this->admin('POST', '/login', ['email' => 'root@example.com', 'password' => self::PASSWORD], withCsrf: false)
            ->assertStatus(419);

        $this->freshRequestState();
        $this->postJson('/api/admin/login', [], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(419);
    }

    public function test_session_id_rotates_and_a_fixed_pre_login_cookie_is_useless(): void
    {
        $admin = $this->makeAdmin();
        $this->admin('GET', '/csrf-cookie');
        $planted = $this->adminCookie;

        $this->signIn($admin);
        $this->assertNotSame($planted, $this->adminCookie);

        $this->adminCookie = $planted;
        $this->admin('GET', '/me')->assertUnauthorized();
    }

    public function test_admin_cookie_is_isolated_http_only_and_strict(): void
    {
        $this->freshRequestState();
        $cookie = $this->getJson('/api/admin/csrf-cookie')->getCookie('ba_admin_session', false);

        $this->assertNotNull($cookie);
        $this->assertNotSame(config('session.cookie'), $cookie->getName());
        $this->assertSame('/api/admin', $cookie->getPath());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
    }

    public function test_totp_codes_cannot_be_replayed(): void
    {
        $admin = $this->makeAdmin();
        $this->passwordStep();
        $code = $this->currentCode($admin);
        $this->admin('POST', '/mfa/verify', ['code' => $code])->assertOk();
        $this->admin('POST', '/logout');

        $this->passwordStep();
        $this->admin('POST', '/mfa/verify', ['code' => $code])->assertUnprocessable();
    }

    public function test_recovery_code_works_once_and_not_during_enrollment(): void
    {
        $admin = $this->makeAdmin();
        $this->passwordStep();
        $this->admin('POST', '/mfa/verify', ['recovery_code' => 'anything'])->assertUnprocessable();

        $codes = $this->admin('POST', '/mfa/verify', ['code' => $this->currentCode($admin)])->json('meta.recovery_codes');
        $this->admin('POST', '/logout');

        $this->passwordStep();
        $this->admin('POST', '/mfa/verify', ['recovery_code' => $codes[0]])->assertOk();
        $this->admin('POST', '/logout');

        $this->passwordStep();
        $this->admin('POST', '/mfa/verify', ['recovery_code' => $codes[0]])->assertUnprocessable();
    }

    public function test_pending_mfa_state_expires(): void
    {
        $admin = $this->makeAdmin();
        $this->passwordStep();
        $this->travel(6)->minutes();

        $this->admin('POST', '/mfa/verify', ['code' => $this->currentCode($admin)])->assertUnprocessable();
        $this->admin('GET', '/me')->assertUnauthorized();
    }

    public function test_login_and_mfa_are_throttled(): void
    {
        $this->makeAdmin();

        for ($i = 0; $i < 5; $i++) {
            $this->passwordStep(password: 'wrong')->assertUnprocessable();
        }
        $this->passwordStep()->assertTooManyRequests();

        $this->travel(2)->minutes();
        $this->passwordStep()->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->admin('POST', '/mfa/verify', ['code' => 'abc'])->assertUnprocessable();
        }
        $this->admin('POST', '/mfa/verify', ['code' => 'abc'])->assertTooManyRequests();
    }

    public function test_idle_and_absolute_lifetimes_end_the_session(): void
    {
        $admin = $this->makeAdmin();
        $this->signIn($admin);
        $this->travel(31)->minutes();
        $this->admin('GET', '/me')->assertUnauthorized();

        $this->travelBack();
        $this->csrf = null;
        config(['admin.absolute_lifetime_minutes' => 10]);
        $this->signIn($admin);
        $this->travel(11)->minutes();
        $this->admin('GET', '/me')->assertUnauthorized();
    }

    public function test_audit_trail_records_events_without_secrets(): void
    {
        $admin = $this->makeAdmin();
        $this->passwordStep(password: 'wrong-secret-value');
        $response = $this->signIn($admin);

        $actions = AuditLog::query()->get()->map(fn (AuditLog $log) => $log->action->value.':'.$log->outcome->value)->all();
        $this->assertContains('auth.login:failure', $actions);
        $this->assertContains('auth.mfa_enrolled:success', $actions);

        $dump = (string) json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString('wrong-secret-value', $dump);
        $this->assertStringNotContainsString(self::PASSWORD, $dump);
        $this->assertStringNotContainsString((string) $admin->refresh()->mfa_secret, $dump);
        $this->assertStringNotContainsString($response->json('meta.recovery_codes.0'), $dump);
    }

    public function test_surface_is_closed_unless_enabled(): void
    {
        config(['admin.enabled' => false]);

        $this->getJson('/api/admin/csrf-cookie')->assertNotFound();
        $this->postJson('/api/admin/login', [])->assertNotFound();
    }
}
