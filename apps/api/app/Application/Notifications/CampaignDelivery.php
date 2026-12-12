<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Features\FeatureFlags;
use App\Jobs\SendCampaignSms;
use App\Models\DeviceToken;
use App\Models\MarketingCampaign;
use App\Models\MarketingMessage;
use App\Models\MarketingRun;
use App\Models\MarketingVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sending a campaign to customers, one person at a time (close-out:
 * marketing and push).
 *
 * For each person, under a lock on that person (so two campaigns going out
 * at once cannot both slip past the weekly limit):
 *
 * 1. Already handled in this sending (or for this trigger)? Nothing to do:
 *    a retried batch never sends twice.
 * 2. The weekly limit: if they already received the campaign's limit of
 *    marketing messages in the last seven days, it is skipped ("capped").
 * 3. Quiet hours in their own time zone: the message is held back
 *    ("deferred") until the quiet hours end, and released then by
 *    `marketing:tick` - asking again whether they still agree to offers and
 *    are under the limit.
 * 4. Otherwise it goes: into their in-app inbox, as a push to each of their
 *    phones in that phone's language (through the outbox and Kafka when set
 *    up), and by SMS only when the campaign asks for it and SMS is set up.
 *
 * Which A/B variant a person gets is fixed by the campaign and the person,
 * so a resumed or repeated sending gives them the same one.
 *
 * Test sends skip the agreement, the limit and quiet hours - they only ever
 * go to the staff accounts on the test list - and are never counted in the
 * campaign's results.
 */
final class CampaignDelivery
{
    public function __construct(
        private readonly CampaignAudience $audience,
        private readonly CampaignPushChannel $push,
        private readonly FeatureFlags $flags,
    ) {}

    /**
     * The next batch of a run. Returns whether people are left.
     */
    public function sendRunBatch(MarketingRun $run): bool
    {
        if (in_array($run->getAttribute('status'), ['sent', 'failed', 'cancelled'], true)) {
            return false;
        }

        /** @var MarketingCampaign $campaign */
        $campaign = $run->campaign()->with(['variants', 'segment'])->firstOrFail();

        if (in_array($campaign->getAttribute('status'), ['paused', 'cancelled'], true)) {
            // Paused: the run waits where it is; resuming queues it again.
            return false;
        }

        if ($run->getAttribute('status') === 'queued') {
            $run->forceFill(['status' => 'sending', 'started_at' => now(), 'progress_at' => now()])->save();
        }

        $size = max(1, (int) config('marketing.batch_size', 500));
        $rules = self::rulesOf($campaign);
        $ids = $this->audience->userIds($rules, (int) $run->getAttribute('cursor_user_id'), $size);

        if ($ids !== []) {
            $this->sendTo($campaign, $ids, $run, null, false);
        }

        $run->forceFill([
            'cursor_user_id' => $ids === [] ? $run->getAttribute('cursor_user_id') : max($ids),
            'batches_done' => (int) $run->getAttribute('batches_done') + ($ids === [] ? 0 : 1),
            'progress_at' => now(),
        ])->save();

        if (count($ids) < $size) {
            $run->forceFill(['status' => 'sent', 'finished_at' => now()])->save();
            $this->finishCampaignIfDone($campaign);

            return false;
        }

        return true;
    }

    /**
     * An automated campaign's people for this round.
     *
     * @param  list<array{user_id: int, key: string}>  $people
     * @return int messages handled (sent, held back or skipped)
     */
    public function sendTriggered(MarketingCampaign $campaign, array $people): int
    {
        $byKey = [];
        foreach ($people as $person) {
            $byKey[$person['user_id']] = $person['key'];
        }

        return $this->sendTo($campaign, array_keys($byKey), null, $byKey, false);
    }

    /**
     * A test send to staff accounts on the test list. Not counted in results.
     *
     * @param  list<int>  $userIds
     */
    public function sendTest(MarketingCampaign $campaign, array $userIds): int
    {
        return $this->sendTo($campaign, $userIds, null, null, true);
    }

    /**
     * Release held-back messages whose quiet hours are over.
     *
     * @return array{sent: int, skipped: int}
     */
    public function releaseDeferred(int $limit = 500): array
    {
        $due = MarketingMessage::query()
            ->where('status', 'deferred')
            ->where('deliver_after', '<=', now())
            ->orderBy('deliver_after')
            ->limit($limit)
            ->get();

        $sent = 0;
        $skipped = 0;
        $maxAge = now()->subHours(max(1, (int) config('marketing.defer_max_hours', 18)));

        foreach ($due->groupBy('campaign_id') as $messages) {
            /** @var MarketingCampaign|null $campaign */
            $campaign = MarketingCampaign::query()->with('variants')->find($messages->first()?->getAttribute('campaign_id'));
            if ($campaign === null) {
                continue;
            }

            $stopped = in_array($campaign->getAttribute('status'), ['cancelled'], true);
            $reachable = array_flip($this->audience->stillReachable($messages->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all()));
            $profiles = $this->audience->profiles(array_keys($reachable));
            $devices = $this->devices(array_keys($reachable));

            foreach ($messages as $message) {
                $userId = (int) $message->getAttribute('user_id');
                $reason = match (true) {
                    $stopped => 'campaign_stopped',
                    ! isset($reachable[$userId]) => 'no_consent',
                    $message->getAttribute('created_at')?->lt($maxAge) ?? false => 'expired',
                    default => null,
                };

                if ($reason !== null) {
                    $message->forceFill(['status' => 'skipped', 'skip_reason' => $reason])->save();
                    $skipped++;

                    continue;
                }

                $outcome = $this->deliverOne($campaign, $userId, $profiles[$userId] ?? null, $devices->get($userId) ?? collect(), null, null, false, $message);
                $outcome === 'sent' ? $sent++ : ($outcome === 'skipped' ? $skipped++ : null);
            }
        }

        return ['sent' => $sent, 'skipped' => $skipped];
    }

    /**
     * Which variant a person gets: fixed per campaign and person.
     *
     * @param  Collection<int, MarketingVariant>  $variants
     */
    public static function variantFor(string $campaignPublicId, int $userId, Collection $variants): MarketingVariant
    {
        $slot = crc32($campaignPublicId.':'.$userId) % 100;
        $upTo = 0;
        foreach ($variants as $variant) {
            $upTo += (int) $variant->getAttribute('split_percent');
            if ($slot < $upTo) {
                return $variant;
            }
        }

        return $variants->last() ?? throw new \LogicException('A campaign has no variants.');
    }

    /**
     * Whether it is quiet hours for someone in this time zone now, and if so
     * when they end (UTC).
     */
    public static function quietUntil(MarketingCampaign $campaign, string $timezone, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        if (! $campaign->getAttribute('respect_quiet_hours')) {
            return null;
        }

        $start = (int) $campaign->getAttribute('quiet_start');
        $end = (int) $campaign->getAttribute('quiet_end');
        if ($start === $end) {
            return null;
        }

        try {
            $local = ($now ?? CarbonImmutable::now())->setTimezone($timezone);
        } catch (Throwable) {
            $local = ($now ?? CarbonImmutable::now())->setTimezone('Africa/Kinshasa');
        }

        $minute = $local->hour * 60 + $local->minute;
        $quiet = $start < $end ? ($minute >= $start && $minute < $end) : ($minute >= $start || $minute < $end);

        if (! $quiet) {
            return null;
        }

        $until = $local->startOfDay()->addMinutes($end);
        if ($until->lte($local)) {
            $until = $until->addDay();
        }

        return $until->utc();
    }

    /**
     * Replaces the personal tokens in a text: {first_name}.
     */
    public static function personalise(string $text, string $firstName, string $locale): string
    {
        $fallback = (array) config('marketing.first_name_fallback', []);
        $name = $firstName !== '' ? $firstName : (string) ($fallback[str_starts_with($locale, 'en') ? 'en' : 'fr'] ?? '');

        return trim((string) preg_replace('/\s{2,}/u', ' ', str_replace('{first_name}', $name, $text)));
    }

    /** @return array<string, mixed> */
    public static function rulesOf(MarketingCampaign $campaign): array
    {
        $segment = $campaign->getRelationValue('segment') ?? $campaign->segment()->first();

        return $segment === null ? [] : SegmentRules::normalise((array) $segment->getAttribute('rules'));
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<int, string>|null  $triggerKeys
     */
    private function sendTo(MarketingCampaign $campaign, array $userIds, ?MarketingRun $run, ?array $triggerKeys, bool $test): int
    {
        if ($userIds === []) {
            return 0;
        }

        $profiles = $this->audience->profiles($userIds);
        $devices = $this->devices($userIds);
        $handled = 0;

        foreach ($userIds as $userId) {
            if (! $test && ! isset($profiles[$userId])) {
                continue;
            }

            $outcome = $this->deliverOne($campaign, $userId, $profiles[$userId] ?? null, $devices->get($userId) ?? collect(), $run, $triggerKeys[$userId] ?? null, $test, null);
            if ($outcome !== 'already') {
                $handled++;
            }
        }

        return $handled;
    }

    /**
     * @param  array{customer_id: int, first_name: string, timezone: string, phone: ?string}|null  $profile
     * @param  Collection<int, DeviceToken>  $devices
     * @return 'sent'|'deferred'|'skipped'|'already'
     */
    private function deliverOne(MarketingCampaign $campaign, int $userId, ?array $profile, Collection $devices, ?MarketingRun $run, ?string $triggerKey, bool $test, ?MarketingMessage $held): string
    {
        $variant = self::variantFor((string) $campaign->getAttribute('public_id'), $userId, $campaign->getRelationValue('variants') ?? $campaign->variants()->get());
        $locale = (string) ($devices->first()?->getAttribute('locale') ?? 'fr');
        $timezone = $profile['timezone'] ?? 'Africa/Kinshasa';
        $smsTo = null;

        $outcome = DB::transaction(function () use ($campaign, $userId, $profile, $devices, $run, $triggerKey, $test, $held, $variant, $locale, $timezone, &$smsTo): string {
            // One person at a time across every campaign: the weekly limit
            // is read and written under this lock.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['marketing:user:'.$userId]);

            if ($held !== null) {
                $message = MarketingMessage::query()->whereKey($held->getKey())->lockForUpdate()->first();
                if ($message === null || $message->getAttribute('status') !== 'deferred') {
                    return 'already';
                }
            } else {
                $existing = MarketingMessage::query()
                    ->where('campaign_id', $campaign->getKey())
                    ->where('user_id', $userId)
                    ->when($run !== null, fn ($q) => $q->where('run_id', $run?->getKey()))
                    ->when($run === null && $triggerKey !== null, fn ($q) => $q->where('trigger_key', $triggerKey))
                    ->exists();
                if (! $test && ($run !== null || $triggerKey !== null) && $existing) {
                    return 'already';
                }

                $message = new MarketingMessage([
                    'campaign_id' => $campaign->getKey(),
                    'run_id' => $run?->getKey(),
                    'variant_id' => $variant->getKey(),
                    'user_id' => $userId,
                    'customer_id' => $profile['customer_id'] ?? null,
                    'trigger_key' => $test ? null : $triggerKey,
                    'is_test' => $test,
                    'locale' => mb_substr($locale, 0, 8),
                    'created_at' => now(),
                ]);
            }

            if (! $test) {
                $sentThisWeek = MarketingMessage::query()
                    ->where('user_id', $userId)
                    ->where('status', 'sent')
                    ->where('is_test', false)
                    ->where('sent_at', '>=', now()->subDays(7))
                    ->count();

                if ($sentThisWeek >= (int) $campaign->getAttribute('frequency_cap')) {
                    $message->forceFill(['status' => 'skipped', 'skip_reason' => 'capped'])->save();

                    return 'skipped';
                }

                $quietUntil = self::quietUntil($campaign, $timezone);
                if ($quietUntil !== null) {
                    $message->forceFill(['status' => 'deferred', 'deliver_after' => $quietUntil])->save();

                    return 'deferred';
                }
            }

            $message->forceFill(['status' => 'sent', 'sent_at' => now()])->save();

            [$title, $body] = $variant->textFor($locale);
            $first = (string) ($profile['first_name'] ?? '');
            $title = ($test ? '[Test] ' : '').self::personalise($title, $first, $locale);
            $body = self::personalise($body, $first, $locale);
            $data = $this->data($campaign, $message);

            if ($campaign->getAttribute('channel_inbox')) {
                DB::table('user_notifications')->insert([
                    'public_id' => (string) Str::uuid(),
                    'user_id' => $userId,
                    'type' => 'campaign',
                    'title_key' => $title,
                    'body_key' => $body,
                    'replace' => '{}',
                    'data' => json_encode($data),
                    'created_at' => now(),
                ]);
            }

            if ($campaign->getAttribute('channel_push')) {
                $phones = $this->pushTo($userId, $message, $variant, $devices, $first, $test, $data);
                $message->forceFill(['phones' => $phones])->save();
            }

            if ($campaign->getAttribute('channel_sms') && config('marketing.sms_enabled') && ($profile['phone'] ?? null) !== null) {
                $smsTo = (int) $message->getKey();
            }

            return 'sent';
        });

        if ($smsTo !== null) {
            SendCampaignSms::dispatch($smsTo);
        }

        return $outcome;
    }

    /**
     * @param  Collection<int, DeviceToken>  $devices
     * @param  array<string, string>  $data
     * @return int phones the push was handed over for
     */
    private function pushTo(int $userId, MarketingMessage $message, MarketingVariant $variant, Collection $devices, string $firstName, bool $test, array $data): int
    {
        if ($devices->isEmpty() || ! $this->flags->active('push-notifications', User::query()->find($userId))) {
            return 0;
        }

        $deliveries = $devices->map(function (DeviceToken $device) use ($variant, $firstName, $test): array {
            $locale = (string) $device->getAttribute('locale');
            [$title, $body] = $variant->textFor($locale);
            $service = $device->getAttribute('push_service');

            return [
                'device_id' => (int) $device->getKey(),
                'service' => $service === 'fcm' || $service === 'hms'
                    ? $service
                    : ($device->getAttribute('platform') === 'huawei' ? 'hms' : 'fcm'),
                'platform' => (string) $device->getAttribute('platform'),
                'token' => (string) $device->getAttribute('token'),
                'title' => ($test ? '[Test] ' : '').self::personalise($title, $firstName, $locale),
                'body' => self::personalise($body, $firstName, $locale),
            ];
        })->values()->all();

        $now = now()->utc();

        try {
            $this->push->send($userId, [
                'schema' => 1,
                'id' => (string) $message->getAttribute('public_id'),
                'app' => 'customer',
                'created_at' => $now->toIso8601ZuluString(),
                'expires_at' => $now->copy()->addHours(max(1, (int) config('marketing.push_ttl_hours', 12)))->toIso8601ZuluString(),
                'data' => $data,
                'deliveries' => $deliveries,
            ]);
        } catch (Throwable $e) {
            Log::warning('A campaign push could not be handed over; the message stays in the inbox.', [
                'message' => $message->getAttribute('public_id'),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        return count($deliveries);
    }

    /** @return array<string, string> */
    private function data(MarketingCampaign $campaign, MarketingMessage $message): array
    {
        return array_filter([
            'type' => 'campaign',
            'campaign_id' => (string) $campaign->getAttribute('public_id'),
            'campaign_message_id' => (string) $message->getAttribute('public_id'),
            'deep_link_type' => (string) $campaign->getAttribute('deep_link_type'),
            'deep_link_target' => (string) $campaign->getAttribute('deep_link_target'),
            'image' => (string) $campaign->getAttribute('image_url'),
        ], fn (string $value): bool => $value !== '');
    }

    /**
     * @param  list<int>  $userIds
     * @return Collection<int, Collection<int, DeviceToken>>
     */
    private function devices(array $userIds): Collection
    {
        return DeviceToken::query()->whereIn('user_id', $userIds)->where('app', 'customer')->whereNotNull('token')
            ->orderByDesc('last_seen_at')->orderBy('id')->get()
            ->groupBy('user_id')
            ->mapWithKeys(fn ($tokens, $userId): array => [(int) $userId => collect($tokens->all())])
            ->toBase();
    }

    private function finishCampaignIfDone(MarketingCampaign $campaign): void
    {
        $campaign->refresh();

        $done = match ($campaign->getAttribute('type')) {
            'one_off' => true,
            'recurring' => $campaign->getAttribute('next_run_at') === null,
            default => false,
        };

        if ($done && $campaign->getAttribute('status') === 'running') {
            $campaign->forceFill(['status' => 'completed'])->save();
        }
    }
}
