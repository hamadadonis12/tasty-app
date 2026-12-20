<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Audit\AuditLogger;
use App\Application\Features\FeatureFlags;
use App\Domain\Providers\PushGateway;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\SendBroadcastBatch;
use App\Models\Broadcast;
use App\Models\City;
use App\Models\DeviceToken;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Messages from TastyLife to many customers or drivers (tracker G-127, #51).
 *
 * An administrator writes a title and a short text in English and French,
 * chooses who receives it, sees how many people that is, and sends. The
 * message then goes out in batches (SendBroadcastBatch), one after another
 * with a pause between them: each batch writes it into every person's
 * in-app inbox and hands it to the push gateway (Kafka and the Push
 * Notification Service in production) for each of their phones, in that
 * phone's language. A retried batch neither writes a second inbox entry
 * (one per person per message, by a unique key) nor skips anyone, and a
 * batch cut short by a crash does not push a second time to the people it
 * had already reached (user_notifications.pushed_at).
 *
 * One chain of batches at a time (PR #60 review, NF-165): resuming is
 * refused while the message is still making progress, and starts the next
 * generation; a batch of an older chain stops when it sees it.
 *
 * Customers who did not turn on offers only receive a "service" message -
 * something about the service itself, such as an outage - never an offer.
 */
final class Broadcasts
{
    /** A namespace for the push ids, which are fixed per message and person. */
    private const ID_NAMESPACE = '0d3a52a4-46a7-4c43-8f0f-6b1a1d0c6a51';

    public function __construct(
        private readonly BroadcastAudience $audience,
        private readonly FeatureFlags $flags,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{people: int, with_app: int} */
    public function preview(string $audience, string $kind, ?City $city): array
    {
        return $this->audience->count($audience, self::kindFor($audience, $kind), $city?->getKey());
    }

    /**
     * Queue a message. Refused when it would reach nobody, or when the day's
     * limit for this audience has been reached.
     *
     * @param  array{audience: string, kind: string, title_en: string, body_en: string, title_fr: string, body_fr: string, title_ln?: ?string, body_ln?: ?string, title_sw?: ?string, body_sw?: ?string, title_lua?: ?string, body_lua?: ?string}  $message
     */
    public function send(array $message, ?City $city, User $actor): Broadcast
    {
        $kind = self::kindFor($message['audience'], $message['kind']);
        $limit = (int) config('broadcasts.daily_limit', 3);

        return DB::transaction(function () use ($message, $city, $actor, $kind, $limit): Broadcast {
            // One at a time per audience, so two administrators sending at
            // once cannot both pass the daily limit.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['broadcasts:'.$message['audience']]);

            $today = Broadcast::query()->where('audience', $message['audience'])
                ->where('created_at', '>=', now()->subDay())->count();
            if ($today >= $limit) {
                throw DomainException::of(ErrorCode::RateLimited, [
                    'hint' => __('At most :count messages a day can be sent to :audience. Try again tomorrow.', [
                        'count' => $limit,
                        'audience' => $message['audience'] === 'drivers' ? __('drivers') : __('customers'),
                    ]),
                ]);
            }

            $reach = $this->audience->count($message['audience'], $kind, $city?->getKey());
            if ($reach['people'] === 0) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'audience' => [__('Nobody would receive this message. Choose another audience.')],
                ]);
            }

            $broadcast = Broadcast::create([
                'audience' => $message['audience'],
                'kind' => $kind,
                'city_id' => $city?->getKey(),
                'title_en' => $message['title_en'],
                'body_en' => $message['body_en'],
                'title_fr' => $message['title_fr'],
                'body_fr' => $message['body_fr'],
                ...Localized::values($message, ['title', 'body']),
                'status' => 'queued',
                'expected_recipients' => $reach['people'],
                'created_by' => $actor->getKey(),
                'progress_at' => now(),
            ]);

            $this->audit->record(
                action: 'broadcast.sent',
                subject: $broadcast,
                actor: $actor,
                after: [
                    'audience' => $message['audience'],
                    'kind' => $kind,
                    'city' => $city?->getAttribute('name'),
                    'title' => $message['title_en'],
                    'people' => $reach['people'],
                ],
            );

            $id = (int) $broadcast->getKey();
            DB::afterCommit(fn () => SendBroadcastBatch::dispatch($id));

            return $broadcast;
        });
    }

    /**
     * Send the next batch. Returns whether people are left.
     *
     * Every person in the batch gets the inbox entry. Pushes are handed over
     * per person; a person whose push could not be handed over is logged and
     * skipped, unless nobody's could, which means the gateway is down: then
     * the batch fails and is retried from the same place.
     */
    public function sendBatch(Broadcast $broadcast, PushGateway $gateway): bool
    {
        // A failed message waits for someone to resume it.
        if (in_array($broadcast->getAttribute('status'), ['sent', 'failed'], true)) {
            return false;
        }

        if ($broadcast->getAttribute('status') === 'queued') {
            $broadcast->forceFill(['status' => 'sending', 'started_at' => now(), 'progress_at' => now()])->save();
        }

        $size = max(1, (int) config('broadcasts.batch_size', 500));
        $app = $broadcast->getAttribute('audience') === 'drivers' ? 'driver' : 'customer';
        $ids = $this->audience->userIds(
            (string) $broadcast->getAttribute('audience'),
            (string) $broadcast->getAttribute('kind'),
            $broadcast->getAttribute('city_id') === null ? null : (int) $broadcast->getAttribute('city_id'),
            (int) $broadcast->getAttribute('cursor_user_id'),
            $size,
        );

        if ($ids === []) {
            $broadcast->forceFill(['status' => 'sent', 'finished_at' => now(), 'progress_at' => now()])->save();

            return false;
        }

        $this->keepInInboxes($broadcast, $ids);
        $phones = $this->push($broadcast, $ids, $app, $gateway);

        $broadcast->forceFill([
            'cursor_user_id' => max($ids),
            'recipients' => (int) $broadcast->getAttribute('recipients') + count($ids),
            'phones' => (int) $broadcast->getAttribute('phones') + $phones,
            'batches_done' => (int) $broadcast->getAttribute('batches_done') + 1,
            'progress_at' => now(),
        ])->save();

        if (count($ids) < $size) {
            $broadcast->forceFill(['status' => 'sent', 'finished_at' => now()])->save();

            return false;
        }

        return true;
    }

    /**
     * Carry on with a message that stopped (review M1): from the last person
     * it reached, so nobody gets it twice and nobody is left out.
     *
     * Only a message that failed, or stalled (no progress for a while), may
     * be resumed: one still going out is refused, so a second click cannot
     * start a second chain of batches beside the first (PR #60 review,
     * NF-165). The new chain is the next generation; any batch of the old
     * one that is still queued stops when it sees that.
     */
    public function resume(Broadcast $broadcast, User $actor): Broadcast
    {
        return DB::transaction(function () use ($broadcast, $actor): Broadcast {
            // One resume at a time: two administrators clicking at once
            // would otherwise both see it stalled.
            $broadcast = Broadcast::query()->whereKey($broadcast->getKey())->lockForUpdate()->firstOrFail();
            $status = (string) $broadcast->getAttribute('status');

            if ($status === 'sent') {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('This message has already gone to everyone.'),
                ]);
            }

            if ($status !== 'failed' && ! $broadcast->isStalled()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('This message is still going out. It can be resumed if it makes no progress for :minutes minutes.', [
                        'minutes' => max(1, (int) config('broadcasts.stalled_after_minutes', 10)),
                    ]),
                ]);
            }

            $generation = (int) $broadcast->getAttribute('generation') + 1;
            $broadcast->forceFill([
                'status' => 'sending',
                'finished_at' => null,
                'generation' => $generation,
                'progress_at' => now(),
            ])->save();

            $this->audit->record(
                action: 'broadcast.resumed',
                subject: $broadcast,
                actor: $actor,
                before: ['status' => $status],
                after: [
                    'from_user' => (int) $broadcast->getAttribute('cursor_user_id'),
                    'recipients_so_far' => (int) $broadcast->getAttribute('recipients'),
                    'generation' => $generation,
                ],
            );

            $id = (int) $broadcast->getKey();
            DB::afterCommit(fn () => SendBroadcastBatch::dispatch($id, $generation));

            return $broadcast;
        });
    }

    /**
     * The batch kept failing: say so in the history instead of "sending" for
     * ever. Only for the live chain: a batch of a chain someone has since
     * resumed must not stop the resumed one (PR #60 review, NF-165).
     */
    public function failed(Broadcast $broadcast, int $generation = 0): void
    {
        Broadcast::query()->whereKey($broadcast->getKey())
            ->where('generation', $generation)
            ->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'failed', 'finished_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Drivers are only ever sent service messages: there is no such thing as
     * an offer to a driver, and drivers have no offers setting.
     */
    public static function kindFor(string $audience, string $kind): string
    {
        return $audience === 'drivers' ? 'service' : ($kind === 'service' ? 'service' : 'offers');
    }

    /** @param list<int> $ids */
    private function keepInInboxes(Broadcast $broadcast, array $ids): void
    {
        $data = json_encode(['type' => 'broadcast', 'broadcast_id' => $broadcast->getAttribute('public_id')]);
        $now = now();

        // English is kept as the fallback text; the inbox shows each reader
        // the message in their language from the broadcast itself.
        DB::table('user_notifications')->insertOrIgnore(array_map(fn (int $userId): array => [
            'public_id' => (string) Str::uuid(),
            'user_id' => $userId,
            'broadcast_id' => $broadcast->getKey(),
            'type' => 'broadcast',
            'title_key' => (string) $broadcast->getAttribute('title_en'),
            'body_key' => (string) $broadcast->getAttribute('body_en'),
            'replace' => '{}',
            'data' => $data,
            'created_at' => $now,
        ], $ids));
    }

    /**
     * Each person's push is marked as handed over (user_notifications
     * .pushed_at) as soon as it is: when a crash cuts the batch short, the
     * retried batch skips the people already reached.
     *
     * @param  list<int>  $ids
     * @return int phones the message was handed over for
     */
    private function push(Broadcast $broadcast, array $ids, string $app, PushGateway $gateway): int
    {
        $pushed = DB::table('user_notifications')
            ->where('broadcast_id', $broadcast->getKey())
            ->whereIn('user_id', $ids)
            ->whereNotNull('pushed_at')
            ->pluck('user_id')->map(fn ($id): int => (int) $id)->flip()->all();
        $ids = array_values(array_filter($ids, fn (int $id): bool => ! isset($pushed[$id])));

        $users = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        $devices = DeviceToken::query()->whereIn('user_id', $ids)->where('app', $app)->whereNotNull('token')
            ->orderBy('id')->get()->groupBy('user_id');

        $now = now()->utc();
        $expires = $now->copy()->addHours(max(1, (int) config('broadcasts.push_ttl_hours', 24)));
        $phones = 0;
        $tried = 0;
        $failed = 0;
        $last = null;

        foreach ($ids as $userId) {
            $own = $devices->get($userId);
            if ($own === null || $own->isEmpty() || ! $this->flags->active('push-notifications', $users->get($userId))) {
                continue;
            }

            $deliveries = $own->map(function (DeviceToken $device) use ($broadcast): array {
                [$title, $body] = $broadcast->textFor((string) $device->getAttribute('locale'));
                $service = $device->getAttribute('push_service');

                return [
                    'device_id' => (int) $device->getKey(),
                    'service' => $service === 'fcm' || $service === 'hms'
                        ? $service
                        : ($device->getAttribute('platform') === 'huawei' ? 'hms' : 'fcm'),
                    'platform' => (string) $device->getAttribute('platform'),
                    'token' => (string) $device->getAttribute('token'),
                    'title' => $title,
                    'body' => $body,
                ];
            })->values()->all();

            $tried++;

            try {
                // The same message as SendPushNotification's
                // (docs/events/push.notification.v1).
                $gateway->publish("user:{$userId}", [
                    'schema' => 1,
                    // Fixed per message and person, so a retried batch is
                    // recognisably the same notification in the logs.
                    'id' => Uuid::uuid5(self::ID_NAMESPACE, $broadcast->getAttribute('public_id').':'.$userId)->toString(),
                    'app' => $app,
                    'created_at' => $now->toIso8601ZuluString(),
                    'expires_at' => $expires->toIso8601ZuluString(),
                    'data' => ['type' => 'broadcast', 'broadcast_id' => (string) $broadcast->getAttribute('public_id')],
                    'deliveries' => $deliveries,
                ]);
                $phones += count($deliveries);
                DB::table('user_notifications')
                    ->where('broadcast_id', $broadcast->getKey())
                    ->where('user_id', $userId)
                    ->update(['pushed_at' => now()]);
            } catch (Throwable $e) {
                $failed++;
                $last = $e;
                Log::warning('A message to many people could not be pushed to one person.', [
                    'broadcast' => $broadcast->getAttribute('public_id'),
                    'user' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($tried > 0 && $failed === $tried) {
            throw new RuntimeException('The push gateway refused every person in this batch.', 0, $last);
        }

        return $phones;
    }
}
