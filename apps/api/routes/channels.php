<?php

declare(strict_types=1);

use App\Application\Realtime\RealtimeAudiences;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * Who may subscribe to which realtime channel.
 *
 * One rule for every audience type, and it is the same rule the polling feed
 * uses: a channel may be joined only by an account RealtimeAudiences says may
 * hear it. A driver cannot subscribe to a branch, an owner cannot subscribe to
 * a rival's restaurant, and a customer cannot subscribe to another customer -
 * the server refuses the subscription, rather than trusting the client not to
 * ask.
 */
foreach (['user', 'driver', 'customer', 'restaurant', 'branch'] as $type) {
    Broadcast::channel("{$type}.{id}", fn (User $user, string $id): bool => ctype_digit($id)
        && app(RealtimeAudiences::class)->includes($user, $type, (int) $id));
}

/*
 * The operations console (G-20): administrators who may see the dashboard,
 * deliveries or dispatch hear that something moved, and reload those pages.
 * The channel carries event types only, never an order or a person.
 */
Broadcast::channel(RealtimeAudiences::OPERATIONS_CHANNEL, fn (User $user): bool => app(RealtimeAudiences::class)->hearsOperations($user));

// The live support chat queue (close-out): chat ids only, never a message.
Broadcast::channel(RealtimeAudiences::SUPPORT_CHANNEL, fn (User $user): bool => app(RealtimeAudiences::class)->hearsSupport($user));
