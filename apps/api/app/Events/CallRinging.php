<?php

declare(strict_types=1);

namespace App\Events;

/**
 * Someone is calling in the app (docs/ops/in-app-calls.md): Fulfilment, which
 * owns the call, asks Notifications to make the other person's phone ring
 * even when the app is closed - an iPhone through Apple's call push
 * (PushKit), Android through a high-priority Firebase message.
 *
 * Plain values only: the caller's first name, never a number.
 */
final class CallRinging implements ModuleEvent
{
    public function __construct(
        public readonly int $calleeUserId,
        /** 'customer' or 'driver': the app that should ring. */
        public readonly string $app,
        public readonly string $callId,
        public readonly string $callerName,
        /** 'customer' or 'driver'. */
        public readonly string $callerRole,
        public readonly string $orderReference,
        /** ISO 8601: when the ringing stops. */
        public readonly string $ringingUntil,
    ) {}
}
