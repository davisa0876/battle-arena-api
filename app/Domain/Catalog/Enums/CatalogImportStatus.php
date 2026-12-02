<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Enums;

/**
 * Persisted checkpoint status for production catalog bootstrap.
 */
enum CatalogImportStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Complete = 'complete';
    case Failed = 'failed';
}
