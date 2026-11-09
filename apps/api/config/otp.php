<?php

declare(strict_types=1);

/**
 * One-time codes for customer sign-in and registration.
 */
return [
    'length' => (int) env('OTP_LENGTH', 6),

    /*
     * Short enough that a code seen over someone's shoulder is worth little,
     * long enough to survive a slow SMS on a congested network.
     */
    'ttl_seconds' => (int) env('OTP_TTL_SECONDS', 300),

    'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),

    /*
     * A resend issues a new code and invalidates the previous one, so an
     * attacker cannot widen the guessing window by requesting several.
     */
    'resend_cooldown_seconds' => (int) env('OTP_RESEND_COOLDOWN_SECONDS', 60),

    /*
     * How long a number stays locked after too many wrong codes.
     *
     * Without it the lock limited nothing: the next request simply issued a
     * fresh code with a fresh set of guesses.
     */
    'lockout_minutes' => (int) env('OTP_LOCKOUT_MINUTES', 15),

    /*
     * Daily ceilings on sending, per number and per address.
     *
     * The per-minute limits stop a burst; they do not stop a script running
     * all day, and every message is paid for. These are the bill's guard.
     */
    'daily_per_phone' => (int) env('OTP_DAILY_PER_PHONE', 10),
    'daily_per_ip' => (int) env('OTP_DAILY_PER_IP', 200),

    'registration_ttl_minutes' => (int) env('OTP_REGISTRATION_TTL_MINUTES', 30),

    /*
     * Exposing a code through the API.
     *
     * Local and testing only, and refused outright anywhere else - the guard
     * is in the service, not only in this value, so setting it true in
     * production changes nothing. It exists so a demo can be run without an
     * SMS provider and without a real handset.
     */
    'expose_in_responses' => (bool) env('OTP_EXPOSE_IN_RESPONSES', false),
];
