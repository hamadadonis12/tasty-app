<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Resolving a branch from a request, scoped to the caller.
 *
 * Shared by every owner controller so the check cannot be forgotten in one of
 * them. Not-found is returned rather than forbidden: a 403 confirms the id
 * names a real branch, which lets a competitor enumerate the estate.
 */
trait ResolvesOwnerBranch
{
    protected function branchFor(Request $request, string $publicId): Branch
    {
        $branch = Branch::where('public_id', $publicId)->with('restaurant')->first();

        if ($branch === null || ! app(RestaurantAccess::class)->canAccessBranch($this->user($request), $branch)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $branch;
    }

    protected function restaurantFor(Request $request, string $publicId): Restaurant
    {
        $restaurant = Restaurant::where('public_id', $publicId)->first();

        if ($restaurant === null || ! app(RestaurantAccess::class)->canAccessRestaurant($this->user($request), $restaurant)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $restaurant;
    }

    /**
     * A branch the caller may write to.
     *
     * Separate from branchFor because "all branches" is a read-only aggregate
     * view: an owner looking at combined reporting must not be able to edit
     * through it, and the server refuses rather than relying on the portal to
     * hide the controls.
     */
    protected function writableBranchFor(Request $request, string $publicId): Branch
    {
        if ($publicId === 'all') {
            throw DomainException::of(ErrorCode::BranchNotAccessible, [
                'hint' => __('Combined reporting is read-only. Choose a single branch to make changes.'),
            ]);
        }

        return $this->branchFor($request, $publicId);
    }

    /**
     * A branch the caller may act on in a particular way.
     *
     * Two different refusals, deliberately. A branch outside the caller's
     * restaurants is not found, because a 403 would confirm it exists. A
     * branch inside them, for an action their role does not include, is
     * forbidden - they already know it exists, and "not found" would only
     * confuse a member of staff who can see it on their own dashboard.
     */
    protected function authorizedBranchFor(Request $request, string $publicId, string $ability): Branch
    {
        $branch = $ability === 'view' || $ability === 'viewOrders'
            ? $this->branchFor($request, $publicId)
            : $this->writableBranchFor($request, $publicId);

        Gate::forUser($this->user($request))->authorize($ability, $branch);

        return $branch;
    }

    /**
     * The combined "all branches" view, which has no single branch to put
     * through a policy. The permission is checked directly instead; the
     * branches themselves are already limited to the caller's own.
     */
    protected function authorizeAggregate(Request $request, Permission $permission): void
    {
        $user = $this->user($request);

        if (! $user->isAdmin() && ! $user->hasPermissionTo($permission->value)) {
            throw new AuthorizationException;
        }
    }

    protected function user(Request $request): User
    {
        return $request->user();
    }
}
