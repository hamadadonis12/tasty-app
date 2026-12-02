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
