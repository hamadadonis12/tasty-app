<?php

declare(strict_types=1);

namespace App\Policies;

use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Models\Restaurant;
use App\Models\User;

final class RestaurantPolicy
{
    public function __construct(private readonly RestaurantAccess $access) {}

    public function view(User $user, Restaurant $restaurant): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->hasPermissionTo(Permission::OwnerBranchView->value)
            && $this->access->canAccessRestaurant($user, $restaurant);
    }

    /**
     * Changing a restaurant's status is an administrative act, never an
     * owner's. An owner cannot lift their own suspension.
     */
    public function changeStatus(User $user): bool
    {
        return $user->hasPermissionTo(Permission::AdminRestaurantStatus->value);
    }

    public function manageStaff(User $user, Restaurant $restaurant): bool
    {
        return $user->hasPermissionTo(Permission::OwnerStaffManage->value)
            && $this->access->canAccessRestaurant($user, $restaurant);
    }
}
