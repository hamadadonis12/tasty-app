<?php

declare(strict_types=1);

namespace App\Application\Realtime;

use App\Domain\Accounts\Permission;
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
 * open app asks every few seconds. The copy is forgotten as soon as a
 * membership or a staff member's branches change (forget()), so a new
 * subscription is always checked against current access.
 *
 * A socket already subscribed to a private channel stays subscribed until it
 * reconnects: Reverb does not know which account holds a private-channel
 * socket (only presence channels and "pusher:signin" carry a user id), so
 * there is no connection to close by account. Events carry identifiers only,
 * never data, and anything the app then fetches goes through the API, which
 * refuses a revoked token at once.
 */
final class RealtimeAudiences
{
    public function __construct(private readonly StaffBranches $access) {}

    /** @return array<int, array{0: string, 1: int}> */
    public function for(User $user): array
    {
        return Cache::remember(self::key((int) $user->id), 60, fn (): array => $this->compute($user));
    }

    /**
     * Work the account's audiences out afresh at the next check (review L11).
     *
     * Called whenever what someone may hear changes - a membership added or
     * removed, a staff member's branches changed - so a socket that
     * subscribes, or re-subscribes after a reconnect, is checked against
     * today's access rather than a minute-old copy.
     */
    public static function forget(int $userId): void
    {
        Cache::forget(self::key($userId));
    }

    private static function key(int $userId): string
    {
        return "realtime:audiences:{$userId}";
    }

    /**
     * The operations console's channel (G-20): told that an order or a
     * delivery moved, never which one or whose (see EventBus::publish).
     */
    public const OPERATIONS_CHANNEL = 'operations';

    /**
     * The live support chat queue (close-out): administrators who handle
     * support hear that a chat changed (its id only) and read it again.
     */
    public const SUPPORT_CHANNEL = 'support';

    /**
     * Whether this account may hear the operations channel: an administrator
     * who may see the pages it refreshes - the dashboard, deliveries or
     * dispatch. Not cached: it is asked once per socket subscription.
     */
    public function hearsOperations(User $user): bool
    {
        return $user->hasAnyPermission(
            Permission::AdminDashboardView->value,
            Permission::AdminDeliveryView->value,
            Permission::AdminDispatchView->value,
        );
    }

    /** Whether this account may hear the support chat channel. */
    public function hearsSupport(User $user): bool
    {
        return $user->hasPermissionTo(Permission::AdminSupportManage->value);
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

        foreach ($this->access->branchIdsFor($user) as $branchId) {
            $audiences[] = ['branch', (int) $branchId];
        }

        return $audiences;
    }
}
