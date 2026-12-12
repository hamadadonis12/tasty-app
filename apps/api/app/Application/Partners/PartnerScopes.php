<?php

declare(strict_types=1);

namespace App\Application\Partners;

/**
 * What a partner app may read, and which events it may subscribe to
 * (tracker G-126). docs/api/partner.md lists the same.
 */
final class PartnerScopes
{
    public const ORDERS_READ = 'orders:read';

    public const MENU_READ = 'menu:read';

    /**
     * A POS provider (docs/integrations/pos-api.md): may be chosen for a
     * branch's POS connection, and its keys may call the POS API for the
     * locations connected to it - never other restaurants' data.
     */
    public const POS = 'pos:integrate';

    public const ALL = [self::ORDERS_READ, self::MENU_READ, self::POS];

    /** The scope an app needs to receive each event type: they are all about orders. */
    public const EVENT_SCOPES = [
        'order.placed' => self::ORDERS_READ,
        'order.status_changed' => self::ORDERS_READ,
        'delivery.created' => self::ORDERS_READ,
        'delivery.assigned' => self::ORDERS_READ,
        'delivery.stage_changed' => self::ORDERS_READ,
        'payment.status_changed' => self::ORDERS_READ,
    ];

    /**
     * Whether an app with these scopes may receive this event type.
     *
     * @param  list<string>|array<int, string>  $scopes
     */
    public static function allowsEvent(array $scopes, string $type): bool
    {
        $needed = self::EVENT_SCOPES[$type] ?? null;

        return $needed !== null && in_array($needed, $scopes, true);
    }

    /**
     * The fields of each event's `data` a partner receives (review of PR #60).
     *
     * A list of what is sent, not of what is held back, so a field added to
     * an internal event later is not sent to partners until it is added here
     * and to its partner schema (docs/api/partner-events, which a test checks
     * against this list). Left out: the customer's id, the driver's id (the
     * same driver across restaurants would let partners follow one person),
     * the driver's pay, and which staff member acted.
     */
    public const PARTNER_FIELDS = [
        'order.placed' => [
            'order_id', 'reference', 'branch_id', 'restaurant_id', 'currency', 'subtotal_centimes', 'delivery_fee_centimes',
            'busy_fee_centimes', 'small_order_fee_centimes', 'tax_centimes', 'tax_inclusive', 'discount_centimes', 'total_centimes',
            'tip_centimes', 'items', 'placed_at', 'scheduled_for',
        ],
        'order.status_changed' => ['order_id', 'reference', 'branch_id', 'from', 'to', 'cancellation_code', 'actor'],
        'delivery.created' => ['delivery_id', 'order_id', 'stage'],
        'delivery.assigned' => ['delivery_id', 'order_id'],
        'delivery.stage_changed' => ['delivery_id', 'order_id', 'from', 'to', 'actor'],
        'payment.status_changed' => ['payment_id', 'order_id', 'from', 'to', 'provider', 'method', 'amount_centimes', 'currency', 'purpose'],
    ];

    /** The version of the partner event formats (docs/api/partner-events). */
    public const PARTNER_VERSION = 1;

    /** The partner schema an event type is sent in: "partner.order.placed.v1". */
    public static function partnerSchema(string $type): string
    {
        return 'partner.'.$type.'.v'.self::PARTNER_VERSION;
    }

    /**
     * What a partner receives of a domain event: the envelope, less the
     * request id, with its own schema name, and of `data` only the fields
     * in PARTNER_FIELDS; an actor says only what kind it was. Described by
     * the schemas in docs/api/partner-events (docs/api/partner.md).
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public static function partnerView(array $event): array
    {
        $type = (string) ($event['type'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $data = array_intersect_key($data, array_flip(self::PARTNER_FIELDS[$type] ?? []));

        if (isset($data['actor']) && is_array($data['actor'])) {
            $data['actor'] = ['type' => (string) ($data['actor']['type'] ?? 'system')];
        }

        return [
            'schema' => self::partnerSchema($type),
            'envelope' => $event['envelope'] ?? 1,
            'id' => $event['id'] ?? null,
            'type' => $type,
            'version' => self::PARTNER_VERSION,
            'occurred_at' => $event['occurred_at'] ?? null,
            'aggregate' => $event['aggregate'] ?? null,
            'data' => $data,
        ];
    }

    /** Domain events a webhook endpoint may receive (docs/events). */
    public const EVENT_TYPES = [
        'order.placed',
        'order.status_changed',
        'delivery.created',
        'delivery.assigned',
        'delivery.stage_changed',
        'payment.status_changed',
    ];
}
