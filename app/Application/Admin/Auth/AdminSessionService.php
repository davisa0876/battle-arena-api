<?php

namespace App\Application\Admin\Auth;

use App\Application\Admin\Audit\AuditLogger;
use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Two-step administrator sign-in. The password step only records a short-lived pending
 * state; the `admin` guard is logged in solely after MFA, so a pre-MFA session is
 * indistinguishable from an anonymous one to every privileged route.
 */
class AdminSessionService
{
    private const PENDING = 'admin.pending';

    private const AUTHENTICATED_AT = 'admin.authenticated_at';

    private const VERSION = 'admin.session_version';

    public function __construct(
        private readonly Auth $auth,
        private readonly Config $config,
        private readonly Hasher $hasher,
        private readonly MfaService $mfa,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Password step.
     *
     * @throws ValidationException with the same message for unknown, disabled and wrong-password cases
     */
    public function beginLogin(Request $request, string $email, string $password): AdminUser
    {
        $admin = AdminUser::query()->where('email', $email)->first();

        if ($admin === null) {
            // Do comparable hashing work so timing does not reveal which emails exist.
            $this->hasher->make($password);
        }

        if ($admin === null || ! $this->hasher->check($password, $admin->password) || ! $admin->is_active) {
            $this->audit->record(AdminAuditAction::Login, AdminAuditOutcome::Failure, target: $admin);

            throw ValidationException::withMessages(['email' => [__('admin.invalid_credentials')]]);
        }

        // Drops any previous identity and defeats session fixation.
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(self::PENDING, [
            'id' => $admin->id,
            'version' => $admin->session_version,
            'expires_at' => now()->addMinutes((int) $this->config->get('admin.mfa_pending_minutes'))->getTimestamp(),
        ]);

        $this->audit->record(AdminAuditAction::Login, AdminAuditOutcome::Success, $admin);

        return $admin;
    }

    /**
     * MFA step. Accepts a TOTP code, or a recovery code once enrolment is complete.
     *
     * @return array{admin: AdminUser, recovery_codes: list<string>|null}
     *
     * @throws ValidationException
     */
    public function completeMfa(Request $request, ?string $code, ?string $recoveryCode): array
    {
        $admin = $this->pendingAdmin($request);
        $enrolling = ! $admin->hasConfirmedMfa();

        $passed = match (true) {
            $code !== null => $this->mfa->verifyTotp($admin, $code),
            $recoveryCode !== null && ! $enrolling => $this->mfa->consumeRecoveryCode($admin, $recoveryCode),
            default => false,
        };

        if (! $passed) {
            $this->audit->record(AdminAuditAction::MfaVerify, AdminAuditOutcome::Failure, $admin);

            throw ValidationException::withMessages(['code' => [__('admin.invalid_mfa_code')]]);
        }

        $admin->refresh();
        $recoveryCodes = $enrolling ? $this->mfa->confirm($admin) : null;
        $admin->forceFill(['last_login_at' => now()])->save();

        $request->session()->forget(self::PENDING);
        $this->guard()->login($admin);
        $request->session()->regenerate();
        $request->session()->put(self::AUTHENTICATED_AT, now()->getTimestamp());
        $request->session()->put(self::VERSION, $admin->session_version);

        $this->audit->record(
            $enrolling ? AdminAuditAction::MfaEnrolled : AdminAuditAction::MfaVerify,
            AdminAuditOutcome::Success,
            $admin,
            changes: ['method' => $code !== null ? 'totp' : 'recovery'],
        );

        return ['admin' => $admin, 'recovery_codes' => $recoveryCodes];
    }

    /**
     * Returns the signed-in administrator, destroying the session if the account was
     * disabled or revoked, or the absolute lifetime elapsed.
     */
    public function currentAdmin(Request $request): ?AdminUser
    {
        $admin = $this->guard()->user();

        if (! $admin instanceof AdminUser) {
            return null;
        }

        $startedAt = (int) $request->session()->get(self::AUTHENTICATED_AT, 0);
        $maxAge = (int) $this->config->get('admin.absolute_lifetime_minutes') * 60;

        if (! $admin->is_active
            || $request->session()->get(self::VERSION) !== $admin->session_version
            || now()->getTimestamp() - $startedAt >= $maxAge) {
            $this->destroy($request);

            return null;
        }

        return $admin;
    }

    public function logout(Request $request, AdminUser $admin): void
    {
        $this->destroy($request);
        $this->audit->record(AdminAuditAction::Logout, AdminAuditOutcome::Success, $admin);
    }

    private function pendingAdmin(Request $request): AdminUser
    {
        $pending = $request->session()->get(self::PENDING);

        if (is_array($pending) && $pending['expires_at'] > now()->getTimestamp()) {
            $admin = AdminUser::query()->find($pending['id']);

            if ($admin !== null && $admin->is_active && $admin->session_version === $pending['version']) {
                return $admin;
            }
        }

        $request->session()->forget(self::PENDING);

        throw ValidationException::withMessages(['code' => [__('admin.mfa_expired')]]);
    }

    private function destroy(Request $request): void
    {
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function guard(): StatefulGuard
    {
        /** @var StatefulGuard $guard */
        $guard = $this->auth->guard('admin');

        return $guard;
    }
}
