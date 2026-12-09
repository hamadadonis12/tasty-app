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
     * How long a number stays locked, for the address that sent too many
     * wrong codes (review L3: no longer for everyone).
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
    // Per number, per address, per kind of code (audit NF-001).
    'daily_per_phone' => (int) env('OTP_DAILY_PER_PHONE', 10),
    /*
     * Per number and kind of code, to phones and addresses that have never
     * signed in with it: the bill's ceiling when addresses change, and the
     * bound on guessing (8 codes x 5 tries every 6 hours). The phone and the
     * address that signed in with the number are not counted (review L3), so
     * a stranger using it up does not keep the owner out; and it renews every
     * few hours rather than daily (PR #60 review), so it cannot keep a new
     * phone from getting a code for a whole day. See OtpService::issue().
     */
    'unknown_per_phone' => (int) env('OTP_UNKNOWN_PER_PHONE', 8),
    'unknown_window_hours' => max(1, (int) env('OTP_UNKNOWN_WINDOW_HOURS', 6)),
    'daily_per_ip' => (int) env('OTP_DAILY_PER_IP', 200),

    /*
     * Country calling codes a code may be sent to, comma separated.
     * DR Congo only by default. Empty allows every country.
     */
    'allowed_country_codes' => env('OTP_ALLOWED_COUNTRY_CODES', '243'),

    'registration_ttl_minutes' => (int) env('OTP_REGISTRATION_TTL_MINUTES', 30),

    /*
     * Exposing a code through the API.
     *
     * Local, testing and staging only, and refused outright anywhere else -
     * the guard is in the service, not only in this value, so setting it true
     * in production changes nothing. It exists so a demo, or a test build
     * against staging, can be run without an SMS provider and without a real
     * handset.
     */
    'expose_in_responses' => (bool) env('OTP_EXPOSE_IN_RESPONSES', false),

    /*
     * Demo sign-in: any code of the right length is accepted.
     *
     * For a demonstration server with no SMS provider, where nobody can
     * receive a code. A code is still requested and still expires, so the
     * screens behave as they will in production; only the comparison is
     * skipped. Every acceptance is logged as a warning.
     *
     * Off unless OTP_DEMO_ACCEPT_ANY_CODE=true is set, and ignored entirely
     * once a real SMS provider is configured - a deployment that can send
     * codes always checks them. Anyone who knows a customer's phone number can
     * sign in as that customer while this is on: never on a server holding
     * real customers. Ignored when APP_ENV=production (OtpService::demoModeAllowed).
     */
    'demo_accept_any_code' => (bool) env('OTP_DEMO_ACCEPT_ANY_CODE', false),
];
