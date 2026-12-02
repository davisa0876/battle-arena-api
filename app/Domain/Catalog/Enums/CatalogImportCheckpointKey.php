<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Enums;

/**
 * Stable primary keys for catalog_import_checkpoints.
 */
enum CatalogImportCheckpointKey: string
{
    case CreaturesNational = 'creatures.national';
    case CombatLearnsets = 'combat.learnsets';
}
