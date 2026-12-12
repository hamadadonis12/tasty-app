<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Application\Customers\CatalogueCache;
use App\Application\Restaurants\BranchOperations;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\BranchHour;
use App\Models\BranchSpecialDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A branch's day-to-day controls (restaurant ops, items 1-3): pausing,
 * special days and automatic acceptance. Opening hours, busy mode and
 * closures stay on BranchController.
 *
 * Every write refuses the read-only "all branches" view and needs the
 * permission to manage opening hours.
 */
final class OperationsController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly BranchOperations $operations,
        private readonly AuditLogger $audit,
    ) {}

    /** Busy and pause state, with the seconds left for the countdown. */
    public function show(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'view');

        return ApiResponse::data($this->operations->status($model) + [
            'auto_accept' => BranchController::autoAcceptPayload($model),
        ]);
    }

    /**
     * Stop taking orders for 15, 30 or 60 minutes, or for the rest of the
     * day. Reopens by itself.
     */
    public function pause(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'minutes' => ['required_without:until', 'nullable', 'integer', Rule::in(BranchOperations::PAUSE_CHOICES)],
            'until' => ['required_without:minutes', 'nullable', Rule::in(['end_of_day'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');
        $this->operations->pause(
            $model,
            isset($validated['minutes']) ? (int) $validated['minutes'] : null,
            $validated['reason'] ?? null,
            $this->user($request),
        );

        return ApiResponse::data($this->operations->status($model->fresh() ?? $model), status: 201);
    }

    /** Take orders again now. */
    public function resume(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');
        $this->operations->resume($model, $this->user($request));

        return ApiResponse::data($this->operations->status($model));
    }

    /**
     * Set the hours of one date (restaurant ops, item 1): closed all day,
     * or one or more slots. Replaces what that date had for that channel.
     */
    public function storeSpecialDay(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'channel' => ['nullable', Rule::in(BranchHour::CHANNELS)],
            'closed' => ['required', 'boolean'],
            'slots' => ['exclude_if:closed,true', 'required', 'array', 'min:1', 'max:6'],
            'slots.*.opens_at' => ['required', 'date_format:H:i'],
            'slots.*.closes_at' => ['required', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:160'],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');
        $zone = (string) ($model->timezone ?: app(CityDirectory::class)->timezone((int) $model->city_id));
        $today = CarbonImmutable::now($zone)->toDateString();

        if ($validated['date'] < $today || $validated['date'] > CarbonImmutable::now($zone)->addYear()->toDateString()) {
            throw ValidationException::withMessages(['date' => [__('Choose a date from today to a year ahead.')]]);
        }

        $channel = (string) ($validated['channel'] ?? BranchHour::ALL);
        $closed = (bool) $validated['closed'];
        $slots = $closed ? [] : $validated['slots'];
        $this->assertSlotsApart($slots);

        $rows = DB::transaction(function () use ($model, $validated, $channel, $closed, $slots, $request): array {
            BranchSpecialDay::where('branch_id', $model->id)->where('date', $validated['date'])->where('channel', $channel)->delete();
            $base = [
                'branch_id' => $model->id, 'date' => $validated['date'], 'channel' => $channel,
                'note' => $validated['note'] ?? null, 'created_by' => $this->user($request)->id,
            ];

            if ($closed) {
                return [BranchSpecialDay::create($base + ['closed' => true])];
            }

            return array_map(fn (array $slot): BranchSpecialDay => BranchSpecialDay::create($base + [
                'closed' => false, 'opens_at' => $slot['opens_at'].':00', 'closes_at' => $slot['closes_at'].':00',
            ]), $slots);
        });

        $this->audit->record('branch.special_day_set', $model, $this->user($request), after: [
            'date' => $validated['date'], 'channel' => $channel, 'closed' => $closed, 'slots' => $slots,
        ]);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(array_map(fn (BranchSpecialDay $d): array => BranchController::specialDayPayload($d), $rows), status: 201);
    }

    /** Back to the weekly hours on that date (for one channel, or all of its rows). */
    public function destroySpecialDay(Request $request, string $branch, string $date): JsonResponse
    {
        $validated = $request->validate(['channel' => ['nullable', Rule::in(BranchHour::CHANNELS)]]);
        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');

        $deleted = BranchSpecialDay::where('branch_id', $model->id)->where('date', $date)
            ->when(isset($validated['channel']), fn ($q) => $q->where('channel', $validated['channel']))
            ->delete();

        if ($deleted > 0) {
            $this->audit->record('branch.special_day_removed', $model, $this->user($request), after: ['date' => $date, 'channel' => $validated['channel'] ?? null]);
            app(CatalogueCache::class)->bump();
        }

        return ApiResponse::data(['deleted' => $deleted]);
    }

    /**
     * Automatic acceptance (restaurant ops, item 3): on or off, for which
     * channels, and the preparation time accepted orders get. An
     * administrator's decision for the branch still wins; the owner's
     * choice is kept and applies again once TastyLife lifts it.
     */
    public function autoAccept(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'channels' => ['required', 'array', 'min:1', 'max:2'],
            'channels.*' => ['string', Rule::in(['delivery', 'pickup'])],
            'preparation_minutes' => ['nullable', 'integer', 'between:5,180'],
        ]);

        $model = $this->authorizedBranchFor($request, $branch, 'manageHours');
        $before = BranchController::autoAcceptPayload($model);

        $model->forceFill([
            'auto_accept' => (bool) $validated['enabled'],
            'auto_accept_channels' => array_values(array_unique($validated['channels'])),
            'auto_accept_preparation_minutes' => $validated['preparation_minutes'] ?? null,
        ])->save();

        $after = BranchController::autoAcceptPayload($model);
        $this->audit->record('branch.auto_accept_changed', $model, $this->user($request), before: $before, after: $after);

        return ApiResponse::data($after);
    }

    /**
     * @param  array<int, array{opens_at: string, closes_at: string}>  $slots
     */
    private function assertSlotsApart(array $slots): void
    {
        foreach ($slots as $slot) {
            if ($slot['opens_at'] === $slot['closes_at']) {
                throw ValidationException::withMessages(['slots' => [__('Opening and closing times cannot be the same.')]]);
            }
        }

        $spans = array_map(function (array $slot): array {
            [$oh, $om] = array_map('intval', explode(':', $slot['opens_at']));
            [$ch, $cm] = array_map('intval', explode(':', $slot['closes_at']));
            $start = $oh * 60 + $om;
            $end = $ch * 60 + $cm;

            return [$start, $end > $start ? $end : 1440];
        }, $slots);
        usort($spans, fn ($a, $b) => $a[0] <=> $b[0]);

        for ($i = 1; $i < count($spans); $i++) {
            if ($spans[$i][0] < $spans[$i - 1][1]) {
                throw ValidationException::withMessages(['slots' => [__('Two shifts on the same day overlap.')]]);
            }
        }
    }
}
