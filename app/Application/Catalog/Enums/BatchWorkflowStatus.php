<?php

declare(strict_types=1);

namespace App\Application\Catalog\Enums;

/**
 * Machine-readable status line for GitHub Actions batch loops (BA_STATUS=…).
 */
enum BatchWorkflowStatus: string
{
    case Continue = 'continue';
    case Complete = 'complete';
    case Failed = 'failed';

    public function toBaStatusLine(): string
    {
        return 'BA_STATUS='.strtoupper($this->value);
    }
}
