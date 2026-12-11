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
            // The number customers see on the restaurant page (QA TL-029).
            'public_phone' => $branch->getAttribute('public_phone'),
            'preparation_minutes' => $branch->preparation_minutes,
            // Busy mode (audit G-131): extra minutes on top, until a time.
            'busy' => $branch->isBusy() ? [
                'extra_minutes' => (int) $branch->getAttribute('busy_extra_minutes'),
                'until' => $branch->getAttribute('busy_until')?->toIso8601String(),
            ] : null,
            'effective_preparation_minutes' => $branch->effectivePreparationMinutes(),
            'h3_cell' => $branch->h3_cell,
            'is_open' => $isOpen,
            'next_opening_at' => $isOpen ? null : $schedule->nextOpeningAt($branch)?->toIso8601String(),
            'live_order_count' => $liveOrderCount,
        ];
    }
}
