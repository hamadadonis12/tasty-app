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

    public const ALL = [self::ORDERS_READ, self::MENU_READ];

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
     * What a partner receives of a domain event: the same envelope and
     * fields, less what identifies people or is internal - the customer's id,
     * the driver's pay, the acting staff member and the request id
     * (docs/api/partner.md).
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public static function partnerView(array $event): array
    {
        unset($event['request_id']);
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        unset($data['customer_id'], $data['payout_centimes'], $data['payout_currency']);

        if (isset($data['actor']) && is_array($data['actor'])) {
            $data['actor'] = ['type' => (string) ($data['actor']['type'] ?? 'system')];
        }

        $event['data'] = $data;

        return $event;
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
