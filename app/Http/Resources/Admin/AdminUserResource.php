<?php

namespace App\Http\Resources\Admin;

use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property AdminUser $resource */
class AdminUserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            'roles' => $this->resource->roles->map(fn (Role $role): string => $role->key)->values()->all(),
            // For UI affordances only; every route re-checks permissions server side.
            'permissions' => $this->resource->permissionKeys(),
        ];
    }
}
