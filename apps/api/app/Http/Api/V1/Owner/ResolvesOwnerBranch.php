<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Http\Request;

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
                'hint' => 'Combined reporting is read-only. Choose a single branch to make changes.',
            ]);
        }

        return $this->branchFor($request, $publicId);
    }

    protected function user(Request $request): User
    {
        return $request->user();
    }
}
