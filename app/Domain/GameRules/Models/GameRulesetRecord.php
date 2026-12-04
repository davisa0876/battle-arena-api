<?php

namespace App\Domain\GameRules\Models;

use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Enums\RulesetSource;
use App\Domain\GameRules\Enums\RulesetStatus;
use App\Domain\GameRules\GameRuleset;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Persisted ruleset revision. Once published, its content never changes and it is never deleted;
 * the only later transition is published to retired. Database triggers enforce the same rule for
 * writes that bypass this model.
 *
 * @property RulesetScope $scope
 * @property RulesetStatus $status
 * @property RulesetSource $source
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $created_at
 */
class GameRulesetRecord extends Model
{
    protected $table = 'game_rulesets';

    protected $fillable = [
        'scope', 'revision', 'schema_version', 'public_rules_version', 'combat_rules_version', 'status',
        'source', 'parent_id', 'payload', 'checksum', 'change_reason', 'created_by', 'published_by',
        'published_at', 'retired_at',
    ];

    protected static function booted(): void
    {
        static::updating(static function (self $record): void {
            $original = $record->getRawOriginal('status');
            if ($original === RulesetStatus::Draft->value) {
                return;
            }

            $retiring = $original === RulesetStatus::Published->value && $record->status === RulesetStatus::Retired;
            if (! $retiring || array_diff(array_keys($record->getDirty()), ['status', 'retired_at', 'updated_at']) !== []) {
                throw new LogicException('Published game rulesets are immutable.');
            }
        });

        static::deleting(static function (self $record): void {
            if ($record->getRawOriginal('status') !== RulesetStatus::Draft->value) {
                throw new LogicException('Published game rulesets cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'scope' => RulesetScope::class,
            'status' => RulesetStatus::class,
            'source' => RulesetSource::class,
            'revision' => 'integer',
            'schema_version' => 'integer',
            'published_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * The stock `array` cast would store 1.0 as 1 and read it back as an integer.
     *
     * @return Attribute<array<array-key, mixed>, array<array-key, mixed>>
     */
    protected function payload(): Attribute
    {
        return Attribute::make(
            get: static fn (string $value): array => (array) json_decode($value, true, 32, JSON_THROW_ON_ERROR),
            set: static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        );
    }

    public function toRuleset(): GameRuleset
    {
        return GameRuleset::fromPayload(
            $this->schema_version,
            $this->public_rules_version,
            $this->combat_rules_version,
            $this->payload,
        );
    }
}
