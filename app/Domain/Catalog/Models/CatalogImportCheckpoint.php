<?php

namespace App\Domain\Catalog\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogImportCheckpoint extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_FAILED = 'failed';

    public const KEY_CREATURES_NATIONAL = 'creatures.national';

    public const KEY_COMBAT_LEARNSETS = 'combat.learnsets';

    protected $table = 'catalog_import_checkpoints';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'key',
        'status',
        'total_expected',
        'present_count',
        'missing_count',
        'last_batch_size',
        'last_batch_succeeded',
        'last_batch_failed',
        'last_error',
        'meta',
        'last_batch_at',
    ];

    protected function casts(): array
    {
        return [
            'total_expected' => 'integer',
            'present_count' => 'integer',
            'missing_count' => 'integer',
            'last_batch_size' => 'integer',
            'last_batch_succeeded' => 'integer',
            'last_batch_failed' => 'integer',
            'meta' => 'array',
            'last_batch_at' => 'datetime',
        ];
    }
}
