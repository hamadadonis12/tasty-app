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

    /**
     * Reading the branch's orders - customer names, totals, what was ordered.
     *
     * Separate from `view` because seeing that a branch exists and seeing who
     * ordered what from it are different things, and a role may one day hold
     * the first without the second.
     */
    public function viewOrders(User $user, Branch $branch): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->hasPermissionTo(Permission::OwnerOrderView->value)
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

    /**
     * The branch's POS connection (docs/integrations/pos-api.md): its API
     * keys act on the branch's orders, so only those who manage the
     * restaurant's staff - owners and managers - may handle them.
     */
    public function manageIntegration(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerStaffManage->value)
            && $this->access->canAccessBranch($user, $branch);
    }

    /** Cancelling is separate from moving stages (audit NF-026). */
    public function cancelOrders(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerOrderCancel->value)
            && $this->access->canAccessBranch($user, $branch);
    }

    public function stageOrders(User $user, Branch $branch): bool
    {
        return $user->hasPermissionTo(Permission::OwnerOrderStage->value)
            && $this->access->canAccessBranch($user, $branch);
    }
}
