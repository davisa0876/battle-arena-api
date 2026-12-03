<?php

namespace App\Console\Commands;

use App\Application\Admin\Auth\AdminAccountService;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Console\Command;

class AdminResetMfaCommand extends Command
{
    protected $signature = 'admin:reset-mfa {email}';

    protected $description = 'Lost-device recovery: clear MFA and revoke sessions';

    public function handle(AdminAccountService $accounts): int
    {
        $admin = AdminUser::query()->where('email', mb_strtolower((string) $this->argument('email')))->first();

        if ($admin === null) {
            $this->error('Administrator not found.');

            return self::FAILURE;
        }

        if (! $this->confirm('Reset MFA for this administrator? Verify their identity out of band first.')) {
            return self::FAILURE;
        }

        $accounts->resetMfa($admin);
        $this->info('MFA reset. Enrolment is required at next sign-in.');

        return self::SUCCESS;
    }
}
