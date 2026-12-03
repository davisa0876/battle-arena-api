<?php

namespace Tests\Feature\GameRules;

use App\Application\GameRules\BaselineRulesetSeeder;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\Models\GameRulesetRecord;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class RulesetImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private GameRulesetRecord $published;

    protected function setUp(): void
    {
        parent::setUp();
        $this->published = app(BaselineRulesetSeeder::class)->seed()->record;
    }

    public function test_model_refuses_to_edit_or_delete_a_published_ruleset(): void
    {
        $this->assertThrows(fn () => $this->published->fresh()->update(['change_reason' => 'edited']), LogicException::class);
        $this->assertThrows(fn () => $this->published->fresh()->update(['status' => RulesetStatus::Draft]), LogicException::class);
        $this->assertThrows(fn () => $this->published->fresh()->delete(), LogicException::class);
    }

    public function test_database_refuses_writes_that_bypass_the_model(): void
    {
        $query = fn () => DB::table('game_rulesets')->where('id', $this->published->id);

        $this->assertThrows(fn () => $query()->update(['payload' => '{}']), QueryException::class);
        $this->assertThrows(fn () => $query()->update(['status' => 'draft']), QueryException::class);
        $this->assertThrows(fn () => $query()->delete(), QueryException::class);
        // Still active, so it may not be retired either.
        $this->assertThrows(fn () => $query()->update(['status' => 'retired']), QueryException::class);
    }

    public function test_only_one_pointer_per_scope_and_only_to_a_published_ruleset(): void
    {
        $this->assertThrows(fn () => DB::table('game_ruleset_active')->insert([
            'scope' => 'battle_arena', 'ruleset_id' => $this->published->id, 'activated_at' => now(),
        ]), UniqueConstraintViolationException::class);

        $draft = $this->draft();

        $this->assertThrows(
            fn () => DB::table('game_ruleset_active')->update(['ruleset_id' => $draft->id]),
            QueryException::class,
        );
    }

    public function test_drafts_stay_editable_and_a_replaced_ruleset_can_be_retired(): void
    {
        $next = $this->draft();
        $next->update(['change_reason' => 'still a draft']);
        $next->update(['status' => RulesetStatus::Published, 'published_at' => now()]);
        DB::table('game_ruleset_active')->update(['ruleset_id' => $next->id, 'lock_version' => 2]);

        $this->published->fresh()->update(['status' => RulesetStatus::Retired, 'retired_at' => now()]);

        $this->assertSame(RulesetStatus::Retired, $this->published->fresh()->status);
        $this->assertThrows(
            fn () => DB::table('game_rulesets')->where('id', $this->published->id)->update(['status' => 'published']),
            QueryException::class,
        );
    }

    public function test_revision_numbers_are_unique_per_scope(): void
    {
        $this->assertThrows(fn () => $this->draft(revision: 1), UniqueConstraintViolationException::class);
    }

    private function draft(int $revision = 2): GameRulesetRecord
    {
        return GameRulesetRecord::query()->create([
            ...$this->published->only([
                'scope', 'schema_version', 'public_rules_version', 'combat_rules_version', 'payload', 'checksum',
            ]),
            'revision' => $revision,
            'status' => RulesetStatus::Draft,
            'source' => 'draft',
            'parent_id' => $this->published->id,
        ]);
    }
}
