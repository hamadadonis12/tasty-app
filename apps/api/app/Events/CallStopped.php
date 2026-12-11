<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A call that was ringing stopped ringing without being answered on this
 * phone - the caller hung up, it was answered or declined on another of the
 * person's phones, or nobody answered (docs/ops/in-app-calls.md).
 * Notifications sends a silent message so a closed app takes its incoming
 * call screen down.
 */
final class CallStopped implements ModuleEvent
{
    public function __construct(
        public readonly int $calleeUserId,
        public readonly string $app,
        public readonly string $callId,
        /** The call's status now: answered calls say 'active'. */
        public readonly string $status,
    ) {}
}
