<?php

namespace Tests\Unit\Workflows;

use PHPUnit\Framework\TestCase;

/** The PostgreSQL ruleset tests are outside the default suite, so CI must run them explicitly. */
class CiRulesetPostgresJobTest extends TestCase
{
    public function test_ci_runs_the_postgres_ruleset_tests_and_rejects_skips(): void
    {
        $root = getenv('BA_REPO_ROOT') ?: dirname(__DIR__, 3);
        $workflow = file_get_contents($root.'/.github/workflows/ci.yml');
        $this->assertIsString($workflow);

        $this->assertMatchesRegularExpression('/^  postgres-rulesets:$/m', str_replace("\r\n", "\n", $workflow));
        $this->assertStringContainsString('RULESET_PG_TEST_DATABASE: battle_arena_rules_test', $workflow);
        $this->assertStringContainsString('vendor/bin/phpunit tests/Postgres --fail-on-skipped', $workflow);
    }
}
