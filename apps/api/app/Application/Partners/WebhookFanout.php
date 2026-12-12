<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Application\Events\OutboxTap;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns domain events into webhook deliveries (tracker G-126).
 *
 * Reads the outbox (OutboxTap) - the same events, in the same envelope,
 * that go to Kafka (docs/events) - and writes one delivery per endpoint that
 * asked for the event's type and may see its restaurant. A partner app for
 * one restaurant never receives another restaurant's events. Sending is
 * WebhookSender's job; this only decides who gets what, once.
 */
final class WebhookFanout
{
    /** @var list<OutboxListener> */
    private array $listeners;

    /** @param  iterable<OutboxListener>  $listeners  other modules' fan-outs (the POS integration) */
    public function __construct(private readonly OutboxTap $tap, iterable $listeners = [])
    {
        $this->listeners = is_array($listeners) ? array_values($listeners) : iterator_to_array($listeners, false);
    }

    /**
     * Events older than `max_event_age_minutes` are read and marked, not
     * sent (NF-158): switching webhooks on, or a worker that was down for
     * long, does not send partners a backlog of days-old events. Partners
     * catch up from the API.
     *
     * @return int events read
     */
    public function run(?int $limit = null): int
    {
        $limit ??= max(1, (int) config('partners.webhooks.batch_size', 100));
        $oldest = now()->subMinutes(max(1, (int) config('partners.webhooks.max_event_age_minutes', 60)));

        foreach ($this->listeners as $listener) {
            $listener->tick();
        }

        return $this->tap->take($limit, function (Collection $rows) use ($oldest): void {
            $stale = $rows->filter(fn (OutboxMessage $row): bool => $row->getAttribute('created_at')?->lt($oldest) ?? false);
            $rows = $rows->diff($stale);

            if ($stale->isNotEmpty()) {
                Log::info('Partner webhooks: events too old to send were skipped.', [
                    'skipped' => $stale->count(),
                    'max_event_age_minutes' => (int) config('partners.webhooks.max_event_age_minutes', 60),
                ]);
            }

            if ($rows->isEmpty()) {
                return;
            }

            // Other modules' webhooks from the same events (the POS integration).
            foreach ($this->listeners as $listener) {
                $listener->handle($rows->values());
            }

            $endpoints = PartnerWebhookEndpoint::query()
                // A POS connection's endpoint gets the POS events, not these.
                ->whereNull('pos_connection_id')
                ->where('active', true)
                ->whereNull('disabled_at')
                ->whereHas('app', fn ($q) => $q->where('active', true))
                ->with('app')
                ->get();

            if ($endpoints->isEmpty()) {
                return;
            }

            $restaurants = $this->restaurantsByOrder($rows);
            $scopes = [];

            foreach ($rows as $row) {
                /** @var OutboxMessage $row */
                $type = (string) $row->getAttribute('type');

                if (! in_array($type, PartnerScopes::EVENT_TYPES, true)) {
                    continue;
                }

                $restaurantId = $restaurants[(string) $row->getAttribute('partition_key')] ?? null;

                foreach ($endpoints as $endpoint) {
                    $app = $endpoint->app;

                    if (! $app instanceof PartnerApp || ! in_array($type, (array) $endpoint->event_types, true)
                        || ! PartnerScopes::allowsEvent((array) $app->scopes, $type)) {
                        continue;
                    }

                    if (! array_key_exists($app->id, $scopes)) {
                        $scopes[$app->id] = $app->platform_wide ? null : PartnerApps::restaurantIdsOf($app);
                    }

                    $allowed = $scopes[$app->id];

                    if ($allowed !== null && ($restaurantId === null || ! in_array($restaurantId, $allowed, true))) {
                        continue;
                    }

                    PartnerWebhookDelivery::query()->insertOrIgnore([
                        'public_id' => (string) Str::uuid(),
                        'partner_webhook_endpoint_id' => $endpoint->id,
                        // Checked again before every try (WebhookSender).
                        'restaurant_id' => $restaurantId,
                        'event_id' => (string) $row->getAttribute('event_id'),
                        'event_type' => $type,
                        'payload' => json_encode(PartnerScopes::partnerView($row->payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'status' => PartnerWebhookDelivery::PENDING,
                        'attempts' => 0,
                        'next_attempt_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    /**
     * The restaurant of each order the events are about. Order, delivery and
     * payment events are all keyed by the order's public id.
     *
     * @param  Collection<int, OutboxMessage>  $rows
     * @return array<string, int>
     */
    private function restaurantsByOrder(Collection $rows): array
    {
        $keys = $rows->map(fn (OutboxMessage $row): string => (string) $row->getAttribute('partition_key'))
            ->filter(fn (string $key): bool => Str::isUuid($key))->unique()->values()->all();

        if ($keys === []) {
            return [];
        }

        return Order::query()->whereIn('public_id', $keys)->with('branch:id,restaurant_id')->get(['id', 'public_id', 'branch_id'])
            ->mapWithKeys(fn (Order $order): array => [(string) $order->public_id => (int) $order->branch?->getAttribute('restaurant_id')])
            ->all();
    }
}
