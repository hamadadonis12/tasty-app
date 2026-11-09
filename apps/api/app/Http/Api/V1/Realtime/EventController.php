<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Realtime;

use App\Application\Restaurants\RestaurantAccess;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\RealtimeEvent;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The polling fallback.
 *
 * Every client uses this: a socket is a latency optimisation, not a separate
 * source of truth. On reconnect a client polls from its last cursor and then
 * refetches the resources the events name, so no surface can sit on state that
 * stopped being true while it was disconnected.
 *
 * Audiences are computed from the authenticated account on every request. A
 * client cannot ask for a channel; it can only be told what it is entitled to
 * hear.
 */
final class EventController extends Controller
{
    public function __construct(private readonly RestaurantAccess $access) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $user = $request->user();

        /*
         * Who this account may hear, remembered for a minute.
         *
         * Working it out is four or five queries, and every open app asks
         * every three seconds - so it was the bulk of the polling cost. A
         * minute means a member of staff added to a branch starts hearing it
         * within a minute, and one removed may hear identifiers - never data,
         * events carry none - for up to a minute. Both are acceptable for
         * notifications that only ever say "refetch".
         */
        $audiences = Cache::remember(
            "realtime:audiences:{$user->id}",
            60,
            fn (): array => $this->audiencesFor($user),
        );

        $since = (int) ($validated['since'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 100);

        /*
         * A client with no cursor starts near now, not at the beginning.
         *
         * It used to be handed the oldest events first - a new install, or
         * one whose stored cursor was lost, replayed an account's whole
         * history page by page before reaching anything current. Events only
         * ever say "refetch", and a client refetches on start, so history is
         * worth nothing to it. The last five minutes are still delivered, to
         * cover whatever changed between the client loading its state and
         * making this first poll.
         */
        if ($since === 0) {
            $since = (int) (RealtimeEvent::query()
                ->where('created_at', '<', now()->subMinutes(5))
                ->orderByDesc('id')
                ->value('id') ?? 0);
        }

        if ($audiences === []) {
            return ApiResponse::data(['events' => [], 'cursor' => $since, 'has_more' => false]);
        }

        $query = RealtimeEvent::query()->where('id', '>', $since)->where(function ($outer) use ($audiences): void {
            foreach ($audiences as [$type, $id]) {
                // Equality on an indexed pair, so an account's own events are
                // the only rows the query can return.
                $outer->orWhere(fn ($q) => $q->where('audience_type', $type)->where('audience_id', $id));
            }
        });

        /*
         * Deduplicated by event_id.
         *
         * One logical event is stored once per audience, and an owner belongs
         * to both their restaurant and each of its branches - so without this
         * every delivery update arrived twice, and a client counting events
         * would double-count real movements. Fetching extra rows covers the
         * duplicates being consumed.
         */
        $rows = $query->orderBy('id')->limit(($limit * 2) + 1)->get();

        $events = collect();
        $lastConsumedId = $since;
        $hasMore = false;

        foreach ($rows as $row) {
            if ($events->count() >= $limit) {
                $hasMore = true;
                break;
            }

            $lastConsumedId = $row->id;

            if ($events->contains(fn (RealtimeEvent $e): bool => $e->event_id === $row->event_id)) {
                continue;
            }

            $events->push($row);
        }

        return ApiResponse::data([
            'events' => $events->map(fn (RealtimeEvent $e): array => [
                'id' => $e->id,
                'event_id' => $e->event_id,
                'type' => $e->type,
                // Identifiers and a stage, never the resource. The client
                // refetches, so a replayed or missed event cannot leave a
                // surface showing something that is no longer true.
                'payload' => $e->payload,
                'created_at' => $e->created_at->toIso8601String(),
            ])->values()->all(),

            // The last row consumed, not the last event returned: duplicate
            // rows that were skipped must not be re-delivered next poll.
            'cursor' => $lastConsumedId,
            'has_more' => $hasMore,

            // Told by the server rather than hard-coded in three clients.
            'poll_after_seconds' => 3,
        ]);
    }

    /**
     * What this account is entitled to hear.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    private function audiencesFor(User $user): array
    {
        $audiences = [['user', $user->id]];

        $driver = Driver::where('user_id', $user->id)->first();

        if ($driver !== null) {
            $audiences[] = ['driver', $driver->id];
        }

        $customer = Customer::where('user_id', $user->id)->first();

        if ($customer !== null) {
            $audiences[] = ['customer', $customer->id];
        }

        foreach (RestaurantUser::where('user_id', $user->id)->pluck('restaurant_id') as $restaurantId) {
            $audiences[] = ['restaurant', (int) $restaurantId];
        }

        foreach ($this->access->branchesFor($user)->pluck('id') as $branchId) {
            $audiences[] = ['branch', (int) $branchId];
        }

        return $audiences;
    }
}
