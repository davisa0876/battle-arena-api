<?php

namespace App\Domain\Admin\Models;

use App\Domain\Admin\Enums\AdminAuditAction;
use App\Domain\Admin\Enums\AdminAuditOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only administrative audit event.
 *
 * @property AdminAuditAction $action
 * @property AdminAuditOutcome $outcome
 * @property CarbonImmutable|null $created_at
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'admin_audit_logs';

    protected $fillable = [
        'event_id', 'actor_admin_id', 'action', 'outcome', 'target_type', 'target_id', 'changes', 'reason', 'ip',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'action' => AdminAuditAction::class,
            'outcome' => AdminAuditOutcome::class,
            'changes' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Audit entries are append-only.'));
        static::deleting(static fn () => throw new LogicException('Audit entries are append-only.'));
    }
}
