<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Enums\CatalogImportCheckpointKey;
use App\Domain\Catalog\Enums\CatalogImportStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Resume state of one catalog import stream, keyed by {@see CatalogImportCheckpointKey}.
 */
class CatalogImportCheckpoint extends Model
{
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
            'status' => CatalogImportStatus::class,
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

    public function checkpointKey(): CatalogImportCheckpointKey
    {
        return CatalogImportCheckpointKey::from((string) $this->getKey());
    }
}
