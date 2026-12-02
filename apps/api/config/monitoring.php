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
        // The same alert is not repeated within this many minutes.
        'repeat_after_minutes' => (int) env('MONITORING_ALERT_REPEAT_MINUTES', 15),
    ],

    /*
     * Bearer token for GET /api/v1/system/metrics (Prometheus format). Empty
     * means the endpoint answers 404, so an unconfigured deployment does not
     * publish its traffic figures.
     */
    'metrics_token' => env('METRICS_TOKEN', ''),

];
