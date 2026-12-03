<?php

namespace App\Domain\Admin\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** @property string $key */
class Role extends Model
{
    protected $table = 'admin_roles';

    protected $fillable = ['key'];

    /** @return BelongsToMany<AdminUser, $this> */
    public function admins(): BelongsToMany
    {
        return $this->belongsToMany(AdminUser::class, 'admin_role_user', 'admin_role_id', 'admin_user_id');
    }
}
