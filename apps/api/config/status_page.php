<?php

declare(strict_types=1);

/*
 * The public status page (enterprise gaps A8; docs/ops/status-page.md).
 *
 * Components are what customers recognise. An alert from Alertmanager marks
 * a component when it carries a `component` label naming it, or when its
 * name is listed under the component below. Alerts in neither (disk space,
 * backups, monitoring itself) stay internal.
 *
 * How bad an alert makes a component look follows its severity:
 * sev1 = major outage, sev2 = partial outage, sev3 = degraded.
 */
return [
    'components' => [
        'api' => [
            'name_en' => 'App and website',
            'name_fr' => 'Application et site',
            'alerts' => ['ApiDown', 'HighErrorRate', 'SlowResponses', 'DatabaseDown', 'RedisDown'],
        ],
        'ordering' => [
            'name_en' => 'Ordering and delivery',
            'name_fr' => 'Commandes et livraison',
            'alerts' => ['StrandedOrders', 'NoOrdersDuringOpeningHours', 'SlowDeliveries', 'UrgentQueueBacklog'],
        ],
        'payments' => [
            'name_en' => 'Payments',
            'name_fr' => 'Paiements',
            'alerts' => ['PaymentFailures'],
        ],
        'notifications' => [
            'name_en' => 'Notifications',
            'name_fr' => 'Notifications',
            'alerts' => ['PushNotificationsBehind'],
        ],
    ],

    'severity_states' => [
        'sev1' => 'major_outage',
        'sev2' => 'partial_outage',
        'sev3' => 'degraded',
    ],

    /*
     * Alertmanager sends alerts with this token (Authorization: Bearer).
     * Empty: the webhook is switched off and answers "not found".
     */
    'webhook_token' => env('STATUS_WEBHOOK_TOKEN'),

    // Resolved incidents stay on the page this many days.
    'resolved_days' => 14,

    // A copy of the page's data on the public storage disk, which Caddy
    // serves on the status site when the API cannot answer.
    'snapshot_path' => 'status/status.json',
];
