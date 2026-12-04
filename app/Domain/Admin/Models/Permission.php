<?php

namespace App\Domain\Admin\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** @property string $key */
class Permission extends Model
{
    protected $table = 'admin_permissions';

    protected $fillable = ['key'];

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'admin_permission_role', 'admin_permission_id', 'admin_role_id');
    }
}
