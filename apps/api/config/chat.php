<?php

declare(strict_types=1);

/*
 * Chat between an order's customer and its driver (docs/ops/order-chat.md).
 */
return [
    // Messages can be read and sent while the delivery is under way, and
    // for this many minutes after it was delivered or cancelled.
    'window_minutes_after' => (int) env('CHAT_WINDOW_MINUTES_AFTER', 30),

    // Messages are deleted this many days after they were sent (chat:prune).
    'retention_days' => (int) env('CHAT_RETENTION_DAYS', 30),

    // The longest message, in characters.
    'max_chars' => 500,

    // The most messages one delivery's chat may hold; far above a real one.
    'max_messages_per_delivery' => (int) env('CHAT_MAX_MESSAGES_PER_DELIVERY', 300),
];
