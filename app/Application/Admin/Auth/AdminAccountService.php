<?php

namespace App\Application\Admin\Auth;

use App\Application\Admin\Audit\AuditLogger;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Privileged account lifecycle. Every change is audited and revokes live sessions where relevant. */
class AdminAccountService
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function create(string $name, string $email, string $password, AdminRole $role, ?AdminUser $actor = null): AdminUser
    {
        return DB::transaction(function () use ($name, $email, $password, $role, $actor): AdminUser {
            $admin = AdminUser::query()->create([
                'name' => $name,
                'email' => Str::lower(trim($email)),
                'password' => $password,
            ]);
            $admin->roles()->attach($this->roleId($role));

            $this->audit->record(AdminAuditAction::AccountCreated, AdminAuditOutcome::Success, $actor, $admin, ['role' => $role->value]);

            return $admin;
        });
    }

    /** @throws LastSuperAdminException */
    public function disable(AdminUser $admin, ?AdminUser $actor = null): void
    {
        DB::transaction(function () use ($admin, $actor): void {
            $this->assertNotLastSuperAdmin($admin);
            $this->revokeSessions($admin, ['is_active' => false]);
            $this->audit->record(AdminAuditAction::AccountDisabled, AdminAuditOutcome::Success, $actor, $admin);
        });
    }

    /** @throws LastSuperAdminException */
    public function removeRole(AdminUser $admin, AdminRole $role, ?AdminUser $actor = null): void
    {
        DB::transaction(function () use ($admin, $role, $actor): void {
            if ($role === AdminRole::SuperAdmin) {
                $this->assertNotLastSuperAdmin($admin);
            }

            $admin->roles()->detach($this->roleId($role));
            $this->revokeSessions($admin);
            $this->audit->record(AdminAuditAction::RoleRemoved, AdminAuditOutcome::Success, $actor, $admin, ['role' => $role->value]);
        });
    }

    /** Lost-device procedure: the next sign-in must enrol a new authenticator. */
    public function resetMfa(AdminUser $admin, ?AdminUser $actor = null): void
    {
        DB::transaction(function () use ($admin, $actor): void {
            $admin->recoveryCodes()->delete();
            $this->revokeSessions($admin, ['mfa_secret' => null, 'mfa_confirmed_at' => null, 'mfa_last_used_step' => null]);
            $this->audit->record(AdminAuditAction::MfaReset, AdminAuditOutcome::Success, $actor, $admin);
        });
    }

    private function roleId(AdminRole $role): int
    {
        return (int) Role::query()->where('key', $role->value)->firstOrFail()->getKey();
    }

    /** @param  array<string, mixed>  $attributes */
    private function revokeSessions(AdminUser $admin, array $attributes = []): void
    {
        $admin->forceFill($attributes + ['session_version' => $admin->session_version + 1])->save();
    }

    /** Locks the active super admins so two concurrent removals cannot both succeed. */
    private function assertNotLastSuperAdmin(AdminUser $admin): void
    {
        $ids = AdminUser::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('key', AdminRole::SuperAdmin->value))
            ->lockForUpdate()
            ->pluck('id');

        if ($ids->count() === 1 && $ids->contains($admin->id)) {
            throw new LastSuperAdminException((string) __('admin.last_super_admin'));
        }
    }
}
