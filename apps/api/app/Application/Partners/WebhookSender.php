<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Domain\Shared\Exceptions\DomainException;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends webhook deliveries to partners (tracker G-126).
 *
 * Each request is a POST of the event's JSON envelope, signed:
 *
 *   TastyLife-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, "<t>.<body>")>
 *
 * plus TastyLife-Event-Id, TastyLife-Event-Type and TastyLife-Delivery-Id
 * (docs/api/partner.md). A 2xx answer within the timeout is success; anything
 * else is tried again later, waiting longer each time, and given up after
 * `max_attempts`. An endpoint failing `disable_after_failures` tries in a row
 * is switched off and the administrators can see why.
 *
 * The address is checked and pinned before every request (WebhookUrlGuard):
 * a name that now resolves to a private address is refused, not called.
 */
final class WebhookSender
{
    public const SIGNATURE_HEADER = 'TastyLife-Signature';

    public function __construct(private readonly WebhookUrlGuard $urls) {}

    /**
     * Sends what is due: to several endpoints at once, never two requests to
     * one endpoint at once (NF-157).
     *
     * Each delivery is claimed on its own (SKIP LOCKED, in a short
     * transaction) with a lease long enough for its request, so two
     * workers - the partner-webhooks container and the scheduler's safety
     * net - can never hold the same delivery at once, and nothing waits in a
     * worker's memory while its lease runs out. The result is written only if
     * the lease is still this worker's (a guarded update): a worker that lost
     * its lease changes nothing.
     *
     * A wave takes the oldest due delivery of up to `concurrency` different
     * endpoints and sends them together, so a wave lasts as long as its
     * slowest answer - at most the request timeout - not their sum. One slow
     * or dead partner cannot hold up the others: an endpoint gets at most
     * `per_endpoint_per_round` deliveries a round, and after a failure it
     * gets no more this round. A round is bounded: `batch_size` deliveries in
     * waves of `concurrency`, each wave at most the timeout.
     *
     * @return array{sent: int, failed: int}
     */
    public function sendDue(?int $limit = null): array
    {
        $limit ??= max(1, (int) config('partners.webhooks.batch_size', 100));
        $perEndpoint = max(1, (int) config('partners.webhooks.per_endpoint_per_round', 10));
        $parallel = max(1, (int) config('partners.webhooks.concurrency', 8));
        $sent = 0;
        $failed = 0;
        $handled = 0;
        $used = [];
        $resting = [];

        while ($handled < $limit) {
            /** @var array<int, array{0: PartnerWebhookDelivery, 1: Carbon, 2: PartnerWebhookEndpoint}> $wave endpoint id => claim */
            $wave = [];

            while (count($wave) < $parallel && $handled < $limit) {
                $full = array_keys(array_filter($used, fn (int $n): bool => $n >= $perEndpoint));
                $claimed = $this->claimOne(array_values(array_unique(array_merge($resting, $full, array_keys($wave)))));

                if ($claimed === null) {
                    break;
                }

                $handled++;

                // Set aside while claiming: its app may no longer receive it.
                if ($claimed === self::SET_ASIDE) {
                    continue;
                }

                $endpointId = $claimed[2]->id;
                $wave[$endpointId] = $claimed;
                $used[$endpointId] = ($used[$endpointId] ?? 0) + 1;
            }

            if ($wave === []) {
                break;
            }

            foreach ($this->sendWave($wave) as $endpointId => $ok) {
                if ($ok) {
                    $sent++;
                } else {
                    $failed++;
                    $resting[] = $endpointId;
                }
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** The signature header for a body, as a partner checks it. */
    public static function signature(string $secret, string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * How long a claim lasts: its wave - the name lookups of every endpoint
     * in it, then one request each, at once - with room to spare.
     */
    public static function leaseSeconds(): int
    {
        $timeout = max(1, (int) config('partners.webhooks.timeout_seconds', 5));
        $parallel = max(1, (int) config('partners.webhooks.concurrency', 8));

        return max(60, (4 + $parallel) * $timeout + 30);
    }

    /** What claimOne answers for a delivery it set aside instead of leasing. */
    private const SET_ASIDE = 'set-aside';

    /**
     * Takes the oldest due delivery of an endpoint and app that are switched
     * on (and not one of $skip), and leases it: its next try moves past the
     * lease, which is also the token the result is saved against.
     *
     * The app's scopes and restaurants are checked again here, not only when
     * the event was fanned out (review of PR #60): a delivery its app may no
     * longer receive - the scope or the restaurant was taken away since - is
     * set aside as dead, with why, and never sent or tried again.
     *
     * @param  list<int>  $skip  endpoint ids
     * @return array{0: PartnerWebhookDelivery, 1: Carbon, 2: PartnerWebhookEndpoint}|self::SET_ASIDE|null
     */
    private function claimOne(array $skip): array|string|null
    {
        return DB::transaction(function () use ($skip): array|string|null {
            $delivery = PartnerWebhookDelivery::query()
                ->whereIn('status', [PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::FAILED])
                ->where('next_attempt_at', '<=', now())
                ->whereHas('endpoint', fn ($q) => $q->where('active', true)->whereNull('disabled_at')
                    // A switched-off partner app gets nothing more, queued or retried (review of PR #48).
                    ->whereHas('app', fn ($a) => $a->where('active', true)))
                ->when($skip !== [], fn ($q) => $q->whereNotIn('partner_webhook_endpoint_id', $skip))
                ->orderBy('next_attempt_at')
                ->orderBy('id')
                ->limit(1)
                ->lock('for update skip locked')
                ->first();

            if ($delivery === null) {
                return null;
            }

            $endpoint = PartnerWebhookEndpoint::query()->with('app')->findOrFail($delivery->partner_webhook_endpoint_id);
            $app = $endpoint->getRelationValue('app');
            $refusal = $app instanceof PartnerApp ? PartnerApps::refusal($app, $delivery->event_type, $delivery->restaurant_id) : null;

            if ($refusal !== null) {
                $delivery->forceFill([
                    'status' => PartnerWebhookDelivery::DEAD,
                    'next_attempt_at' => null,
                    'last_error' => $refusal,
                ])->save();

                return self::SET_ASIDE;
            }

            // Whole microseconds dropped, so the token compares equal once stored.
            $lease = now()->addSeconds(self::leaseSeconds())->startOfSecond();
            $delivery->forceFill(['next_attempt_at' => $lease])->save();

            return [$delivery, $lease, $endpoint];
        });
    }

    /**
     * Sends one wave - one delivery per endpoint - at once, and saves each
     * answer.
     *
     * @param  array<int, array{0: PartnerWebhookDelivery, 1: Carbon, 2: PartnerWebhookEndpoint}>  $wave  endpoint id => claim
     * @return array<int, bool> endpoint id => whether its delivery was taken
     */
    private function sendWave(array $wave): array
    {
        $results = [];
        $targets = [];

        // The address is checked and pinned first: one refused is not called.
        foreach ($wave as $endpointId => [$delivery, $lease, $endpoint]) {
            try {
                $targets[$endpointId] = $this->urls->target($endpoint->url);
            } catch (DomainException $e) {
                $results[$endpointId] = $this->record($delivery, $lease, $endpoint, null, (string) (collect($e->details['url'] ?? [])->first() ?? $e->getMessage()), 0);
            } catch (Throwable $e) {
                $results[$endpointId] = $this->record($delivery, $lease, $endpoint, null, mb_substr($e->getMessage(), 0, 500), 0);
            }
        }

        if ($targets === []) {
            return $results;
        }

        $started = hrtime(true);
        $answers = Http::pool(function (Pool $pool) use ($wave, $targets): void {
            foreach ($targets as $endpointId => $target) {
                [$delivery, , $endpoint] = $wave[$endpointId];
                $this->request($pool->as((string) $endpointId), $delivery, $endpoint, $target);
            }
        });
        $waited = (int) round((hrtime(true) - $started) / 1_000_000);

        foreach (array_keys($targets) as $endpointId) {
            [$delivery, $lease, $endpoint] = $wave[$endpointId];
            $answer = $answers[(string) $endpointId] ?? null;

            if ($answer instanceof Response) {
                $seconds = $answer->transferStats?->getTransferTime();
                $results[$endpointId] = $this->record($delivery, $lease, $endpoint, $answer->status(),
                    $answer->successful() ? null : "HTTP {$answer->status()}",
                    $seconds === null ? $waited : (int) round($seconds * 1000));
            } else {
                $results[$endpointId] = $this->record($delivery, $lease, $endpoint, null,
                    $answer instanceof Throwable ? mb_substr($answer->getMessage(), 0, 500) : 'No answer', $waited);
            }
        }

        return $results;
    }

    /**
     * One signed request, to the address that was checked.
     *
     * @param  array{host: string, port: int, ip: string}  $target
     */
    private function request(PendingRequest $http, PartnerWebhookDelivery $delivery, PartnerWebhookEndpoint $endpoint, array $target): void
    {
        $body = (string) json_encode($delivery->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();

        $http->withOptions([
            'allow_redirects' => false,
            // Never through a proxy: a proxy would resolve the name itself
            // and the pinned address below would no longer apply.
            'proxy' => '',
            // Resolve, then connect: the request goes to the address that
            // was checked, whatever the name answers a second time.
            'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".(str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'])]],
        ])
            ->timeout(max(1, (int) config('partners.webhooks.timeout_seconds', 5)))
            ->connectTimeout(max(1, (int) config('partners.webhooks.timeout_seconds', 5)))
            ->withUserAgent('TastyLife-Webhooks/1')
            ->withHeaders([
                self::SIGNATURE_HEADER => self::signature($endpoint->secret, $body, $timestamp),
                'TastyLife-Event-Id' => $delivery->event_id,
                'TastyLife-Event-Type' => $delivery->event_type,
                'TastyLife-Delivery-Id' => $delivery->public_id,
            ])
            ->withBody($body, 'application/json')
            ->post($endpoint->url);
    }

    /**
     * Saves one try's result, if the lease is still this worker's.
     *
     * @return bool whether the partner took it
     */
    private function record(PartnerWebhookDelivery $delivery, Carbon $lease, PartnerWebhookEndpoint $endpoint, ?int $status, ?string $error, int $duration): bool
    {
        $attempts = $delivery->attempts + 1;

        // Saved only while the lease is still ours: same attempts, same token.
        $mine = fn () => PartnerWebhookDelivery::query()
            ->whereKey($delivery->id)
            ->whereIn('status', [PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::FAILED])
            ->where('attempts', $delivery->attempts)
            ->where('next_attempt_at', $lease);

        if ($error === null) {
            $saved = $mine()->update([
                'status' => PartnerWebhookDelivery::SUCCEEDED,
                'attempts' => $attempts,
                'next_attempt_at' => null,
                'last_status_code' => $status,
                'last_error' => null,
                'last_duration_ms' => $duration,
                'delivered_at' => now(),
                'updated_at' => now(),
            ]);

            if ($saved === 1) {
                PartnerWebhookEndpoint::query()->whereKey($endpoint->id)
                    ->update(['consecutive_failures' => 0, 'last_success_at' => now(), 'updated_at' => now()]);
            }

            return true;
        }

        $dead = $attempts >= max(1, (int) config('partners.webhooks.max_attempts', 10));
        $wait = min(
            (int) config('partners.webhooks.retry_max_seconds', 21600),
            (int) config('partners.webhooks.retry_base_seconds', 30) * (2 ** min($attempts - 1, 16)),
        );

        $saved = $mine()->update([
            'status' => $dead ? PartnerWebhookDelivery::DEAD : PartnerWebhookDelivery::FAILED,
            'attempts' => $attempts,
            'next_attempt_at' => $dead ? null : now()->addSeconds($wait),
            'last_status_code' => $status,
            'last_error' => mb_substr($error, 0, 1000),
            'last_duration_ms' => $duration,
            'updated_at' => now(),
        ]);

        // A try whose lease was lost was not ours to count.
        if ($saved !== 1) {
            return false;
        }

        // Counted in the database, so two workers cannot lose a failure or count one twice.
        PartnerWebhookEndpoint::query()->whereKey($endpoint->id)->update([
            'consecutive_failures' => DB::raw('consecutive_failures + 1'),
            'last_failure_at' => now(),
            'updated_at' => now(),
        ]);

        $threshold = max(1, (int) config('partners.webhooks.disable_after_failures', 20));
        $failures = (int) PartnerWebhookEndpoint::query()->whereKey($endpoint->id)->value('consecutive_failures');

        $switchedOff = PartnerWebhookEndpoint::query()->whereKey($endpoint->id)
            ->whereNull('disabled_at')
            ->where('consecutive_failures', '>=', $threshold)
            ->update([
                'disabled_at' => now(),
                'disabled_reason' => __('Switched off after :count failed tries in a row. Last answer: :error', ['count' => $failures, 'error' => $error]),
                'updated_at' => now(),
            ]);

        if ($switchedOff === 1) {
            Log::warning('A partner webhook endpoint was switched off after repeated failures.', [
                'endpoint' => $endpoint->public_id,
                'failures' => $failures,
            ]);
        }

        return false;
    }

    /** Deliveries older than the retention period, removed in slices. */
    public function prune(int $limit = 5_000): int
    {
        $before = now()->subDays(max(1, (int) config('partners.webhooks.keep_days', 30)));

        return DB::delete(
            'delete from partner_webhook_deliveries where id in (
                select id from partner_webhook_deliveries where created_at < ? and status in (?, ?) order by id limit ?
            )',
            [$before, PartnerWebhookDelivery::SUCCEEDED, PartnerWebhookDelivery::DEAD, $limit],
        );
    }
}
