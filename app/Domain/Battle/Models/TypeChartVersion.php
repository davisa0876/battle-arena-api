<?php

namespace App\Domain\Battle\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A sealed type chart. Its `type_effectiveness` rows (same name in `ruleset`) can no longer be
 * inserted, changed or deleted, and neither can this record; database triggers enforce both.
 */
class TypeChartVersion extends Model
{
    /** Reserved chart without rows: every multiplier is 1.0. */
    public const NEUTRAL = 'neutral';

    public $timestamps = false;

    protected $fillable = [
        'version',
        'checksum',
        'row_count',
        'sealed_at',
    ];

    /**
     * The chart a match started under `$rulesVersion` is pinned to: that version once it is sealed,
     * otherwise the neutral chart (no rows, every multiplier 1.0).
     */
    public static function pinFor(string $rulesVersion): string
    {
        return static::query()->where('version', $rulesVersion)->exists() ? $rulesVersion : self::NEUTRAL;
    }

    protected function casts(): array
    {
        return [
            'row_count' => 'integer',
            'sealed_at' => 'datetime',
        ];
    }
}
