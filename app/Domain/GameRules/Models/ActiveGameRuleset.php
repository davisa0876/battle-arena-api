<?php

namespace App\Domain\GameRules\Models;

use App\Domain\GameRules\Enums\RulesetScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The single pointer to the ruleset in force for a scope. `lock_version` guards concurrent publication. */
class ActiveGameRuleset extends Model
{
    protected $table = 'game_ruleset_active';

    protected $primaryKey = 'scope';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['scope', 'ruleset_id', 'lock_version', 'activated_by', 'activated_at'];

    protected function casts(): array
    {
        return [
            'ruleset_id' => 'integer',
            'lock_version' => 'integer',
            'activated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GameRulesetRecord, $this> */
    public function ruleset(): BelongsTo
    {
        return $this->belongsTo(GameRulesetRecord::class, 'ruleset_id');
    }

    public static function forScope(RulesetScope $scope): ?self
    {
        return static::query()->find($scope->value);
    }
}
