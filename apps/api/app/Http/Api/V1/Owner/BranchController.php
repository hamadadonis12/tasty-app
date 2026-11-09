<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\BranchSchedule;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Resources\BranchResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\Order;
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

        $branchIds = $branches->pluck('id');

        /*
         * "Today" in the branch's own zone.
         *
         * Midnight UTC is one in the morning in Kinshasa, so an order delivered
         * at half past midnight local time was counted as yesterday's revenue
         * on a report that says "today". For the combined view the first
         * branch's zone is used: every branch in this demo shares
         * Africa/Kinshasa, and mixing zones in one "today" has no single right
         * answer anyway.
         */
        $zone = $branches->first()?->timezone ?? config('app.business_timezone', 'Africa/Kinshasa');
        $today = now($zone)->startOfDay()->utc();

        $counts = Order::query()
            ->whereIn('branch_id', $branchIds)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $live = Order::whereIn('branch_id', $branchIds)
            ->whereIn('status', ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up'])
            ->count();

        return ApiResponse::data([
            'scope' => $branch,
            // Aggregate scope is reporting only; the portal hides edit
            // controls and the write endpoints refuse it regardless.
            'read_only' => $branch === 'all',
            'live_orders' => $live,
            'orders_by_status' => $counts,
            'revenue_today_centimes' => (int) Order::whereIn('branch_id', $branchIds)
                ->where('status', OrderStatus::Delivered)
                ->where('delivered_at', '>=', $today)
                ->sum('total_centimes'),
            'delivered_today' => Order::whereIn('branch_id', $branchIds)
                ->where('status', OrderStatus::Delivered)
                ->where('delivered_at', '>=', $today)->count(),
            'cancelled_today' => Order::whereIn('branch_id', $branchIds)
                ->where('status', OrderStatus::Cancelled)
                ->where('cancelled_at', '>=', $today)->count(),
            'alerts' => $this->alerts($branchIds),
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

    /**
     * Things the branch should look at now.
     */
    private function alerts($branchIds): array
    {
        $alerts = [];

        $stale = Order::whereIn('branch_id', $branchIds)
            ->where('status', OrderStatus::Placed)
            ->where('placed_at', '<', now()->subMinutes(10))
            ->count();

        if ($stale > 0) {
            $alerts[] = ['type' => 'unaccepted_orders', 'count' => $stale,
                'message' => "{$stale} order(s) placed more than 10 minutes ago and not yet accepted."];
        }

        $lowStock = DB::table('branch_menu_items')
            ->whereIn('branch_id', $branchIds)
            ->whereNotNull('stock_count')
            ->whereNotNull('low_stock_threshold')
            ->whereColumn('stock_count', '<=', 'low_stock_threshold')
            ->count();

        if ($lowStock > 0) {
            $alerts[] = ['type' => 'low_stock', 'count' => $lowStock,
                'message' => "{$lowStock} item(s) at or below their low-stock threshold."];
        }

        $waiting = Order::whereIn('branch_id', $branchIds)
            ->where('status', OrderStatus::Ready)
            ->where('ready_at', '<', now()->subMinutes(15))
            ->count();

        if ($waiting > 0) {
            $alerts[] = ['type' => 'awaiting_driver', 'count' => $waiting,
                'message' => "{$waiting} order(s) ready for more than 15 minutes without a driver."];
        }

        return $alerts;
    }
}
