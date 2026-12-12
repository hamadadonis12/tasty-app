<?php

declare(strict_types=1);

namespace App\Events;

/**
 * Support moved a customer's case on, or answered it (Support →
 * Notifications; HungerStation plan S3).
 *
 * Sent when staff change a problem report's status (being looked at,
 * resolved, closed) or acknowledge, answer or close a message the customer
 * sent. Notifications keeps it in the customer's inbox and pushes it unless
 * they turned order updates off (Notifications/PushNotifier); a tap opens My
 * cases in the app.
 */
final class SupportCaseChanged implements ModuleEvent
{
    /**
     * @param  int  $userId  the customer's login, who opened the case
     * @param  string  $caseId  public id of what My cases lists: the report's (kind "dispute") or the message's (kind "request")
     * @param  string  $kind  "dispute" (a problem reported on an order) or "request" (a message to support)
     * @param  string  $reference  the case reference the customer was given, e.g. SC-7Q2M4KX1
     * @param  string  $change  "status" (moved on) or "reply" (support answered)
     * @param  string  $status  where it is now, in the kind's own words: open, investigating, resolved, rejected; or open, acknowledged, resolved
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $caseId,
        public readonly string $kind,
        public readonly string $reference,
        public readonly string $change,
        public readonly string $status,
    ) {}
}
