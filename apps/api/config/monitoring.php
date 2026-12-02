<?php

declare(strict_types=1);

return [

    // A request slower than this counts as slow.
    'slow_request_ms' => (int) env('MONITORING_SLOW_REQUEST_MS', 1000),

    // The window the alerts look back over.
    'window_minutes' => (int) env('MONITORING_WINDOW_MINUTES', 5),

    /*
     * When ops:monitor raises an alert. A rate is only judged once there is
     * enough traffic for it to mean something.
     */
    'alerts' => [
        'min_requests' => (int) env('MONITORING_MIN_REQUESTS', 50),
        'error_rate' => (float) env('MONITORING_ALERT_ERROR_RATE', 0.02),
        'slow_rate' => (float) env('MONITORING_ALERT_SLOW_RATE', 0.10),
        // Ready orders nobody is carrying, older than this many minutes.
        'stranded_order_minutes' => (int) env('MONITORING_STRANDED_ORDER_MINUTES', 10),
        'stranded_orders' => (int) env('MONITORING_ALERT_STRANDED_ORDERS', 1),
        'failed_jobs' => (int) env('MONITORING_ALERT_FAILED_JOBS', 1),
        // The newest backup in backups_path older than this is an alert
        // (audit NF-071). The nightly backup runs once a day.
        'backup_max_age_hours' => (int) env('MONITORING_BACKUP_MAX_AGE_HOURS', 26),
        // Queue backlog (audit NF-068). An alert when this many jobs are
        // ready and waiting on one queue...
        'queue_waiting' => (int) env('MONITORING_ALERT_QUEUE_WAITING', 100),
        // ...or when the oldest of them has waited longer than this many
        // seconds. Codes and driver offers must leave within a minute or so;
        // pushes and emails can wait a little longer.
        'queue_wait_seconds' => [
            'dispatch' => (int) env('MONITORING_ALERT_DISPATCH_WAIT_SECONDS', 60),
            'sms' => (int) env('MONITORING_ALERT_SMS_WAIT_SECONDS', 60),
            'notifications' => (int) env('MONITORING_ALERT_NOTIFICATIONS_WAIT_SECONDS', 300),
            'default' => (int) env('MONITORING_ALERT_DEFAULT_WAIT_SECONDS', 300),
        ],
        // Redis memory use, as a share of its cap (audit NF-083).
        'redis_memory_ratio' => (float) env('MONITORING_ALERT_REDIS_MEMORY_RATIO', 0.8),
        // The same alert is not repeated within this many minutes.
        'repeat_after_minutes' => (int) env('MONITORING_ALERT_REPEAT_MINUTES', 15),
    ],

    /*
     * Bearer token for GET /api/v1/system/metrics (Prometheus format). Empty
     * means the endpoint answers 404, so an unconfigured deployment does not
     * publish its traffic figures.
     */
    'metrics_token' => env('METRICS_TOKEN', ''),

    /*
     * Where the server's backups are visible to the app (read-only), so
     * ops:monitor can say when one is missing or failed. Not checked when the
     * folder does not exist, e.g. on a laptop.
     */
    'backups_path' => env('MONITORING_BACKUPS_PATH', '/backups'),

    /*
     * The public health probe answers only "ready" or "degraded" in
     * production; which component failed is for operators, not strangers
     * (audit NF-019). Detail stays on locally, where scripts read it.
     */
    'public_health_detail' => (bool) env('MONITORING_PUBLIC_HEALTH_DETAIL', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),

];
