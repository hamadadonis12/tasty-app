<?php

declare(strict_types=1);

/*
 * What the API does with push results (review F9, PR #50 review 2).
 *
 * A token reported "unregistered" is not forgotten at once. It is marked, and
 * `push:settle-results` (every ten minutes) judges each finished window of a
 * sender's results: when the sender still delivered to some phones, the
 * marked tokens are dead and are forgotten; when nearly nothing was
 * delivered, it is the sender that is broken (wrong project or key), the
 * marks are cleared, the tokens kept, and the sender stays suspect until a
 * window with normal results.
 */
return [
    'results' => [
        // Length of one judging window, in seconds.
        'window_seconds' => (int) env('PUSH_RESULTS_WINDOW_SECONDS', 600),
        // Fewer results than this in a window: too few to judge on their own.
        'min_results' => (int) env('PUSH_RESULTS_MIN_RESULTS', 20),
        // A window where at most this share was delivered, and at least
        // half came back unregistered, makes the sender suspect.
        'suspect_delivered_share' => (float) env('PUSH_RESULTS_SUSPECT_DELIVERED_SHARE', 0.02),
        // Days each push's result per phone is kept for the admin Push health page.
        'keep_days' => (int) env('PUSH_RESULTS_KEEP_DAYS', 7),
    ],

    /*
     * The push service writes a status message every minute (docs/events/
     * push.status.v1). With nothing newer than this, the Push health page
     * says it is not running (or the results reader is not).
     */
    'status' => [
        'silent_after_seconds' => (int) env('PUSH_STATUS_SILENT_AFTER_SECONDS', 300),
    ],
];
