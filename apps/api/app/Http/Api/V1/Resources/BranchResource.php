<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Restaurants\BranchSchedule;
use App\Models\Branch;

/**
 * A branch as the owner portal sees it.
 *
 * Carries the open state and next opening the branch selector needs, and the
 * H3 cell - which is operational data, not a secret: the branch's street
 * address is already public to anyone who can order from it.
 */
final class BranchResource
{
    public static function make(Branch $branch, ?int $liveOrderCount = null): array
    {
        $schedule = app(BranchSchedule::class);
        $isOpen = $schedule->isOpen($branch);

        return [
            'id' => $branch->public_id,
            'name' => $branch->name,
            'address' => $branch->address,
            'status' => $branch->status,
            'timezone' => $branch->timezone,
            'preparation_minutes' => $branch->preparation_minutes,
            'h3_cell' => $branch->h3_cell,
            'is_open' => $isOpen,
            'next_opening_at' => $isOpen ? null : $schedule->nextOpeningAt($branch)?->toIso8601String(),
            'live_order_count' => $liveOrderCount,
        ];
    }
}
