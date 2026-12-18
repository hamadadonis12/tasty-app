<?php

declare(strict_types=1);

/*
 * TastyLife Plus, the paid membership (docs/ops/tastylife-plus.md).
 *
 * Defaults only: the console's Plus page stores the administrator's choices
 * in platform_settings under "plus" (App\Application\Growth\PlusSettings),
 * and each save is audited.
 */
return [
    // Off until a mobile-money provider is connected and an administrator
    // turns it on: the app shows "Coming soon" instead of a pay button.
    // Administrators can still give Plus (a trial or a gift) while it is off.
    'payments_enabled' => false,
    // Days before the end of a period that the member is reminded.
    'reminder_days' => 3,
    // Days a paid membership stays on after its period while the renewal
    // payment is waited for.
    'renewal_grace_days' => 3,
    // Minutes a first payment may take before the request lapses.
    'payment_wait_minutes' => 30,
    // Days of free Plus a new customer can start from the app, once; 0 =
    // off. Off by default: an administrator turns it on.
    'trial_days' => 0,
];
