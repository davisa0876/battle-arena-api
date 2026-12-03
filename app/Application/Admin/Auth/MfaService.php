<?php

namespace App\Application\Admin\Auth;

use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Models\MfaRecoveryCode;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** TOTP enrolment and verification. Cryptography is delegated to the maintained Google2FA package. */
class MfaService
{
    private const RECOVERY_CODE_COUNT = 8;

    /** Accepted clock drift, in 30-second steps either side. */
    private const WINDOW = 1;

    public function __construct(
        private readonly Google2FA $totp,
        private readonly Config $config,
    ) {}

    /**
     * Returns the pending secret for an unconfirmed account, creating it on first use.
     *
     * @return array{secret: string, otpauth_uri: string}
     */
    public function enrollment(AdminUser $admin): array
    {
        $secret = $admin->mfa_secret;

        if ($secret === null) {
            $secret = $this->totp->generateSecretKey(32);
            $admin->forceFill(['mfa_secret' => $secret])->save();
        }

        return [
            'secret' => $secret,
            'otpauth_uri' => $this->totp->getQRCodeUrl(
                (string) $this->config->get('admin.mfa_issuer'),
                $admin->email,
                $secret,
            ),
        ];
    }

    /**
     * Verifies a TOTP code and burns its time step, so an observed code cannot be replayed.
     * The row lock serializes concurrent submissions of the same code.
     */
    public function verifyTotp(AdminUser $admin, string $code): bool
    {
        return DB::transaction(function () use ($admin, $code): bool {
            $locked = AdminUser::query()->lockForUpdate()->findOrFail($admin->id);

            if ($locked->mfa_secret === null) {
                return false;
            }

            // Passing a previous step (0 when none) makes the package return the matched step.
            $step = $this->totp->verifyKeyNewer(
                $locked->mfa_secret,
                $code,
                $locked->mfa_last_used_step ?? 0,
                self::WINDOW,
            );

            if (! is_int($step)) {
                return false;
            }

            $locked->forceFill(['mfa_last_used_step' => $step])->save();

            return true;
        });
    }

    /** Consumes a one-time recovery code. */
    public function consumeRecoveryCode(AdminUser $admin, string $code): bool
    {
        return MfaRecoveryCode::query()
            ->where('admin_user_id', $admin->id)
            ->where('code_hash', $this->hash($code))
            ->whereNull('used_at')
            ->update(['used_at' => now()]) === 1;
    }

    /**
     * Confirms enrolment and issues recovery codes. The plain codes are returned exactly once.
     *
     * @return list<string>
     */
    public function confirm(AdminUser $admin): array
    {
        return DB::transaction(function () use ($admin): array {
            $admin->forceFill(['mfa_confirmed_at' => now()])->save();
            $admin->recoveryCodes()->delete();

            $codes = [];
            for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
                $code = Str::lower(Str::random(10).'-'.Str::random(10));
                $admin->recoveryCodes()->create(['code_hash' => $this->hash($code)]);
                $codes[] = $code;
            }

            return $codes;
        });
    }

    /** Recovery codes carry ~100 random bits, so a keyed fast hash is sufficient and allows indexed lookup. */
    private function hash(string $code): string
    {
        return hash_hmac('sha256', Str::lower(trim($code)), (string) $this->config->get('app.key'));
    }
}
