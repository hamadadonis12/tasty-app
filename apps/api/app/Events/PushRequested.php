<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A message for one person, in their inbox and as a push (tracker G-181).
 *
 * Modules send notifications through the platform's realtime feed
 * (EventBus::notify), and the feed used to call the Notifications module
 * itself. It now announces the message and Notifications sends it
 * (Notifications/PushNotifier), in-process and at once, as before.
 * $message is [title, body] as translation keys; they are translated into
 * the person's language when sent.
 */
final class PushRequested implements ModuleEvent
{
    /**
     * @param  array{0: string, 1: string}  $message
     * @param  array<string, string>  $replace
     * @param  array<string, string>  $data  must include 'type'
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $app,
        public readonly array $message,
        public readonly array $replace,
        public readonly array $data,
        public readonly bool $inbox,
    ) {}
}
