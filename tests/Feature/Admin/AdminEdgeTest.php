<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\Support\ActsAsAdminBrowser;
use Tests\TestCase;

/** The request path in production: through the CDN, with its secret origin header. */
class AdminEdgeTest extends TestCase
{
    use ActsAsAdminBrowser;
    use RefreshDatabase;

    private const SECRET = 'edge-secret-0123456789-0123456789-abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
    }

    public function test_requests_that_bypass_the_cdn_are_not_found(): void
    {
        config(['admin.origin_secret' => self::SECRET]);

        $this->getJson('/api/admin/csrf-cookie')->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', ['X-Origin-Verify' => 'wrong'])->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', ['X-Origin-Verify' => self::SECRET])->assertOk();
    }

    public function test_production_is_closed_without_a_strong_secret(): void
    {
        $this->app['env'] = 'production';

        foreach ([null, 'short'] as $secret) {
            config(['admin.origin_secret' => $secret]);
            $this->getJson('/api/admin/csrf-cookie', ['X-Origin-Verify' => (string) $secret])->assertNotFound();
        }
    }

    public function test_production_requires_the_viewer_address_set_by_the_edge_function(): void
    {
        $this->app['env'] = 'production';
        config(['admin.origin_secret' => self::SECRET]);
        $secret = ['X-Origin-Verify' => self::SECRET];

        $this->getJson('/api/admin/csrf-cookie', $secret)->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', $secret + ['X-Admin-Viewer-IP' => 'not-an-address'])->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', $secret + ['X-Admin-Viewer-IP' => '198.51.100.7, 203.0.113.1'])->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', $secret + ['CloudFront-Viewer-Address' => '198.51.100.7:1'])->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', ['X-Admin-Viewer-IP' => '198.51.100.7'])->assertNotFound();
        $this->getJson('/api/admin/csrf-cookie', $secret + ['X-Admin-Viewer-IP' => '198.51.100.7'])->assertOk();
    }

    public function test_sign_in_through_the_cdn_records_the_viewer_address_and_ignores_client_supplied_address_headers(): void
    {
        config(['admin.origin_secret' => self::SECRET]);
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.250']);
        $admin = $this->makeAdmin();

        $this->throughEdge('198.51.100.7');
        $this->admin('GET', '/csrf-cookie')->assertOk();
        $this->throughEdge('198.51.100.7');
        $this->admin('POST', '/login', ['email' => $admin->email, 'password' => 'wrong-password-value'])->assertUnprocessable();

        $this->assertSame('198.51.100.7', AuditLog::query()->latest('id')->firstOrFail()->ip);
    }

    public function test_login_throttling_follows_the_viewer_not_the_edge(): void
    {
        config(['admin.origin_secret' => self::SECRET]);
        $this->makeAdmin();
        $attempt = function (string $viewer) {
            if ($this->csrf === null) {
                $this->throughEdge($viewer);
                $this->admin('GET', '/csrf-cookie')->assertOk();
            }
            $this->throughEdge($viewer);

            return $this->admin('POST', '/login', ['email' => 'root@example.com', 'password' => 'wrong-password-value']);
        };

        foreach (range(1, 5) as $ignored) {
            $attempt('198.51.100.7')->assertUnprocessable();
        }
        $attempt('198.51.100.7')->assertTooManyRequests();
        $attempt('2001:db8::1')->assertUnprocessable();
    }

    public function test_first_administrator_can_be_bootstrapped_from_a_hash_exactly_once(): void
    {
        $hash = Hash::make(self::PASSWORD);

        $this->assertSame(1, Artisan::call('admin:create', ['email' => 'a@example.com', '--password-hash' => 'plain-text-password', '--no-interaction' => true]));
        $this->assertSame(1, Artisan::call('admin:create', ['email' => 'a@example.com', '--password-hash' => $hash, '--role' => 'auditor', '--no-interaction' => true]));
        $this->assertSame(0, Artisan::call('admin:create', ['email' => 'a@example.com', '--password-hash' => $hash, '--no-interaction' => true]));
        $this->assertSame(1, Artisan::call('admin:create', ['email' => 'b@example.com', '--password-hash' => $hash, '--no-interaction' => true]));

        $this->assertSame(1, AdminUser::query()->count());
        $this->passwordStep('a@example.com')->assertOk()->assertJsonPath('data.status', 'mfa_enrollment_required');
    }

    private function throughEdge(string $viewer): void
    {
        $this->withHeaders(['X-Origin-Verify' => self::SECRET, 'X-Admin-Viewer-IP' => $viewer, 'CloudFront-Viewer-Address' => '203.0.113.251:1', 'X-Forwarded-For' => '203.0.113.250']);
    }
}
