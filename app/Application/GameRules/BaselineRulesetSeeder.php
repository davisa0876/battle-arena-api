<?php

namespace App\Application\GameRules;

use App\Application\Admin\Audit\AuditLogger;
use App\Application\GameRules\Enums\BaselineSeedStatus;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Enums\RulesetSource;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\GameRuleset;
use App\Domain\GameRules\Models\ActiveGameRuleset;
use App\Domain\GameRules\Models\GameRulesetRecord;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Stores the effective `config/game.php` gameplay values as revision 1 and activates it.
 *
 * Safe to repeat: an existing active pointer is never moved or overwritten. Only the two ruleset
 * tables and the audit log are written; players, XP, levels and battles are never touched.
 */
class BaselineRulesetSeeder
{
    private const REASON = 'Initial baseline captured from application configuration.';

    public function __construct(
        private readonly Config $config,
        private readonly DatabaseManager $db,
        private readonly ActiveRulesetReader $reader,
        private readonly AuditLogger $audit,
    ) {}

    public function fromConfig(): GameRuleset
    {
        return GameRuleset::fromGameConfig((array) $this->config->get('game'));
    }

    public function seed(RulesetScope $scope = RulesetScope::BattleArena): BaselineSeedResult
    {
        $ruleset = $this->fromConfig();

        try {
            return $this->db->connection()->transaction(
                fn (): BaselineSeedResult => $this->compare($ruleset, $scope) ?? $this->create($ruleset, $scope)
            );
        } catch (UniqueConstraintViolationException $e) {
            // Another process seeded between our read and insert; report what it activated.
            return $this->compare($ruleset, $scope) ?? throw $e;
        }
    }

    /** Read-only. Null when nothing is active yet. */
    public function compare(GameRuleset $ruleset, RulesetScope $scope = RulesetScope::BattleArena): ?BaselineSeedResult
    {
        $record = $this->reader->record($scope);
        if ($record === null) {
            return null;
        }

        $same = $this->reader->verified($record)->checksum() === $ruleset->checksum();

        return new BaselineSeedResult($same ? BaselineSeedStatus::AlreadyActive : BaselineSeedStatus::DiffersFromConfig, $record);
    }

    private function create(GameRuleset $ruleset, RulesetScope $scope): BaselineSeedResult
    {
        if (GameRulesetRecord::query()->where('scope', $scope->value)->exists()) {
            throw new RuntimeException('Rulesets exist without an active pointer; refusing to guess which one is in force.');
        }

        $record = GameRulesetRecord::query()->create([
            'scope' => $scope,
            'revision' => 1,
            'schema_version' => $ruleset->schemaVersion,
            'public_rules_version' => $ruleset->publicRulesVersion,
            'combat_rules_version' => $ruleset->combatRulesVersion,
            'status' => RulesetStatus::Published,
            'source' => RulesetSource::Baseline,
            'payload' => $ruleset->payload,
            'checksum' => $ruleset->checksum(),
            'change_reason' => self::REASON,
            'published_at' => now(),
        ]);

        ActiveGameRuleset::query()->create([
            'scope' => $scope->value,
            'ruleset_id' => $record->id,
            'lock_version' => 1,
            'activated_at' => now(),
        ]);

        $this->audit->record(
            AdminAuditAction::RulesetBaselinePublished,
            AdminAuditOutcome::Success,
            changes: [
                'scope' => $scope->value,
                'revision' => $record->revision,
                'public_rules_version' => $record->public_rules_version,
                'combat_rules_version' => $record->combat_rules_version,
                'checksum' => $record->checksum,
            ],
            reason: self::REASON,
        );

        return new BaselineSeedResult(BaselineSeedStatus::Created, $record);
    }
}
