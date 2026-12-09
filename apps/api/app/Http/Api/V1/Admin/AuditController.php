<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\SystemText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class AuditController extends Controller
{
    use RequiresPermission;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAuditView);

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
            // Whole days in Kinshasa time: "to 2 December" used to stop at
            // midnight on the 1st (audit AP-12).
            ->when(isset($validated['from']), fn ($q) => $q->where('created_at', '>=', self::dayStart((string) $validated['from'])))
            ->when(isset($validated['to']), fn ($q) => $q->where('created_at', '<', self::dayStart((string) $validated['to'])->addDay()))
            ->with('actor')
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 50), 100));

        $subjects = self::subjects($logs->getCollection());

        $logs->setCollection($logs->getCollection()->map(fn (AuditLog $log): array => [
            'id' => $log->public_id,
            'action' => $log->action,
            'actor' => $log->actor?->name ?? 'System',
            // Denormalised at write time, so the trail stays readable after a
            // role is revoked.
            'actor_role' => $log->actor_role,
            'subject_type' => $log->subject_type === null ? null : class_basename($log->subject_type),
            // Which record, not only what kind (audit NF-139): "who suspended
            // this restaurant" needs the restaurant's name.
            'subject_id' => $subjects[$log->subject_type.'#'.$log->subject_id]['id'] ?? null,
            'subject_label' => $subjects[$log->subject_type.'#'.$log->subject_id]['label'] ?? null,
            'reason' => SystemText::render($log->reason),
            'before' => $log->before,
            'after' => $log->after,
            'ip_address' => $log->ip_address,
            'created_at' => $log->created_at->toIso8601String(),
        ]));

        return ApiResponse::paginated($logs);
    }

    private static function dayStart(string $date): Carbon
    {
        // The default city's day (audit G-117).
        return Carbon::parse(substr($date, 0, 10), app(CityDirectory::class)->timezone(null))->startOfDay()->utc();
    }

    /**
     * The public id and a readable name for each record on this page, loaded
     * one query per kind of record.
     *
     * @param  Collection<int, AuditLog>  $logs
     * @return array<string, array{id: ?string, label: ?string}>
     */
    private static function subjects(Collection $logs): array
    {
        $found = [];

        foreach ($logs->whereNotNull('subject_type')->groupBy('subject_type') as $type => $group) {
            if (! class_exists($type) || ! is_subclass_of($type, Model::class)) {
                continue;
            }

            /** @var class-string<Model> $type */
            $models = $type::query()->whereKey($group->pluck('subject_id')->filter()->unique()->all())->get();

            foreach ($models as $model) {
                $label = $model->getAttribute('name')
                    ?? $model->getAttribute('reference')
                    ?? $model->getAttribute('title');

                if ($label === null && method_exists($model, 'order')) {
                    $label = $model->getAttribute('order')?->getAttribute('reference');
                }
                if ($label === null && method_exists($model, 'user')) {
                    $label = $model->getAttribute('user')?->getAttribute('name');
                }

                $found[$type.'#'.$model->getKey()] = [
                    'id' => $model->getAttribute('public_id'),
                    'label' => is_scalar($label) ? (string) $label : null,
                ];
            }
        }

        return $found;
    }
}
