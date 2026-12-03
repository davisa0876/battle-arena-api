<?php

namespace App\Console\Commands;

use App\Application\Admin\Auth\AdminAccountService;
use App\Domain\Admin\Enums\AdminRole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class AdminCreateCommand extends Command
{
    protected $signature = 'admin:create {email} {--name=} {--role=super_admin}';

    protected $description = 'Create an administrator; the password is prompted interactively';

    public function handle(AdminAccountService $accounts): int
    {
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
}
