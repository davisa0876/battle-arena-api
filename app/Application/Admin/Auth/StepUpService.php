<?php

namespace App\Application\Admin\Auth;

use App\Application\Admin\Audit\AuditLogger;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Validation\ValidationException;

/**
 * Fresh second-factor proof for sensitive operations (publication, rollback). A TOTP code is
 * single use, so the code that signed the session in cannot be replayed here.
 */
class StepUpService
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws ValidationException on a wrong or already used code
     */
    public function require(AdminUser $admin, string $code, string $operation): void
    {
        if ($this->mfa->verifyTotp($admin, $code)) {
            return;
        }

        $this->audit->record(AdminAuditAction::StepUpFailed, AdminAuditOutcome::Failure, $admin, changes: ['operation' => $operation]);

        throw ValidationException::withMessages(['code' => [__('admin.step_up_failed')]]);
    }
}
