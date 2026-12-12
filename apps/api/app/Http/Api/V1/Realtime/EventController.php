<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Realtime;

use App\Application\Realtime\RealtimeAudiences;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\RealtimeEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
    public function __construct(private readonly RealtimeAudiences $audiences) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $user = $request->user();

        // Shared with the WebSocket channel authorisation, so the two ways of
        // hearing an event can never disagree about who may hear it.
        $audiences = $this->audiences->for($user);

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
            return ApiResponse::data(['events' => [], 'cursor' => $since, 'has_more' => false, 'channels' => []]);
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

        /*
         * The cursor only passes rows old enough to be settled (audit G-140).
         *
         * Ids are handed out when a row is written, not when its transaction
         * commits. A row written by a slower transaction can therefore appear
         * after a higher id has already been read; a cursor moved straight to
         * the highest id read skipped it for good. Recent rows are still
         * delivered at once, but the cursor stays before the first of them,
         * so the next poll reads them again together with anything that
         * committed late in between. The app drops the repeats by event_id.
         * A transaction that writes events is far shorter than the window.
         */
        $settledBefore = now()->subSeconds(max(0, (int) config('realtime.poll_settle_seconds', 30)));

        $events = collect();
        $lastConsumedId = $since;
        $settledCursor = $since;
        $holdingBack = false;
        $hasMore = false;

        foreach ($rows as $row) {
            if ($events->count() >= $limit) {
                $hasMore = true;
                break;
            }

            $lastConsumedId = $row->id;

            $createdAt = $row->getAttribute('created_at');

            if (! $holdingBack && $createdAt instanceof CarbonInterface && $createdAt->lte($settledBefore)) {
                $settledCursor = $row->id;
            } else {
                $holdingBack = true;
            }

            if ($events->contains(fn (RealtimeEvent $e): bool => $e->event_id === $row->event_id)) {
                continue;
            }

            $events->push($row);
        }

        // Asking again at once would only return the same recent rows.
        if ($holdingBack) {
            $hasMore = false;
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

            // The last settled row consumed, not the last event returned:
            // duplicate rows that were skipped must not be re-delivered next
            // poll, and recent rows are read again until settled (G-140).
            'cursor' => $settledCursor,
            'has_more' => $hasMore,

            // Told by the server rather than hard-coded in three clients.
            'poll_after_seconds' => 3,

            /*
             * The WebSocket channels this account may join, when pushing is
             * on. Named by the server so a client never constructs one - it
             * holds public ids only, and could not anyway - and each is still
             * authorised again when the socket subscribes.
             */
            'channels' => config('realtime.transport') === 'reverb'
                ? $this->channels($user, $audiences)
                : [],

            /*
             * Where to open the socket (audit G-20): nothing listened before,
             * because no client was told where the live-update server was.
             * Reverb speaks the Pusher protocol behind Caddy's /app/* route
             * on the API's own host, so a client joins its API address with
             * this path - or uses the full url when one is configured. The
             * socket only says "something changed, read the feed now"; the
             * feed above stays the source of truth and the fallback.
             */
            'socket' => self::socket(),
        ]);
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $audiences
     * @return list<string>
     */
    private function channels(User $user, array $audiences): array
    {
        $channels = array_map(fn (array $a): string => "private-{$a[0]}.{$a[1]}", $audiences);

        // An administrator's console also hears that operations moved (G-20).
        if ($this->audiences->hearsOperations($user)) {
            $channels[] = 'private-'.RealtimeAudiences::OPERATIONS_CHANNEL;
        }

        // And support's chat queue, for those who answer chats (close-out).
        if ($this->audiences->hearsSupport($user)) {
            $channels[] = 'private-'.RealtimeAudiences::SUPPORT_CHANNEL;
        }

        return array_values($channels);
    }

    /** @return array{key: string, path: string, url: ?string, protocol: int}|null */
    private static function socket(): ?array
    {
        $key = (string) config('broadcasting.connections.reverb.key');

        if (config('realtime.transport') !== 'reverb' || $key === '') {
            return null;
        }

        $url = trim((string) config('realtime.public_socket_url'));

        return [
            'key' => $key,
            'path' => '/app/'.$key,
            'url' => $url === '' ? null : rtrim($url, '/').'/app/'.$key,
            'protocol' => 7,
        ];
    }
}
