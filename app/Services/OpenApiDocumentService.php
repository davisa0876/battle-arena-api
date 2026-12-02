<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Serves the OpenAPI document packaged at build time (`openapi:sync`), with the
 * public server URL rewritten from runtime configuration.
 */
final class OpenApiDocumentService
{
    public function __construct(
        private readonly SwaggerDocsService $swaggerDocs,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $document = $this->loadPackagedDocument() ?? $this->buildFallbackDocument();
        $document['servers'] = [[
            'url' => $this->serverUrl(),
            'description' => 'Battle Arena HTTP API',
        ]];

        return $document;
    }

    public function serverUrl(): string
    {
        $url = trim((string) config('openapi.server_url', ''));
        if ($url === '') {
            $url = rtrim((string) url('/'), '/');
        }

        return rtrim($url, '/');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadPackagedDocument(): ?array
    {
        $path = (string) config('openapi.packaged_json', base_path('storage/api-docs/api-docs.json'));
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) File::get($path), true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Packaged OpenAPI JSON is invalid.');
        }

        return $decoded;
    }

    /**
     * Local/testing fallback when `openapi:sync` has not been run yet.
     *
     * @return array<string, mixed>
     */
    private function buildFallbackDocument(): array
    {
        return $this->swaggerDocs->buildConfig(
            title: (string) config('app.name', 'Battle Arena API'),
            basePath: 'resources/docs/swagger',
            servers: [[
                'url' => $this->serverUrl(),
                'description' => 'Battle Arena HTTP API',
            ]],
            infoDescription: 'Battle Arena HTTP contract. Fragment source: resources/docs/swagger (Horus-style).',
        );
    }
}
