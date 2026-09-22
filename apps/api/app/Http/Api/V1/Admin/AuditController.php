<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuditController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermissionTo(Permission::AdminAuditView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $validated = $request->validate([
            'action' => ['nullable', 'string', 'max:120'],
            'actor' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = AuditLog::query()
            ->when(isset($validated['action']), fn ($q) => $q->where('action', 'like', $validated['action'].'%'))
            ->when(isset($validated['actor']), fn ($q) => $q->whereHas(
                'actor', fn ($a) => $a->where('name', 'ilike', '%'.$validated['actor'].'%')
            ))
            ->when(isset($validated['from']), fn ($q) => $q->where('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn ($q) => $q->where('created_at', '<=', $validated['to']))
            ->with('actor')
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 50), 100));

        $logs->setCollection($logs->getCollection()->map(fn (AuditLog $log): array => [
            'id' => $log->public_id,
            'action' => $log->action,
            'actor' => $log->actor?->name ?? 'System',
            // Denormalised at write time, so the trail stays readable after a
            // role is revoked.
            'actor_role' => $log->actor_role,
            'subject_type' => $log->subject_type === null ? null : class_basename($log->subject_type),
            'reason' => $log->reason,
            'before' => $log->before,
            'after' => $log->after,
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at->toIso8601String(),
        ]));

        return ApiResponse::paginated($logs);
    }
}
