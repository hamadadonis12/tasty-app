<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Reporting\BranchDashboard;
use App\Application\Restaurants\BranchSchedule;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Resources\BranchResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BranchController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly RestaurantAccess $access,
        private readonly BranchSchedule $schedule,
    ) {}

    public function dashboard(Request $request, string $branch): JsonResponse
    {
        if ($branch === 'all') {
            $this->authorizeAggregate($request, Permission::OwnerBranchView);
            $branches = $this->access->branchesFor($this->user($request));
        } else {
            $branches = collect([$this->authorizedBranchFor($request, $branch, 'view')]);
        }

        return ApiResponse::data([
            'scope' => $branch,
            // Aggregate scope is reporting only; the portal hides edit
            // controls and the write endpoints refuse it regardless.
            'read_only' => $branch === 'all',
            ...app(BranchDashboard::class)->for($branches),
        ]);
    }

    public function hours(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'view');

        return ApiResponse::data([
            'timezone' => $model->timezone,
            'is_open' => $this->schedule->isOpen($model),
            'next_opening_at' => $this->schedule->nextOpeningAt($model)?->toIso8601String(),
            'hours' => $model->hours()->orderBy('weekday')->orderBy('opens_at')->get()
                ->map(fn (BranchHour $h): array => [
                    'weekday' => $h->weekday,
                    'opens_at' => substr((string) $h->opens_at, 0, 5),
                    'closes_at' => substr((string) $h->closes_at, 0, 5),
                ])->values()->all(),
            'closures' => $model->closures()->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->get()->map(fn (BranchClosure $c): array => [
                    'id' => $c->public_id,
                    'starts_at' => $c->starts_at->toIso8601String(),
                    'ends_at' => $c->ends_at?->toIso8601String(),
                    'reason' => $c->reason,
                ])->values()->all(),
        ]);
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

        return $this->hours($request, $branch);
    }

    public function closure(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'starts_at' => ['nullable', 'date'],
            // Null means closed until someone reopens it, which is why it is
            // allowed rather than required.
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');

        $closure = BranchClosure::create([
            'branch_id' => $model->id,
            'starts_at' => $validated['starts_at'] ?? now(),
            'ends_at' => $validated['ends_at'] ?? null,
            'reason' => $validated['reason'],
            'created_by' => $this->user($request)->id,
        ]);

        return ApiResponse::data([
            'id' => $closure->public_id,
            'branch' => BranchResource::make($model->fresh()),
        ], status: 201);
    }

    public function endClosure(Request $request, string $branch, string $closure): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');

        $record = BranchClosure::where('public_id', $closure)->where('branch_id', $model->id)->firstOrFail();
        $record->forceFill(['ends_at' => now()])->save();

        return ApiResponse::data(BranchResource::make($model->fresh()));
    }
}
