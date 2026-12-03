<?php

namespace App\Http\Middleware\Admin;

use App\Application\Admin\Audit\AuditLogger;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Models\AdminUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Route usage: `admin.permission:rules.view`. Must run after {@see EnsureAdminAuthenticated}. */
class EnsureAdminPermission
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        // An unknown permission name is a programming error and fails loudly.
        $required = AdminPermission::from($permission);
        $admin = $request->user();
        $admin = $admin instanceof AdminUser ? $admin : null;

        if ($admin === null || ! $admin->hasPermission($required)) {
            $this->audit->record(
                AdminAuditAction::PermissionDenied,
                AdminAuditOutcome::Failure,
                $admin,
                changes: ['permission' => $required->value],
            );

            throw new AccessDeniedHttpException((string) __('admin.forbidden'));
        }

        return $next($request);
    }
}
