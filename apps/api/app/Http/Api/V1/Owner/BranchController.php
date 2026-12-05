<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Application\Customers\CatalogueCache;
use App\Application\Reporting\BranchDashboard;
use App\Application\Restaurants\BranchSchedule;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Resources\BranchResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BranchController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly RestaurantAccess $access,
        private readonly BranchSchedule $schedule,
        private readonly AuditLogger $audit,
    ) {}

    public function dashboard(Request $request, string $branch): JsonResponse
    {
        if ($branch === 'all') {
            $this->authorizeAggregate($request, Permission::OwnerBranchView);
            $branches = $this->access->branchesFor($this->user($request));
        } else {
            $branches = collect([$this->authorizedBranchFor($request, $branch, 'view')]);
        }

        $data = [
            'scope' => $branch,
            // Aggregate scope is reporting only; the portal hides edit
            // controls and the write endpoints refuse it regardless.
            'read_only' => $branch === 'all',
            ...app(BranchDashboard::class)->for($branches),
        ];

        /*
         * Money is for those allowed to see reports (audit OP-06). Kitchen
         * staff saw today's revenue on the dashboard.
         */
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerReportView->value)) {
            $data['revenue_today_centimes'] = null;
            $data['revenue_today_by_currency'] = null;
        }

        return ApiResponse::data($data);
    }

    public function hours(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'view');

        return ApiResponse::data([
            'timezone' => $model->timezone,
            'is_open' => $this->schedule->isOpen($model),
            'next_opening_at' => $this->schedule->nextOpeningAt($model)?->toIso8601String(),
            // Busy mode (audit G-131), shown beside the closures.
            'preparation_minutes' => $model->preparation_minutes,
            'busy' => $model->isBusy() ? [
                'extra_minutes' => (int) $model->getAttribute('busy_extra_minutes'),
                'until' => $model->getAttribute('busy_until')?->toIso8601String(),
            ] : null,
            'hours' => $model->hours()->orderBy('weekday')->orderBy('opens_at')->get()
                ->map(fn (BranchHour $h): array => [
                    'weekday' => $h->weekday,
                    'opens_at' => substr((string) $h->opens_at, 0, 5),
                    'closes_at' => substr((string) $h->closes_at, 0, 5),
                ])->values()->all(),
            'closures' => $model->closures()->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->get()->map(fn (Model $c): array => self::closurePayload($c))->values()->all(),
        ]);
    }

    /**
     * @return array{id: string, starts_at: string, ends_at: string|null, reason: string|null, active: bool}
     */
    private static function closurePayload(Model $c): array
    {
        assert($c instanceof BranchClosure);

        return [
            'id' => $c->public_id,
            'starts_at' => $c->starts_at->toIso8601String(),
            'ends_at' => $c->ends_at?->toIso8601String(),
            'reason' => $c->reason,
            // In force right now (the portal offers "Reopen" for these).
            'active' => $c->starts_at->lte(now()) && ($c->ends_at === null || $c->ends_at->gt(now())),
        ];
    }

    /**
     * Replace the weekly schedule.
     *
     * Whole-week replacement rather than per-row edits: a schedule is read as
     * one thing, and partial updates make it possible to leave a branch in a
     * state nobody intended - open Tuesday under the old hours and Wednesday
     * under the new.
     */
    public function updateHours(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'hours' => ['present', 'array', 'max:50'],
            'hours.*.weekday' => ['required', 'integer', 'between:0,6'],
            'hours.*.opens_at' => ['required', 'date_format:H:i'],
            'hours.*.closes_at' => ['required', 'date_format:H:i'],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');

        $this->assertNoOverlaps($validated['hours']);
        $before = $model->hours()->get(['weekday', 'opens_at', 'closes_at'])->toArray();

        DB::transaction(function () use ($model, $validated): void {
            $model->hours()->delete();

            foreach ($validated['hours'] as $row) {
                BranchHour::create([
                    'branch_id' => $model->id,
                    'weekday' => $row['weekday'],
                    'opens_at' => $row['opens_at'].':00',
                    'closes_at' => $row['closes_at'].':00',
                ]);
            }
        });

        $this->audit->record('branch.hours_changed', $model, $this->user($request), before: ['hours' => $before], after: ['hours' => $validated['hours']]);

        return $this->hours($request, $branch);
    }

    /**
     * Two shifts on the same day that overlap, or a shift whose opening and
     * closing times are equal (which the schedule would read as 24 hours).
     *
     * @param  array<int, array{weekday: int, opens_at: string, closes_at: string}>  $rows
     */
    private function assertNoOverlaps(array $rows): void
    {
        $byDay = [];

        foreach ($rows as $row) {
            if ($row['opens_at'] === $row['closes_at']) {
                throw ValidationException::withMessages([
                    'hours' => [__('Opening and closing times cannot be the same.')],
                ]);
            }

            [$oh, $om] = array_map('intval', explode(':', $row['opens_at']));
            [$ch, $cm] = array_map('intval', explode(':', $row['closes_at']));
            $start = $oh * 60 + $om;
            $end = $ch * 60 + $cm;
            $byDay[(int) $row['weekday']][] = [$start, $end > $start ? $end : 1440];
        }

        foreach ($byDay as $spans) {
            usort($spans, fn ($a, $b) => $a[0] <=> $b[0]);

            for ($i = 1; $i < count($spans); $i++) {
                if ($spans[$i][0] < $spans[$i - 1][1]) {
                    throw ValidationException::withMessages([
                        'hours' => [__('Two shifts on the same day overlap.')],
                    ]);
                }
            }
        }
    }

    /**
     * Close the branch for a while.
     *
     * The portal sends a duration in minutes ("close for 30 minutes"); other
     * callers may send an explicit end. Times without a zone are read in the
     * branch's own time zone, not the server's (audit G-138, G-163).
     */
    public function closure(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'starts_at' => ['nullable', 'date'],
            'minutes' => ['nullable', 'integer', 'between:5,10080'],
            // Null (with no minutes) means closed until someone reopens it.
            'ends_at' => ['nullable', 'date', 'prohibits:minutes'],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');
        $zone = $model->timezone ?: app(CityDirectory::class)->timezone((int) $model->city_id);

        $startsAt = isset($validated['starts_at']) ? CarbonImmutable::parse($validated['starts_at'], $zone) : CarbonImmutable::now();
        $endsAt = match (true) {
            isset($validated['minutes']) => $startsAt->addMinutes((int) $validated['minutes']),
            isset($validated['ends_at']) => CarbonImmutable::parse($validated['ends_at'], $zone),
            default => null,
        };

        if ($endsAt !== null && ($endsAt->lte($startsAt) || $endsAt->lte(now()))) {
            throw ValidationException::withMessages([
                'ends_at' => [__('The closure must end after it starts, and in the future.')],
            ]);
        }

        $closure = BranchClosure::create([
            'branch_id' => $model->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'reason' => $validated['reason'],
            'created_by' => $this->user($request)->id,
        ]);

        $this->audit->record('branch.closed', $model, $this->user($request), $validated['reason'], after: [
            'starts_at' => $startsAt->toIso8601String(),
            'ends_at' => $endsAt?->toIso8601String(),
        ]);

        return ApiResponse::data([
            'id' => $closure->public_id,
            'branch' => BranchResource::make($model->fresh()),
        ], status: 201);
    }

    /**
     * Busy mode (audit G-131): "we are busy, add 20 minutes" for a while.
     *
     * Customers see the longer wait before they order, and dispatch plans the
     * driver's arrival around it. It ends by itself at the chosen time, so a
     * kitchen that forgets to switch it off is not slow for ever. To stop
     * taking orders altogether, a temporary closure is the tool.
     */
    public function busy(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'extra_minutes' => ['required', 'integer', 'between:5,'.(int) config('orders.busy_max_extra_minutes', 90)],
            'for_minutes' => ['required', 'integer', 'between:5,'.((int) config('orders.busy_max_hours', 12) * 60)],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');
        $until = now()->addMinutes((int) $validated['for_minutes']);

        $model->forceFill([
            'busy_extra_minutes' => (int) $validated['extra_minutes'],
            'busy_until' => $until,
        ])->save();

        $this->audit->record('branch.busy', $model, $this->user($request), after: [
            'extra_minutes' => (int) $validated['extra_minutes'],
            'until' => $until->toIso8601String(),
        ]);

        // Menus and restaurant lists show the new wait at once.
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(BranchResource::make($model->fresh()));
    }

    public function endBusy(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');

        if ($model->isBusy()) {
            $model->forceFill(['busy_extra_minutes' => 0, 'busy_until' => null])->save();
            $this->audit->record('branch.busy_ended', $model, $this->user($request));
            app(CatalogueCache::class)->bump();
        }

        return ApiResponse::data(BranchResource::make($model->fresh()));
    }

    public function endClosure(Request $request, string $branch, string $closure): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');

        $record = BranchClosure::where('public_id', $closure)->where('branch_id', $model->id)->firstOrFail();

        if ($record->starts_at->gt(now())) {
            // Not started yet: cancelling it means it never happens.
            $record->delete();
        } elseif ($record->ends_at === null || $record->ends_at->gt(now())) {
            $record->forceFill(['ends_at' => now()])->save();
        }

        $this->audit->record('branch.reopened', $model, $this->user($request));

        return ApiResponse::data(BranchResource::make($model->fresh()));
    }
}
