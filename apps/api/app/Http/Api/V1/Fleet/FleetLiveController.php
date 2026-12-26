<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Reporting\FleetBoard;
use App\Application\Reporting\FleetPortalFigures;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\FleetMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The fleet portal's live map and a delivery's detail (docs/fleet/README.md). */
final class FleetLiveController extends Controller
{
    public function __construct(private readonly FleetBoard $board) {}

    public function live(Request $request): JsonResponse
    {
        /** @var FleetMember $member */
        $member = $request->attributes->get('fleet_member');
        $tz = (string) ($member->fleet?->city?->getAttribute('timezone') ?? config('app.timezone'));

        $snapshot = $this->board->snapshot((int) $request->attributes->get('fleet_id'), $tz);
        // The redesigned board's cards: planned drivers, cash, and today hour by hour.
        $snapshot['extra'] = $member->fleet === null ? null : app(FleetPortalFigures::class)->live($member->fleet, $snapshot);

        return ApiResponse::data($snapshot);
    }

    public function delivery(Request $request, string $delivery): JsonResponse
    {
        $detail = $this->board->delivery((int) $request->attributes->get('fleet_id'), $delivery);

        if ($detail === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return ApiResponse::data($detail);
    }
}
