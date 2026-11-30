<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * HTTP behaviour that matters behind API Gateway: API docs switch, client IP, proxies and CORS.
 */
class ServerlessHttpTest extends TestCase
{
    private const DOC_PATHS = ['/api/swagger.json', '/api/documentation', '/docs', '/docs/asset/swagger-ui.css', '/api/oauth2-callback'];

    public function test_api_docs_are_available_in_testing(): void
    {
        $this->assertTrue(config('app.api_docs_enabled'));
        $this->get('/api/swagger.json')->assertOk();
        $this->get('/api/documentation')->assertOk();
    }

    public function test_every_api_docs_route_is_hidden_when_disabled(): void
    {
        config(['app.api_docs_enabled' => false]);

        foreach (self::DOC_PATHS as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_the_default_hides_api_docs_outside_local_and_testing(): void
    {
        $this->assertFalse($this->appConfigFor('production', null)['api_docs_enabled']);
        $this->assertFalse($this->appConfigFor('staging', null)['api_docs_enabled']);
        $this->assertTrue($this->appConfigFor('local', null)['api_docs_enabled']);
        $this->assertTrue($this->appConfigFor('production', 'true')['api_docs_enabled']);
        $this->assertFalse($this->appConfigFor('local', 'false')['api_docs_enabled']);
    }

    public function test_the_bref_upload_route_is_not_registered(): void
    {
        $this->assertFalse(Route::has('bref.uploads.signed-url'));
        $this->post('/signed-upload-url')->assertNotFound();
    }

    public function test_client_ip_comes_from_the_lambda_request_context_not_from_headers(): void
    {
        $this->probe();

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'LAMBDA_REQUEST_CONTEXT' => json_encode(['http' => ['sourceIp' => '203.0.113.7']]),
        ])->getJson('/api/_probe', [
            'X-Forwarded-For' => '198.51.100.99',
            'X-Forwarded-Host' => 'evil.example',
        ])->assertOk()->assertJson(['ip' => '203.0.113.7', 'host' => 'localhost']);
    }

    public function test_a_client_cannot_inject_the_request_context_through_a_header(): void
    {
        $this->probe();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/api/_probe', ['Lambda-Request-Context' => '{"http":{"sourceIp":"198.51.100.1"}}'])
            ->assertOk()
            ->assertJson(['ip' => '203.0.113.9']);
    }

    public function test_trusted_proxies_are_never_empty_or_wildcard_by_default(): void
    {
        $this->assertSame(['127.0.0.1'], config('trustedproxy.proxies'));
    }

    public function test_cors_preflight_allows_configured_origins_only_and_uses_the_max_age(): void
    {
        config(['cors.max_age' => 7200]);

        $this->options('/api/me', [], ['Origin' => 'http://localhost:3000', 'Access-Control-Request-Method' => 'GET'])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000')
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertHeader('Access-Control-Max-Age', '7200');
    }

    private function probe(): void
    {
        Route::get('/api/_probe', fn (Request $request) => ['ip' => $request->ip(), 'host' => $request->getHost()])
            ->middleware('api');
    }

    /**
     * @return array<string, mixed>
     */
    private function appConfigFor(string $environment, ?string $explicit): array
    {
        $previous = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null];
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $environment;
        if ($explicit !== null) {
            $_SERVER['API_DOCS_ENABLED'] = $_ENV['API_DOCS_ENABLED'] = $explicit;
        }

        try {
            return require config_path('app.php');
        } finally {
            unset($_SERVER['API_DOCS_ENABLED'], $_ENV['API_DOCS_ENABLED']);
            [$_SERVER['APP_ENV'], $_ENV['APP_ENV']] = $previous;
        }
    }
}
