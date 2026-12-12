<?php

declare(strict_types=1);

/*
 * Live support chat (close-out).
 */
return [
    'chat' => [
        // A new chat should get its first answer within this many minutes.
        'first_response_minutes' => (int) env('SUPPORT_CHAT_FIRST_RESPONSE_MINUTES', 3),
        // After that, each customer message should be answered within this.
        'reply_minutes' => (int) env('SUPPORT_CHAT_REPLY_MINUTES', 5),
        // A chat with no customer message for this long may be closed as "no reply".
        'idle_close_minutes' => (int) env('SUPPORT_CHAT_IDLE_CLOSE_MINUTES', 30),
        // The largest payment a support agent may give back on their own, in
        // minor units per currency. Above it, the finance permission is needed.
        'refund_limit_minor' => [
            'CDF' => (int) env('SUPPORT_REFUND_LIMIT_CDF', 5_000_000),
            'USD' => (int) env('SUPPORT_REFUND_LIMIT_USD', 2_000),
        ],
    ],
];
