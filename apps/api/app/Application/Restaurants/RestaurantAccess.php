<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Realtime\StaffBranches;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which restaurants and branches a person may touch.
 *
 * Every owner-facing read and write goes through here. The rule it enforces is
 * the one the brief states twice: a restaurant user may reach only their own
 * assigned restaurants and branches, and that has to be true of the query
 * itself - not of the buttons the portal chose to render.
 */
final class RestaurantAccess implements StaffBranches
{
    /** Restaurants the user belongs to. Administrators are not covered here. */
    public function restaurantsFor(User $user): Collection
    {
        return Restaurant::query()
            ->whereHas('members', fn (Builder $q) => $q->where('user_id', $user->id))
            ->with('branches')
            ->orderBy('name')
            ->get();
    }

    /**
     * Branches the user may act on.
     *
     * An owner's membership covers the whole restaurant. Staff are narrowed by
     * restaurant_user_branches, and an empty set there means the whole
     * restaurant rather than nothing - the same convention RestaurantUser uses.
     */
    public function branchesFor(User $user): Collection
    {
        $memberships = RestaurantUser::query()
            ->where('user_id', $user->id)
            ->with('branches')
            ->get();

        return $memberships
            ->flatMap(function (RestaurantUser $membership): Collection {
                $scoped = $membership->branches;

                return $scoped->isEmpty()
                    ? Branch::where('restaurant_id', $membership->restaurant_id)->get()
                    : $scoped;
            })
            ->unique('id')
            ->sortBy('name')
            ->values();
    }

    /**
     * The ids of branchesFor(), for the realtime feed (the StaffBranches
     * port, tracker G-181).
     *
     * @return list<int>
     */
    public function branchIdsFor(User $user): array
    {
        return $this->branchesFor($user)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    public function canAccessRestaurant(User $user, Restaurant $restaurant): bool
    {
        return RestaurantUser::query()
            ->where('user_id', $user->id)
            ->where('restaurant_id', $restaurant->id)
            ->exists();
    }

    public function canAccessBranch(User $user, Branch $branch): bool
    {
        $membership = RestaurantUser::query()
            ->where('user_id', $user->id)
            ->where('restaurant_id', $branch->restaurant_id)
            ->first();

        if ($membership === null) {
            return false;
        }

        // Restaurant-wide membership, or an explicit grant for this branch.
        return $membership->coversEveryBranch()
            || $membership->branches()->whereKey($branch->id)->exists();
    }

    /**
     * Constrains a query to the branches this user may see.
     *
     * Used instead of filtering in PHP so a forgotten check cannot leak a row:
     * the database never returns another owner's branch in the first place.
     */
    public function scopeBranchQuery(Builder $query, User $user): Builder
    {
        return $query->whereIn('id', $this->branchesFor($user)->pluck('id'));
    }
}
