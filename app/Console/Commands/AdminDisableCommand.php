<?php

namespace App\Console\Commands;

use App\Application\Admin\Auth\AdminAccountService;
use App\Application\Admin\Auth\LastSuperAdminException;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Console\Command;

class AdminDisableCommand extends Command
{
    protected $signature = 'admin:disable {email}';

    protected $description = 'Disable an administrator and revoke their sessions';

    public function handle(AdminAccountService $accounts): int
    {
        $admin = AdminUser::query()->where('email', mb_strtolower((string) $this->argument('email')))->first();

        if ($admin === null) {
            $this->error('Administrator not found.');

            return self::FAILURE;
        }

        try {
            $accounts->disable($admin);
        } catch (LastSuperAdminException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Administrator disabled.');

        return self::SUCCESS;
    }
}
