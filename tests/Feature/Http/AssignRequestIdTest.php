<?php

namespace Tests\Feature\Http;

use Tests\TestCase;

class AssignRequestIdTest extends TestCase
{
    public function test_api_responses_include_generated_request_id(): void
    {
        $response = $this->getJson('/api/game/rules');

        $response->assertOk();
        $requestId = $response->headers->get('X-Request-Id');
        $this->assertNotEmpty($requestId);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]+$/', (string) $requestId);
    }

    public function test_inbound_request_id_is_echoed_when_well_formed(): void
    {
        $response = $this->withHeader('X-Request-Id', 'client-trace-123')
            ->getJson('/api/game/rules');

        $response->assertOk()
            ->assertHeader('X-Request-Id', 'client-trace-123');
    }
}
