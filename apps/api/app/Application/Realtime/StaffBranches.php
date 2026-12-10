<?php

declare(strict_types=1);

namespace App\Application\Realtime;

use App\Models\User;

/**
 * Which branches' feeds a restaurant member may listen to (tracker G-181).
 *
 * A port: the realtime feed asks, the Catalogue module answers
 * (Restaurants\RestaurantAccess), and the container joins the two
 * (AppServiceProvider). The feed used to call RestaurantAccess itself, a
 * platform service reaching into a module.
 */
interface StaffBranches
{
    /** @return list<int> branch ids the user may act on */
    public function branchIdsFor(User $user): array;
}
