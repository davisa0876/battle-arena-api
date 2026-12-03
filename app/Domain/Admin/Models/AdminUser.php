<?php

namespace App\Domain\Admin\Models;

use App\Domain\Admin\Enums\AdminPermission;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;

/**
 * Administrator identity. Intentionally unrelated to the player {@see User}:
 * matching email addresses grant nothing.
 *
 * `session_version` is bumped to revoke every live session of an account.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property bool $is_active
 * @property int $session_version
 * @property string|null $mfa_secret
 * @property Carbon|null $mfa_confirmed_at
 * @property int|null $mfa_last_used_step
 */
class AdminUser extends Authenticatable
{
    protected $table = 'admin_users';

    /** No "remember me" for administrators. */
    protected $rememberTokenName = '';

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'mfa_secret', 'mfa_last_used_step', 'session_version'];

    protected $attributes = ['is_active' => true, 'session_version' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'session_version' => 'integer',
            'mfa_secret' => 'encrypted',
            'mfa_confirmed_at' => 'datetime',
            'mfa_last_used_step' => 'integer',
            'last_login_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'admin_role_user', 'admin_user_id', 'admin_role_id');
    }

    /** @return HasMany<MfaRecoveryCode, $this> */
    public function recoveryCodes(): HasMany
    {
        return $this->hasMany(MfaRecoveryCode::class);
    }

    public function hasConfirmedMfa(): bool
    {
        return $this->mfa_confirmed_at !== null;
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return array_values(Permission::query()
            ->whereHas('roles.admins', fn ($query) => $query->whereKey($this->id))
            ->orderBy('key')
            ->pluck('key')
            ->map(fn (mixed $key): string => (string) $key)
            ->all());
    }

    public function hasPermission(AdminPermission $permission): bool
    {
        return in_array($permission->value, $this->permissionKeys(), true);
    }
}
