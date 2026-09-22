<?php

declare(strict_types=1);

namespace App\Policies;

use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Models\Branch;
use App\Models\User;

final class BranchPolicy
{
    public function __construct(private readonly RestaurantAccess $access) {}

    public function view(User $user, Branch $branch): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->hasPermissionTo(Permission::OwnerBranchView->value)
            && $this->access->canAccessBranch($user, $branch);
    }

    public function manageMenu(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerMenuManage->value)
            && $this->access->canAccessBranch($user, $branch);
    }

    public function manageInventory(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerInventoryManage->value)
            && $this->access->canAccessBranch($user, $branch);
    }

    public function manageHours(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerHoursManage->value)
            && $this->access->canAccessBranch($user, $branch);
    }

    public function stageOrders(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerOrderStage->value)
            && $this->access->canAccessBranch($user, $branch);
    }
}
