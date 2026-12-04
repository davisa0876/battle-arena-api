<?php

namespace Tests\Feature\Characterization;

use Tests\Support\ComparesGoldenFiles;
use Tests\TestCase;

class GameRulesGoldenTest extends TestCase
{
    use ComparesGoldenFiles;

    public function test_public_rules_body_is_byte_identical(): void
    {
        $response = $this->getJson('/api/game/rules')->assertOk();

        $this->assertMatchesGolden('game_rules.json', (string) $response->getContent());
    }
}
