<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use App\Models\PosConnection;
use Illuminate\Support\Str;

/**
 * Puts a POS event in the partner webhook queue for a connection's address
 * (docs/integrations/pos-api.md, "Webhooks"). The partner sender does the
 * rest: the signature, retries with growing waits, one request at a time per
 * address, the delivery log, giving up after the last try (the "dead
 * letter", which can be sent again), and - through the ordering key - the
 * events of one order in the order they happened.
 *
 * Nothing is queued for an address that is missing, switched off, or that
 * did not ask for the event: the kitchen portal takes over those orders
 * (PosAttention), and an old order is never sent late when it comes back.
 */
final class PosWebhooks
{
    /**
     * @param  array<string, mixed>  $data
     * @return ?PartnerWebhookDelivery the delivery, or null when nothing was queued
     */
    public function queue(PosConnection $connection, string $type, array $data, ?string $orderingKey = null, ?string $eventId = null, ?int $restaurantId = null, bool $evenIfOff = false): ?PartnerWebhookDelivery
    {
        $endpoint = $connection->partner_webhook_endpoint_id === null ? null
            : PartnerWebhookEndpoint::query()->find($connection->partner_webhook_endpoint_id);

        if ($endpoint === null) {
            return null;
        }

        $wanted = in_array($type, [PosPayloads::TEST, PosPayloads::MENU_IMPORT_FINISHED], true) || in_array($type, (array) $endpoint->event_types, true);
        $on = $endpoint->active && $endpoint->disabled_at === null;

        if (! $wanted || (! $on && ! $evenIfOff)) {
            return null;
        }

        $envelope = PosPayloads::envelope($connection, $type, $data, $eventId);

        PartnerWebhookDelivery::query()->insertOrIgnore([
            'public_id' => (string) Str::uuid(),
            'partner_webhook_endpoint_id' => $endpoint->id,
            'restaurant_id' => $restaurantId ?? $connection->restaurant_id,
            'event_id' => $envelope['id'],
            'event_type' => $type,
            'ordering_key' => $orderingKey,
            'payload' => json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => PartnerWebhookDelivery::PENDING,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PartnerWebhookDelivery::query()
            ->where('partner_webhook_endpoint_id', $endpoint->id)
            ->where('event_id', $envelope['id'])
            ->first();
    }
}
