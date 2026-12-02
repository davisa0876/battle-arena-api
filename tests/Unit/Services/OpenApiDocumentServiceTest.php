<?php

namespace Tests\Unit\Services;

use App\Services\OpenApiDocumentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class OpenApiDocumentServiceTest extends TestCase
{
    public function test_it_prefers_the_packaged_json_and_rewrites_the_server_url(): void
    {
        $this->assertSame(0, Artisan::call('openapi:sync'));

        $packaged = (string) config('openapi.packaged_json');
        $this->assertFileExists($packaged);

        $raw = json_decode((string) File::get($packaged), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('http://localhost:8000', $raw['servers'][0]['url'] ?? null);

        config([
            'openapi.server_url' => 'https://q8f4jikzvb.execute-api.us-east-1.amazonaws.com',
        ]);

        $document = $this->app->make(OpenApiDocumentService::class)->document();

        $this->assertSame('3.0.3', $document['openapi']);
        $this->assertSame(
            'https://q8f4jikzvb.execute-api.us-east-1.amazonaws.com',
            $document['servers'][0]['url'],
        );
        $this->assertArrayHasKey('sanctum', $document['components']['securitySchemes'] ?? []);
        $this->assertArrayHasKey('/api/login', $document['paths']);
    }
}
