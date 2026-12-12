<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;

/**
 * A port (docs/architecture/service-boundaries.md): endpoints that belong to
 * another module's feature - a branch's POS connection - and decide for
 * themselves what may still be sent to them.
 *
 * The partner sender asks it before every try and before a resend, instead
 * of the app's scopes and restaurants, for an endpoint with a
 * pos_connection_id. Answered by Integrations\PosEndpointRules.
 */
interface DedicatedEndpoints
{
    /** Why this delivery may no longer be sent, or null when it may. */
    public function refusal(PartnerWebhookEndpoint $endpoint, PartnerWebhookDelivery $delivery): ?string;
}
