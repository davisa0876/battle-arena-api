<?php

namespace App\Domain\Admin\Enums;

enum AdminAuditOutcome: string
{
    case Success = 'success';
    case Failure = 'failure';
}
