<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Models\AuditLog;
use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\Models\ActiveGameRuleset;
use App\Domain\GameRules\Models\GameRulesetRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\ActsAsAdminBrowser;
use Tests\Support\PublishesRulesets;
use Tests\TestCase;

class GameRulesAdminTest extends TestCase
{
    use ActsAsAdminBrowser;
    use PublishesRulesets;
    use RefreshDatabase;

    private AdminUser $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAdmin();
        $this->seedBaselineRuleset();
        $this->super = $this->makeAdmin();
        $this->signIn($this->super);
    }

    private function draft(): array
    {
        return $this->admin('POST', '/game-rules/drafts')->assertCreated()->json('data');
    }

    private function change(array $draft, array $changes): TestResponse
    {
        return $this->admin('PATCH', '/game-rules/drafts/'.$draft['id'], ['base_checksum' => $draft['checksum'], 'changes' => $changes]);
    }

    public function test_dashboard_history_and_detail_are_readable(): void
    {
        $this->admin('GET', '/dashboard')->assertOk()->assertJsonPath('data.rules.revision', 1)->assertJsonPath('data.rules.source', 'config');
        $list = $this->admin('GET', '/game-rules')->assertOk()->json('data');
        $this->assertTrue($list[0]['active']);
        $this->assertArrayNotHasKey('payload', $list[0]);
        $this->admin('GET', '/game-rules/active')->assertOk()->assertJsonPath('data.payload.battle.rewards.pve.win', 10);
        $this->admin('GET', '/audit-logs')->assertOk()->assertJsonStructure(['data', 'meta' => ['total']]);
    }

    public function test_roles_are_enforced_per_route(): void
    {
        $support = $this->makeAdmin(AdminRole::Support, 'help@example.com');
        $designer = $this->makeAdmin(AdminRole::GameDesigner, 'design@example.com');

        $this->adminCookie = $this->csrf = null;
        $this->signIn($support);
        $this->admin('GET', '/dashboard')->assertOk();
        $this->admin('GET', '/game-rules')->assertForbidden();
        $this->admin('POST', '/game-rules/drafts')->assertForbidden();

        $this->adminCookie = $this->csrf = null;
        $this->signIn($designer);
        $this->admin('GET', '/game-rules')->assertOk();
        $this->admin('GET', '/audit-logs')->assertForbidden();
        $draft = $this->draft();
        $this->admin('POST', '/game-rules/drafts/'.$draft['id'].'/publish', ['reason' => 'ten chars or more', 'code' => '123456'])->assertForbidden();
    }

    public function test_anonymous_and_missing_csrf_are_refused(): void
    {
        $this->adminCookie = $this->csrf = null;
        $this->admin('GET', '/game-rules')->assertUnauthorized();

        $this->signIn($this->super);
        $this->admin('POST', '/game-rules/drafts', [], withCsrf: false)->assertStatus(419);
    }

    public function test_a_draft_is_edited_with_typed_validation_and_optimistic_concurrency(): void
    {
        $draft = $this->draft();
        $this->assertSame('draft', $draft['status']);

        $saved = $this->change($draft, ['battle.rewards.pve.win' => 12])->assertOk()->json('data');
        $this->assertSame(12, $saved['payload']['battle']['rewards']['pve']['win']);
        $this->assertNotSame($draft['checksum'], $saved['checksum']);

        // The stale token is refused and nothing is written.
        $this->change($draft, ['battle.rewards.pve.win' => 99])->assertStatus(409)->assertJsonPath('code', 'rules_conflict');
        $this->assertSame(12, GameRulesetRecord::query()->find($draft['id'])->payload['battle']['rewards']['pve']['win']);

        // Invalid values never reach storage; the response names the field.
        $this->change($saved, ['battle.rewards.pve.win' => 0])->assertUnprocessable();
        $this->change($saved, ['battle.rewards.pve.win' => 'many'])->assertUnprocessable();
        $this->change($saved, ['battle.rewards.pve.bogus' => 1])->assertUnprocessable();
        $this->assertSame($saved['checksum'], GameRulesetRecord::query()->find($draft['id'])->checksum);
    }

    public function test_progression_is_read_only_and_patches_are_bounded(): void
    {
        $draft = $this->draft();

        $this->change($draft, ['progression.starting_xp' => 5])->assertUnprocessable()->assertJsonValidationErrors(['progression.starting_xp']);
        $this->change($draft, ['bad path!' => 1])->assertUnprocessable();
        $this->change($draft, array_fill_keys(array_map(fn ($i) => "battle.k{$i}", range(1, 60)), 1))->assertUnprocessable();
        $this->admin('PATCH', '/game-rules/drafts/'.$draft['id'], ['base_checksum' => $draft['checksum'], 'changes' => []])->assertUnprocessable();
    }

    public function test_validation_and_impact_do_not_write(): void
    {
        $draft = $this->draft();

        $ok = $this->admin('POST', '/game-rules/drafts/'.$draft['id'].'/validate', ['base_checksum' => $draft['checksum'], 'changes' => ['battle.pvp_min_trainer_level' => 3]])
            ->assertOk()->json('data');
        $bad = $this->admin('POST', '/game-rules/drafts/'.$draft['id'].'/validate', ['base_checksum' => $draft['checksum'], 'changes' => ['battle.pvp_min_trainer_level' => -4]])
            ->assertOk()->json('data');
        $this->assertTrue($ok['valid']);
        $this->assertFalse($bad['valid']);
        $this->assertNotEmpty($bad['errors']);
        $this->assertSame($draft['checksum'], GameRulesetRecord::query()->find($draft['id'])->checksum);

        $saved = $this->change($draft, ['battle.rewards.pve.win' => 14, 'battle.pve_min_trainer_level' => 1])->assertOk()->json('data');
        $impact = $this->admin('GET', '/game-rules/'.$saved['id'].'/impact')->assertOk()->json('data');
        $this->assertSame(['battle.rewards.pve.win'], array_column($impact['changes'], 'path'));
        $this->assertTrue($impact['impact']['rewards']);
        $this->assertFalse($impact['impact']['eligibility']);
    }

    public function test_publication_needs_a_fresh_code_and_leaves_one_active_revision(): void
    {
        $draft = $this->change($this->draft(), ['battle.rewards.pve.win' => 15])->assertOk()->json('data');
        $url = '/game-rules/drafts/'.$draft['id'].'/publish';

        $this->admin('POST', $url, ['reason' => 'raise PvE reward', 'code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->assertSame(RulesetStatus::Draft, GameRulesetRecord::query()->find($draft['id'])->status);
        $this->admin('POST', $url, ['reason' => 'short', 'code' => $this->currentCode($this->super)])->assertUnprocessable();

        $reason = 'raise PvE reward';
        $published = $this->admin('POST', $url, ['reason' => $reason, 'code' => $this->currentCode($this->super)])->assertOk()->json('data');

        $this->assertSame('published', $published['status']);
        $this->assertSame($published['id'], ActiveGameRuleset::query()->value('ruleset_id'));
        $this->assertSame(2, ActiveGameRuleset::query()->value('lock_version'));
        $this->assertSame(1, GameRulesetRecord::query()->where('status', 'published')->count());
        $this->assertSame(RulesetStatus::Retired, GameRulesetRecord::query()->where('revision', 1)->first()->status);

        // The audit trail has the action and reason, never the code.
        $entry = AuditLog::query()->where('action', 'rules.published')->firstOrFail();
        $this->assertSame($reason, $entry->reason);
        $this->assertStringNotContainsString('code', json_encode($entry->changes));
        $this->assertTrue(AuditLog::query()->where('action', 'auth.step_up_failed')->exists());

        // A published revision is final: it cannot be edited or published again.
        $this->change($published, ['battle.rewards.pve.win' => 1])->assertUnprocessable();
        $this->admin('POST', $url, ['reason' => 'publish again please', 'code' => $this->currentCode($this->super)])->assertUnprocessable();
    }

    public function test_a_draft_based_on_an_older_revision_cannot_be_published(): void
    {
        $first = $this->change($this->draft(), ['battle.rewards.pve.win' => 11])->assertOk()->json('data');
        $second = $this->change($this->draft(), ['battle.rewards.pve.win' => 13])->assertOk()->json('data');

        $this->admin('POST', '/game-rules/drafts/'.$first['id'].'/publish', ['reason' => 'first one goes live', 'code' => $this->currentCode($this->super)])->assertOk();
        $this->admin('POST', '/game-rules/drafts/'.$second['id'].'/publish', ['reason' => 'second one is stale', 'code' => $this->currentCode($this->super)])
            ->assertStatus(409);

        $this->assertSame(RulesetStatus::Draft, GameRulesetRecord::query()->find($second['id'])->status);
        $this->assertSame(11, ActiveGameRuleset::forScope(RulesetScope::BattleArena)->ruleset->payload['battle']['rewards']['pve']['win']);
    }

    public function test_rollback_publishes_a_new_revision_with_the_old_values(): void
    {
        $draft = $this->change($this->draft(), ['battle.rewards.pve.win' => 17])->assertOk()->json('data');
        $this->admin('POST', '/game-rules/drafts/'.$draft['id'].'/publish', ['reason' => 'temporary change', 'code' => $this->currentCode($this->super)])->assertOk();
        $baseline = GameRulesetRecord::query()->where('revision', 1)->firstOrFail();

        $this->admin('POST', '/game-rules/'.$baseline->id.'/rollback', ['reason' => 'undo the change', 'code' => '111111'])->assertUnprocessable();
        $rolled = $this->admin('POST', '/game-rules/'.$baseline->id.'/rollback', ['reason' => 'undo the change', 'code' => $this->currentCode($this->super)])
            ->assertCreated()->json('data');

        $this->assertSame(3, $rolled['revision']);
        $this->assertSame('rollback', $rolled['source']);
        $this->assertSame(10, $rolled['payload']['battle']['rewards']['pve']['win']);
        $this->assertSame($rolled['id'], ActiveGameRuleset::query()->value('ruleset_id'));
        // History is kept: the restored revision and the one it replaced still exist, untouched.
        $this->assertSame(3, GameRulesetRecord::query()->count());

        // The revision in force and a draft are not valid targets.
        $this->admin('POST', '/game-rules/'.$rolled['id'].'/rollback', ['reason' => 'nothing to restore', 'code' => $this->currentCode($this->super)])->assertUnprocessable();
        $draft2 = $this->draft();
        $this->admin('POST', '/game-rules/'.$draft2['id'].'/rollback', ['reason' => 'a draft is not history', 'code' => $this->currentCode($this->super)])->assertUnprocessable();
    }

    public function test_the_public_rules_follow_a_publication_with_the_database_source(): void
    {
        config(['game_rules.source' => 'database']);
        $draft = $this->change($this->draft(), ['battle.rewards.pve.win' => 21])->assertOk()->json('data');
        $this->admin('POST', '/game-rules/drafts/'.$draft['id'].'/publish', ['reason' => 'go live with 21', 'code' => $this->currentCode($this->super)])->assertOk();

        $this->freshRequestState();
        $this->getJson('/api/game/rules')->assertOk()->assertJsonPath('data.battle.rewards.pve.win', 21);
    }

    public function test_compare_reports_the_difference_between_two_revisions(): void
    {
        $draft = $this->change($this->draft(), ['battle.rewards.pvp.loss' => 11])->assertOk()->json('data');
        $baseline = GameRulesetRecord::query()->where('revision', 1)->firstOrFail();

        $diff = $this->admin('GET', "/game-rules/{$baseline->id}/compare/{$draft['id']}")->assertOk()->json('data.changes');

        $this->assertSame([['path' => 'battle.rewards.pvp.loss', 'from' => 10, 'to' => 11]], $diff);
    }
}
