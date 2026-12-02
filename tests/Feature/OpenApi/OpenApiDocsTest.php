<?php

namespace Tests\Feature\OpenApi;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class OpenApiDocsTest extends TestCase
{
    public function test_openapi_sync_publishes_yaml_and_json_for_swagger_ui(): void
    {
        $exit = Artisan::call('openapi:sync');
        // Swagger UI reads the spec from the configured docs path (inside the app package).
        $docs = (string) config('l5-swagger.defaults.paths.docs');

        $this->assertSame(0, $exit);
        $this->assertFileExists($docs.'/api-docs.yaml');
        $this->assertFileExists($docs.'/api-docs.json');
        $this->assertFileExists(base_path('docs/openapi.yaml'));
        $this->assertFileExists(base_path('docs/openapi.json'));

        $json = json_decode((string) file_get_contents($docs.'/api-docs.json'), true);
        $this->assertIsArray($json);
        $this->assertSame('3.0.3', $json['openapi'] ?? null);
        $this->assertSame('Battle Arena API', $json['info']['title'] ?? null);
        $this->assertArrayHasKey('/api/login', $json['paths'] ?? []);
        $this->assertArrayHasKey('/api/pve/battles', $json['paths'] ?? []);
        $this->assertArrayHasKey('/api/pve/battles/{battle}/attack', $json['paths'] ?? []);
        $this->assertArrayHasKey('PveBattle', $json['components']['schemas'] ?? []);
        $this->assertArrayHasKey('PveAttackRequest', $json['components']['schemas'] ?? []);
        $this->assertArrayHasKey('recover', $json['components']['schemas']['PveAttackRequest']['properties'] ?? []);
        $this->assertArrayHasKey('sanctum', $json['components']['securitySchemes'] ?? []);
    }

    public function test_swagger_json_route_returns_merged_horus_style_docs(): void
    {
        Artisan::call('openapi:sync');
        config(['openapi.server_url' => 'https://q8f4jikzvb.execute-api.us-east-1.amazonaws.com']);

        $response = $this->getJson('/api/swagger.json');

        $response->assertOk()
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonPath('info.title', config('app.name', 'Battle Arena API'))
            ->assertJsonPath('servers.0.url', 'https://q8f4jikzvb.execute-api.us-east-1.amazonaws.com')
            ->assertJsonStructure([
                'paths' => [
                    '/api/login',
                    '/api/pve/battles',
                ],
                'components' => [
                    'schemas' => [
                        'PveBattle',
                        'Error',
                    ],
                    'securitySchemes' => [
                        'sanctum',
                    ],
                ],
            ]);

        $this->assertNotSame(
            'http://localhost:8000',
            $response->json('servers.0.url'),
        );
    }

    public function test_swagger_ui_is_reachable_after_sync_and_points_at_swagger_json(): void
    {
        Artisan::call('openapi:sync');

        $this->get('/api/documentation')
            ->assertOk()
            ->assertSee('swagger', false)
            ->assertSee('/api/swagger.json', false);
    }

    public function test_protected_openapi_operations_keep_sanctum_security(): void
    {
        Artisan::call('openapi:sync');

        $document = $this->getJson('/api/swagger.json')->assertOk()->json();
        $this->assertSame(
            [['sanctum' => []]],
            $document['paths']['/api/pve/battles']['post']['security'] ?? null,
        );
        $this->assertSame(
            [['sanctum' => []]],
            $document['paths']['/api/pve/battles/{battle}']['get']['security'] ?? null,
        );
    }
}
