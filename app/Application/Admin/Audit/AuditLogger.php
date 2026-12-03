<?php

namespace App\Application\Admin\Audit;

use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuditLogger
{
    /** Key fragments whose values must never reach the audit trail. */
    private const SENSITIVE = ['password', 'secret', 'token', 'code', 'otpauth', 'cookie'];

    private const REDACTED = '[redacted]';

    /**
     * @param  array<array-key, mixed>  $changes  sanitized recursively before storage
     */
    public function record(
        AdminAuditAction $action,
        AdminAuditOutcome $outcome,
        ?AdminUser $actor = null,
        ?AdminUser $target = null,
        array $changes = [],
        ?string $reason = null,
    ): AuditLog {
        $request = app(Request::class);

        return AuditLog::query()->create([
            'event_id' => (string) Str::uuid(),
            'actor_admin_id' => $actor?->id,
            'action' => $action,
            'outcome' => $outcome,
            'target_type' => $target === null ? null : 'admin_user',
            'target_id' => $target === null ? null : (string) $target->id,
            'changes' => $changes === [] ? null : $this->redact($changes),
            'reason' => $reason,
            'ip' => $request->ip(),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && Str::contains(Str::lower($key), self::SENSITIVE)) {
                $values[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }
}
