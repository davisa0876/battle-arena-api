<?php

namespace App\Console\Commands;

use App\Application\Admin\Auth\AdminAccountService;
use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class AdminCreateCommand extends Command
{
    protected $signature = 'admin:create {email} {--name=} {--role=super_admin} {--password-hash= : Bootstrap the first super admin where no prompt exists (AWS Lambda)}';

    protected $description = 'Create an administrator; the password is prompted, never passed in clear text';

    public function handle(AdminAccountService $accounts): int
    {
        if (is_string($this->option('password-hash'))) {
            return $this->bootstrap($accounts, $this->option('password-hash'));
        }

        if (! $this->input->isInteractive()) {
            $this->error('admin:create must run interactively so the password is never passed as an argument.');

            return self::FAILURE;
        }

        $role = AdminRole::tryFrom((string) $this->option('role'));
        if ($role === null) {
            $this->error('Unknown role. Use one of: '.implode(', ', array_column(AdminRole::cases(), 'value')));

            return self::FAILURE;
        }

        $email = mb_strtolower(trim((string) $this->argument('email')));
        $password = (string) $this->secret('Password');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'email' => ['required', 'email', 'max:255', 'unique:admin_users,email'],
                'password' => ['required', 'string', 'min:'.(int) config('admin.password_min_length'), 'max:255', 'confirmed'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $accounts->create((string) ($this->option('name') ?: $email), $email, $password, $role);
        $this->info('Administrator created. MFA enrolment is required at first sign-in.');

        return self::SUCCESS;
    }

    /**
     * First administrator only: the operator hashes the password on their own machine, so the clear
     * text never reaches AWS. Once any administrator exists this path is closed.
     */
    private function bootstrap(AdminAccountService $accounts, string $hash): int
    {
        if ($this->option('role') !== AdminRole::SuperAdmin->value || AdminUser::query()->exists()) {
            $this->error('--password-hash only creates the first super_admin of an empty installation.');

            return self::FAILURE;
        }

        $info = password_get_info($hash);
        if ($info['algoName'] !== 'bcrypt' || ($info['options']['cost'] ?? null) !== (int) config('hashing.bcrypt.rounds')) {
            $this->error('--password-hash must be a bcrypt hash with cost '.(int) config('hashing.bcrypt.rounds').'.');

            return self::FAILURE;
        }

        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->fails()) {
            $this->error('A valid e-mail address is required.');

            return self::FAILURE;
        }

        $accounts->create((string) ($this->option('name') ?: $email), $email, $hash, AdminRole::SuperAdmin);
        $this->info('First administrator created. Sign in now to enrol MFA.');

        return self::SUCCESS;
    }
}
