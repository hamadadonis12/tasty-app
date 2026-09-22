<?php

declare(strict_types=1);

namespace App\Application\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes the audit trail.
 *
 * Call this inside the same transaction as the change it records, so an
 * un-audited intervention is not representable: if the audit write fails the
 * intervention rolls back with it.
 */
final class AuditLogger
{
    public function record(
        string $action,
        ?Model $subject = null,
        ?User $actor = null,
        ?string $reason = null,
        ?array $before = null,
        ?array $after = null,
    ): AuditLog {
        $actor ??= auth()->user();

        return AuditLog::create([
            'actor_id' => $actor?->id,
            // Denormalised so the trail stays readable after a role is revoked.
            'actor_role' => $actor?->primaryRole()?->value,
            'action' => $action,
            'subject_type' => $subject === null ? null : $subject::class,
            'subject_id' => $subject?->getKey(),
            'reason' => $reason,
            'before' => $before,
            'after' => $after,
            'ip_address' => request()?->ip(),
        ]);
    }
}
