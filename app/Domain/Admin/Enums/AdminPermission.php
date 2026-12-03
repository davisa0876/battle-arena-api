<?php

namespace App\Domain\Admin\Enums;

/** Named administrative permissions. Anything not granted is denied. */
enum AdminPermission: string
{
    case DashboardView = 'dashboard.view';
    case RulesView = 'rules.view';
    case RulesEdit = 'rules.edit';
    case RulesPublish = 'rules.publish';
    case CatalogView = 'catalog.view';
    case PlayersView = 'players.view';
    case PlayersSuspend = 'players.suspend';
    case AdminsManage = 'admins.manage';
    case AuditView = 'audit.view';
}
