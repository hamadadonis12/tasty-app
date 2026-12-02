<?php

declare(strict_types=1);

namespace App\Application\Realtime;

use App\Application\Restaurants\RestaurantAccess;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * What an account is entitled to hear.
 *
 * One definition for both ways of hearing it: the polling feed filters events
 * by these audiences, and the WebSocket server authorises a subscription only
 * to a channel named after one of them. Two copies of this rule would be two
 * chances for one of them to let a driver subscribe to a restaurant's channel.
 *
 * Remembered for a minute. Working it out is four or five queries, and every
 * open app asks every few seconds. A member of staff added to a branch starts
 * hearing it within a minute; one removed may hear identifiers - never data,
 * events carry none - for up to a minute.
 */
final class RealtimeAudiences
{
    public function __construct(private readonly RestaurantAccess $access) {}

    /** @return array<int, array{0: string, 1: int}> */
    public function for(User $user): array
    {
        return Cache::remember("realtime:audiences:{$user->id}", 60, fn (): array => $this->compute($user));
    }

    public function includes(User $user, string $type, int $id): bool
    {
        return in_array([$type, $id], $this->for($user), true);
    }

    /** @return array<int, array{0: string, 1: int}> */
    private function compute(User $user): array
    {
        $audiences = [['user', (int) $user->id]];

        $driver = Driver::where('user_id', $user->id)->first();

        if ($driver !== null) {
            $audiences[] = ['driver', (int) $driver->id];
        }

        $customer = Customer::where('user_id', $user->id)->first();

        if ($customer !== null) {
            $audiences[] = ['customer', (int) $customer->id];
        }

        /*
         * The restaurant-wide channel carries every branch's orders, so only
         * members who cover every branch join it (audit NF-014). Staff kept
         * to one branch hear only their branches, below.
         */
        foreach (RestaurantUser::where('user_id', $user->id)->withCount('branches')->get() as $membership) {
            if ((int) $membership->getAttribute('branches_count') === 0) {
                $audiences[] = ['restaurant', (int) $membership->getAttribute('restaurant_id')];
            }
        }

        foreach ($this->access->branchesFor($user)->pluck('id') as $branchId) {
            $audiences[] = ['branch', (int) $branchId];
        }

        return $audiences;
    }
}
