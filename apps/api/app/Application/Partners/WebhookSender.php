<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Domain\Shared\Exceptions\DomainException;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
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

    /** @return array{sent: int, failed: int} */
    public function sendDue(?int $limit = null): array
    {
        $limit ??= max(1, (int) config('partners.webhooks.batch_size', 100));
        $sent = 0;
        $failed = 0;

        foreach ($this->claim($limit) as $delivery) {
            $this->send($delivery) ? $sent++ : $failed++;
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** The signature header for a body, as a partner checks it. */
    public static function signature(string $secret, string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Takes due deliveries and pushes their next try a little into the
     * future, so a second worker - or this one, if it dies mid-request -
     * does not send the same one at the same time.
     *
     * @return list<PartnerWebhookDelivery>
     */
    private function claim(int $limit): array
    {
        return DB::transaction(function () use ($limit): array {
            $due = PartnerWebhookDelivery::query()
                ->whereIn('status', [PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::FAILED])
                ->where('next_attempt_at', '<=', now())
                ->whereHas('endpoint', fn ($q) => $q->where('active', true)->whereNull('disabled_at'))
                ->orderBy('next_attempt_at')
                ->orderBy('id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get();

            if ($due->isNotEmpty()) {
                PartnerWebhookDelivery::query()->whereKey($due->modelKeys())
                    ->update(['next_attempt_at' => now()->addSeconds(max(30, 3 * (int) config('partners.webhooks.timeout_seconds', 5)))]);
            }

            return $due->all();
        });
    }

    private function send(PartnerWebhookDelivery $delivery): bool
    {
        $endpoint = PartnerWebhookEndpoint::query()->find($delivery->partner_webhook_endpoint_id);

        if ($endpoint === null) {
            return false;
        }

        $body = (string) json_encode($delivery->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();
        $started = hrtime(true);
        $status = null;

        try {
            $target = $this->urls->target($endpoint->url);

            $response = Http::withOptions([
                'allow_redirects' => false,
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

            $status = $response->status();
            $error = $response->successful() ? null : "HTTP {$status}";
        } catch (DomainException $e) {
            $error = (string) (collect($e->details['url'] ?? [])->first() ?? $e->getMessage());
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
        }

        $duration = (int) round((hrtime(true) - $started) / 1_000_000);

        if ($error === null) {
            $delivery->forceFill([
                'status' => PartnerWebhookDelivery::SUCCEEDED,
                'attempts' => $delivery->attempts + 1,
                'next_attempt_at' => null,
                'last_status_code' => $status,
                'last_error' => null,
                'last_duration_ms' => $duration,
                'delivered_at' => now(),
            ])->save();

            $endpoint->forceFill(['consecutive_failures' => 0, 'last_success_at' => now()])->save();

            return true;
        }

        $attempts = $delivery->attempts + 1;
        $dead = $attempts >= max(1, (int) config('partners.webhooks.max_attempts', 10));
        $wait = min(
            (int) config('partners.webhooks.retry_max_seconds', 21600),
            (int) config('partners.webhooks.retry_base_seconds', 30) * (2 ** min($attempts - 1, 16)),
        );

        $delivery->forceFill([
            'status' => $dead ? PartnerWebhookDelivery::DEAD : PartnerWebhookDelivery::FAILED,
            'attempts' => $attempts,
            'next_attempt_at' => $dead ? null : now()->addSeconds($wait),
            'last_status_code' => $status,
            'last_error' => mb_substr($error, 0, 1000),
            'last_duration_ms' => $duration,
        ])->save();

        $failures = $endpoint->consecutive_failures + 1;
        $endpoint->forceFill(['consecutive_failures' => $failures, 'last_failure_at' => now()]);

        if ($failures >= max(1, (int) config('partners.webhooks.disable_after_failures', 20)) && $endpoint->disabled_at === null) {
            $endpoint->forceFill([
                'disabled_at' => now(),
                'disabled_reason' => __('Switched off after :count failed tries in a row. Last answer: :error', ['count' => $failures, 'error' => $error]),
            ]);

            Log::warning('A partner webhook endpoint was switched off after repeated failures.', [
                'endpoint' => $endpoint->public_id,
                'failures' => $failures,
            ]);
        }

        $endpoint->save();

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
