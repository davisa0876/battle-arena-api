<?php

namespace App\Domain\Admin\Enums;

enum AdminAuditAction: string
{
    case Login = 'auth.login';
    case MfaEnrolled = 'auth.mfa_enrolled';
    case MfaVerify = 'auth.mfa_verify';
    case Logout = 'auth.logout';
    case PermissionDenied = 'auth.permission_denied';
    case AccountCreated = 'admin.created';
    case AccountDisabled = 'admin.disabled';
    case MfaReset = 'admin.mfa_reset';
    case RoleRemoved = 'admin.role_removed';
    case RulesetBaselinePublished = 'rules.baseline_published';
    case RulesDraftCreated = 'rules.draft_created';
    case RulesDraftUpdated = 'rules.draft_updated';
    case RulesPublished = 'rules.published';
    case RulesRolledBack = 'rules.rolled_back';
    case StepUpFailed = 'auth.step_up_failed';
}
