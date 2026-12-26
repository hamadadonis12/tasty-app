<?php

declare(strict_types=1);

/*
 * Delivery companies (docs/fleet/README.md).
 */
return [
    // A driver who goes online this many minutes after their shift started checked in late.
    'late_check_in_minutes' => (int) env('FLEET_LATE_CHECK_IN_MINUTES', 10),
];
