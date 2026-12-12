<?php

declare(strict_types=1);

/**
 * When settlement statements are made (audit G-110), read by the scheduler
 * and by the "next payout" line in the driver app (enterprise gaps B2), so
 * the two cannot disagree.
 *
 * Each statement covers the week before, Monday to Monday in the city's own
 * time. No money moves automatically: an administrator pays and marks the
 * statement paid. `driver_paid_within_days`, when set, is how many days after
 * the statement drivers can expect the money; left empty, the app says only
 * that the payment follows the statement.
 */
return [
    // ISO day of the week: 1 is Monday.
    'weekday' => (int) env('SETTLEMENTS_WEEKDAY', 1),
    'time' => (string) env('SETTLEMENTS_TIME', '03:00'),
    'timezone' => (string) env('SETTLEMENTS_TIMEZONE', 'Africa/Kinshasa'),
    'driver_paid_within_days' => env('SETTLEMENTS_DRIVER_PAID_WITHIN_DAYS') === null ? null : (int) env('SETTLEMENTS_DRIVER_PAID_WITHIN_DAYS'),
];
