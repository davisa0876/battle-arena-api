<?php

namespace Tests\Unit\Workflows;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class InitProductionDataWorkflowTest extends TestCase
{
    #[Test]
    public function test_combat_batch_defaults_fit_console_timeout_and_national_dex(): void
    {
        $root = getenv('BA_REPO_ROOT') ?: dirname(__DIR__, 3);
        $workflow = file_get_contents($root.'/.github/workflows/init-production-data.yml');
        $this->assertIsString($workflow);

        $this->assertMatchesRegularExpression(
            '/combat_batch_size:[\s\S]*?default:\s*"5"/',
            $workflow,
        );
        $this->assertMatchesRegularExpression(
            '/max_combat_attempts:[\s\S]*?default:\s*"280"/',
            $workflow,
        );
        $this->assertStringContainsString('scripts/invoke-bref-console.sh', $workflow);
        $this->assertStringContainsString('combat:import-learnsets-batch --batch={BATCH}', $workflow);
    }
}
