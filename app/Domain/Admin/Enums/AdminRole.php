<?php

namespace App\Domain\Admin\Enums;

/** Initial role set (spec 7.3). Player access for Support is deliberately not granted by default. */
enum AdminRole: string
{
    case SuperAdmin = 'super_admin';
    case GameDesigner = 'game_designer';
    case Support = 'support';

    /** @return list<AdminPermission> */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::SuperAdmin => AdminPermission::cases(),
            self::GameDesigner => [
                AdminPermission::DashboardView,
                AdminPermission::RulesView,
                AdminPermission::RulesEdit,
                AdminPermission::CatalogView,
            ],
            self::Support => [
                AdminPermission::DashboardView,
                AdminPermission::CatalogView,
            ],
        };
    }
}
