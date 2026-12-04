<?php

namespace App\Application\GameRules;

use App\Application\Admin\Audit\AuditLogger;
use App\Application\GameRules\Exceptions\RulesetConflictException;
use App\Application\GameRules\Exceptions\RulesetRuleViolationException;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Battle\Models\PveBattle;
use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Enums\RulesetSource;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\Exceptions\InvalidGameRulesetException;
use App\Domain\GameRules\GameRuleset;
use App\Domain\GameRules\Models\ActiveGameRuleset;
use App\Domain\GameRules\Models\GameRulesetRecord;
use App\Domain\Progression\Models\PlayerProgress;
use App\Domain\Pvp\Models\PvpBattle;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;

/**
 * Draft, validate, publish and roll back gameplay rulesets. Published revisions are never edited:
 * a change is a new revision, a rollback is a new revision that copies an earlier one.
 */
class RulesetAdminService
{
    /** Trainer progression keeps the meaning of stored XP and levels, so it is not editable. */
    private const LOCKED_PREFIXES = ['progression'];

    private const EDITABLE_VERSIONS = ['public_rules_version', 'combat_rules_version'];

    private const SCOPE = RulesetScope::BattleArena;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly AuditLogger $audit,
    ) {}

    public function active(): ActiveGameRuleset
    {
        return ActiveGameRuleset::forScope(self::SCOPE) ?? throw new RulesetConflictException('No active ruleset.');
    }

    /** A draft that starts as an exact copy of the ruleset in force. */
    public function createDraft(AdminUser $admin): GameRulesetRecord
    {
        $parent = $this->active()->ruleset;
        $draft = $this->insertRevision($parent, RulesetStatus::Draft, RulesetSource::Draft, $parent->payload, [
            'public_rules_version' => $parent->public_rules_version,
            'combat_rules_version' => $parent->combat_rules_version,
            'created_by' => $admin->id,
        ]);
        $this->audit->record(AdminAuditAction::RulesDraftCreated, AdminAuditOutcome::Success, $admin, changes: [
            'draft_id' => $draft->id, 'revision' => $draft->revision, 'parent_revision' => $parent->revision,
        ]);

        return $draft;
    }

    /**
     * Applies dotted-path changes. Nothing is saved unless the whole result is valid.
     *
     * @param  array<string, mixed>  $changes  e.g. `['battle.rewards.pve.win' => 12, 'combat_rules_version' => 'pve-0.3']`
     *
     * @throws RulesetConflictException when the draft changed since the caller read it
     * @throws RulesetRuleViolationException for locked paths, non-draft rows or invalid results
     */
    public function updateDraft(AdminUser $admin, GameRulesetRecord $draft, array $changes, string $baseChecksum, ?string $reason): GameRulesetRecord
    {
        $this->assertDraft($draft);
        if (! hash_equals($draft->checksum, $baseChecksum)) {
            throw new RulesetConflictException('Draft changed.');
        }

        [$payload, $versions] = $this->apply($draft, $changes);
        $ruleset = $this->validated($draft->schema_version, $versions, $payload);

        $draft->forceFill([
            'payload' => $ruleset->payload,
            'public_rules_version' => $ruleset->publicRulesVersion,
            'combat_rules_version' => $ruleset->combatRulesVersion,
            'checksum' => $ruleset->checksum(),
            'change_reason' => $reason ?? $draft->change_reason,
        ])->save();
        $this->audit->record(AdminAuditAction::RulesDraftUpdated, AdminAuditOutcome::Success, $admin, changes: [
            'draft_id' => $draft->id, 'paths' => array_keys($changes),
        ]);

        return $draft;
    }

    /**
     * Result of applying changes without saving, for form validation and previews.
     *
     * @param  array<string, mixed>  $changes
     * @return array{valid: bool, errors: list<string>, checksum: string|null}
     */
    public function check(GameRulesetRecord $draft, array $changes): array
    {
        try {
            [$payload, $versions] = $this->apply($draft, $changes);
            $ruleset = $this->validated($draft->schema_version, $versions, $payload);
        } catch (RulesetRuleViolationException $e) {
            return ['valid' => false, 'errors' => array_values(array_merge(...array_values($e->errors))), 'checksum' => null];
        }

        return ['valid' => true, 'errors' => [], 'checksum' => $ruleset->checksum()];
    }

    /**
     * What publishing `$candidate` over the ruleset in force would change.
     *
     * @return array{changes: list<array{path: string, from: mixed, to: mixed}>, impact: array<string, mixed>}
     */
    public function impact(GameRulesetRecord $candidate, ?GameRulesetRecord $base = null): array
    {
        $base ??= $this->active()->ruleset;
        $changes = RulesetDiff::between($this->comparable($base), $this->comparable($candidate));
        $paths = array_column($changes, 'path');
        $touches = static fn (string $prefix): bool => array_filter($paths, static fn (string $p): bool => str_starts_with($p, $prefix)) !== [];

        return [
            'changes' => $changes,
            'impact' => [
                'rewards' => $touches('battle.rewards'),
                'eligibility' => $touches('battle.pve_min_trainer_level') || $touches('battle.pvp_min_trainer_level'),
                'selection' => $touches('selection'),
                'combat' => $touches('pve') || $touches('combat_rules_version'),
                'starters' => $touches('starters'),
                'players_gaining_pve' => $this->playersCrossing($base, $candidate, 'pve_min_trainer_level', true),
                'players_losing_pve' => $this->playersCrossing($base, $candidate, 'pve_min_trainer_level', false),
                'players_gaining_pvp' => $this->playersCrossing($base, $candidate, 'pvp_min_trainer_level', true),
                'players_losing_pvp' => $this->playersCrossing($base, $candidate, 'pvp_min_trainer_level', false),
                // Running matches keep the rules they started with; only new matches follow the change.
                'running_matches_unaffected' => PveBattle::query()->where('status', PveBattle::STATUS_ACTIVE)->count()
                    + PvpBattle::query()->where('status', PvpBattle::STATUS_ACTIVE)->count(),
            ],
        ];
    }

    /**
     * Makes a draft the ruleset in force. The pointer switch is one guarded update: a publication that
     * landed in between makes this one fail with a conflict instead of overwriting it.
     *
     * @throws RulesetConflictException when the draft is not based on the ruleset in force
     * @throws RulesetRuleViolationException when the draft is not publishable
     */
    public function publish(AdminUser $admin, GameRulesetRecord $draft, string $reason): GameRulesetRecord
    {
        return $this->db->transaction(function () use ($admin, $draft, $reason): GameRulesetRecord {
            $active = ActiveGameRuleset::query()->lockForUpdate()->find(self::SCOPE->value) ?? throw new RulesetConflictException('No active ruleset.');
            $fresh = GameRulesetRecord::query()->lockForUpdate()->findOrFail($draft->id);
            $this->assertDraft($fresh);
            if ((int) $fresh->parent_id !== (int) $active->ruleset_id) {
                throw new RulesetConflictException('Draft is based on an older revision.');
            }
            $ruleset = $this->validated($fresh->schema_version, [
                'public_rules_version' => $fresh->public_rules_version,
                'combat_rules_version' => $fresh->combat_rules_version,
            ], $fresh->payload);

            $previous = $active->ruleset;
            $fresh->forceFill([
                'status' => RulesetStatus::Published,
                'checksum' => $ruleset->checksum(),
                'change_reason' => $reason,
                'published_by' => $admin->id,
                'published_at' => now(),
            ])->save();

            $this->switchPointer($active, $fresh, $admin);
            $previous->forceFill(['status' => RulesetStatus::Retired, 'retired_at' => now()])->save();

            $this->audit->record(AdminAuditAction::RulesPublished, AdminAuditOutcome::Success, $admin, changes: [
                'revision' => $fresh->revision, 'previous_revision' => $previous->revision,
                'paths' => array_column(RulesetDiff::between($this->comparable($previous), $this->comparable($fresh)), 'path'),
            ], reason: $reason);

            return $fresh;
        });
    }

    /**
     * Restores an earlier published revision by publishing a new revision with its values.
     *
     * @throws RulesetRuleViolationException when the target is a draft, the revision in force or from another scope
     */
    public function rollback(AdminUser $admin, GameRulesetRecord $target, string $reason): GameRulesetRecord
    {
        return $this->db->transaction(function () use ($admin, $target, $reason): GameRulesetRecord {
            $active = ActiveGameRuleset::query()->lockForUpdate()->find(self::SCOPE->value) ?? throw new RulesetConflictException('No active ruleset.');
            $target = GameRulesetRecord::query()->findOrFail($target->id);
            if ($target->scope !== self::SCOPE || $target->status === RulesetStatus::Draft || (int) $target->id === (int) $active->ruleset_id) {
                throw new RulesetRuleViolationException(['target' => [__('admin.rollback_invalid')]]);
            }

            $previous = $active->ruleset;
            $ruleset = $target->toRuleset();
            $record = $this->insertRevision($previous, RulesetStatus::Published, RulesetSource::Rollback, $ruleset->payload, [
                'public_rules_version' => $ruleset->publicRulesVersion,
                'combat_rules_version' => $ruleset->combatRulesVersion,
                'checksum' => $ruleset->checksum(),
                'change_reason' => $reason,
                'created_by' => $admin->id,
                'published_by' => $admin->id,
                'published_at' => now(),
            ]);
            $this->switchPointer($active, $record, $admin);
            $previous->forceFill(['status' => RulesetStatus::Retired, 'retired_at' => now()])->save();

            $this->audit->record(AdminAuditAction::RulesRolledBack, AdminAuditOutcome::Success, $admin, changes: [
                'revision' => $record->revision, 'restored_revision' => $target->revision, 'previous_revision' => $previous->revision,
            ], reason: $reason);

            return $record;
        });
    }

    private function switchPointer(ActiveGameRuleset $active, GameRulesetRecord $next, AdminUser $admin): void
    {
        $switched = ActiveGameRuleset::query()
            ->where('scope', self::SCOPE->value)
            ->where('lock_version', $active->lock_version)
            ->update([
                'ruleset_id' => $next->id,
                'lock_version' => $active->lock_version + 1,
                'activated_by' => $admin->id,
                'activated_at' => now(),
            ]);
        if ($switched !== 1) {
            throw new RulesetConflictException('The ruleset in force changed.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    private function insertRevision(GameRulesetRecord $parent, RulesetStatus $status, RulesetSource $source, array $payload, array $attributes): GameRulesetRecord
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $ruleset = GameRuleset::fromPayload($parent->schema_version, $attributes['public_rules_version'], $attributes['combat_rules_version'], $payload);

                return GameRulesetRecord::query()->create($attributes + [
                    'scope' => self::SCOPE,
                    'revision' => (int) GameRulesetRecord::query()->where('scope', self::SCOPE->value)->max('revision') + 1,
                    'schema_version' => $parent->schema_version,
                    'status' => $status,
                    'source' => $source,
                    'parent_id' => $parent->id,
                    'payload' => $ruleset->payload,
                    'checksum' => $ruleset->checksum(),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 2) {
                    throw new RulesetConflictException('Could not allocate a revision number.', 0, $e);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array{0: array<string, mixed>, 1: array{public_rules_version: string, combat_rules_version: string}}
     */
    private function apply(GameRulesetRecord $draft, array $changes): array
    {
        $payload = $draft->payload;
        $versions = [
            'public_rules_version' => $draft->public_rules_version,
            'combat_rules_version' => $draft->combat_rules_version,
        ];
        $errors = [];

        foreach ($changes as $path => $value) {
            $path = (string) $path;
            if (in_array($path, self::EDITABLE_VERSIONS, true)) {
                $versions[$path] = is_string($value) ? trim($value) : '';

                continue;
            }
            foreach (self::LOCKED_PREFIXES as $locked) {
                if ($path === $locked || str_starts_with($path, $locked.'.')) {
                    $errors[$path][] = __('admin.progression_locked');

                    continue 2;
                }
            }
            if (! Arr::has($payload, $path)) {
                $errors[$path][] = __('admin.rules_invalid');

                continue;
            }
            Arr::set($payload, $path, $value);
        }

        if ($errors !== []) {
            throw new RulesetRuleViolationException($errors);
        }

        return [$payload, $versions];
    }

    /**
     * @param  array{public_rules_version: string, combat_rules_version: string}  $versions
     * @param  array<array-key, mixed>  $payload
     */
    private function validated(int $schemaVersion, array $versions, array $payload): GameRuleset
    {
        try {
            return GameRuleset::fromPayload($schemaVersion, $versions['public_rules_version'], $versions['combat_rules_version'], $payload);
        } catch (InvalidGameRulesetException $e) {
            $errors = [];
            foreach ($e->errors as $message) {
                $field = trim((string) strstr($message, ':', true));
                $errors[$field !== '' ? $field : 'payload'][] = $message;
            }

            throw new RulesetRuleViolationException($errors);
        }
    }

    private function assertDraft(GameRulesetRecord $record): void
    {
        if ($record->status !== RulesetStatus::Draft) {
            throw new RulesetRuleViolationException(['draft' => [__('admin.rules_not_editable')]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function comparable(GameRulesetRecord $record): array
    {
        return $record->payload + [
            'public_rules_version' => $record->public_rules_version,
            'combat_rules_version' => $record->combat_rules_version,
        ];
    }

    private function playersCrossing(GameRulesetRecord $base, GameRulesetRecord $candidate, string $key, bool $gaining): int
    {
        $from = (int) data_get($base->payload, 'battle.'.$key);
        $to = (int) data_get($candidate->payload, 'battle.'.$key);
        if ($from === $to) {
            return 0;
        }

        // Gaining access: the minimum falls. Losing it: the minimum rises.
        [$low, $high] = $gaining ? [$to, $from] : [$from, $to];
        if (($gaining && $to >= $from) || (! $gaining && $to <= $from)) {
            return 0;
        }

        return PlayerProgress::query()->where('level', '>=', $low)->where('level', '<', $high)->count();
    }
}
