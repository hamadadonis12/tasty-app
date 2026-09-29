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
