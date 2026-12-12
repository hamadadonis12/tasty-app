<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Partners\DedicatedEndpoints;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use App\Models\PosConnection;

/**
 * What may still be sent to a POS connection's address, checked by the
 * partner sender before every try and before a resend.
 */
final class PosEndpointRules implements DedicatedEndpoints
{
    public function refusal(PartnerWebhookEndpoint $endpoint, PartnerWebhookDelivery $delivery): ?string
    {
        $connection = PosConnection::query()->find($endpoint->getAttribute('pos_connection_id'));

        if ($connection === null || $connection->removed_at !== null) {
            return __('Not sent: this POS connection was removed.');
        }

        // "Test" works before the restaurant switches the connection on.
        if ($delivery->event_type === PosPayloads::TEST) {
            return null;
        }

        if (! $connection->isActive()) {
            return __('Not sent: this POS connection is switched off.');
        }

        if ($delivery->event_type !== PosPayloads::TEST && ! in_array($delivery->event_type, (array) $endpoint->event_types, true)) {
            return __('Not sent: the restaurant no longer sends this event to its POS.');
        }

        $oldest = now()->subMinutes(max(1, (int) config('pos.max_order_age_minutes', 30)));

        if ($delivery->event_type === PosPayloads::ORDER_CREATED && $delivery->getAttribute('created_at')?->lt($oldest)) {
            return __('Not sent: this order is too old to send to the POS now; the kitchen portal has it.');
        }

        return null;
    }
}
