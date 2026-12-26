<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Drivers\Fleets;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the signed-in person's fleet onto the request (docs/fleet/README.md).
 *
 * Like ResolvesDriver: no fleet endpoint accepts a fleet id from the caller,
 * so none can be pointed at another company's drivers. A suspended fleet's
 * people are refused here, with the reason TastyLife gave.
 *
 * `fleet:owner` lets only the fleet's owners through (team); `fleet:money`
 * owners and accountants (payouts, statements); `fleet:ops` owners and
 * dispatchers (live board, drivers, shifts); `fleet:any` everyone of the
 * company (who am I, the side bar, Message TastyLife).
 *
 * Sets `fleet_member` (the membership), and plain `fleet_id`, `fleet_role`
 * and `fleet_city_id` for endpoints of modules that do not read Drivers'
 * data (Payments).
 */
final class ResolvesFleet
{
    public function __construct(private readonly Fleets $fleets) {}

    public function handle(Request $request, Closure $next, ?string $need = null): Response
    {
        $user = $request->user();
        $member = $user !== null && $user->hasPermissionTo(Permission::FleetOperate->value) ? $this->fleets->membershipOf($user) : null;
        $fleet = $member?->fleet;

        if ($member === null || $fleet === null) {
            return ApiResponse::error(ErrorCode::Forbidden);
        }

        if (! $fleet->isActive()) {
            return ApiResponse::error(ErrorCode::Forbidden, ['reason' => $fleet->getAttribute('suspended_reason')], __('TastyLife has paused this delivery company. Contact your TastyLife account manager.'));
        }

        if ($need === 'owner' && ! $member->isOwner()) {
            return ApiResponse::error(ErrorCode::Forbidden, [], __('Only the company owner can do this.'));
        }
        if ($need === 'money' && ! $member->seesMoney()) {
            return ApiResponse::error(ErrorCode::Forbidden, [], __('Only the company owner can do this.'));
        }
        if (($need === null || $need === 'ops') && ! $member->runsOperations()) {
            return ApiResponse::error(ErrorCode::Forbidden);
        }

        $request->attributes->set('fleet_member', $member);
        $request->attributes->set('fleet_id', (int) $fleet->id);
        $request->attributes->set('fleet_role', (string) $member->getAttribute('role'));
        $request->attributes->set('fleet_city_id', (int) $fleet->getAttribute('city_id'));

        return $next($request);
    }
}
