<?php

declare(strict_types=1);

namespace App\Application\Devices;

/**
 * Why a push did not reach a phone, as a short code the admin console turns
 * into plain words (Push health page).
 *
 * Read from the result's status and the error text the push service
 * (apps/push-notifications) or the API's own sender wrote. The service starts
 * its own reasons with a code ("not_configured:", "apns_auth_error:",
 * "sender_id_mismatch:"); Firebase, Huawei and Apple errors are recognised by
 * their own codes.
 */
final class PushReasons
{
    /** The push service has no keys for this provider. */
    public const NOT_CONFIGURED = 'not_configured';

    /** Apple refused Firebase: the Apple .p8 key is missing or wrong in Firebase Cloud Messaging. */
    public const APPLE_KEY_MISSING = 'apple_key_missing';

    /** The phone's app was built for another Firebase project than FCM_CREDENTIALS. */
    public const WRONG_PROJECT = 'wrong_project';

    /** The token no longer works: app removed, reinstalled, or token replaced. */
    public const TOKEN_INVALID = 'token_invalid';

    /** Too late: it expired before it could be sent. */
    public const EXPIRED = 'expired';

    /** Google refused the Firebase service account (wrong, revoked or disabled key). */
    public const SIGN_IN_FAILED = 'sign_in_failed';

    /** The service account may not send (Cloud Messaging API off, or missing role). */
    public const NOT_ALLOWED = 'not_allowed';

    /** Firebase, Huawei or Apple was busy or unreachable, after three tries. */
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';

    /** The Apple key, team or app id does not match (Live Activities, calls). */
    public const APPLE_SETUP = 'apple_setup';

    /** This kind of phone needs the push service, which is not set up (no Kafka). */
    public const NEEDS_PUSH_SERVICE = 'needs_push_service';

    /** Handing the push to Kafka failed. */
    public const HANDOVER_FAILED = 'handover_failed';

    /** Anything else: the console shows the error text itself. */
    public const OTHER = 'other';

    public static function of(string $status, ?string $error): ?string
    {
        if ($status === 'delivered') {
            return null;
        }
        if ($status === 'expired') {
            return self::EXPIRED;
        }
        if ($status === 'unregistered') {
            return self::TOKEN_INVALID;
        }

        $error = (string) $error;

        return match (true) {
            str_starts_with($error, 'not_configured') => self::NOT_CONFIGURED,
            str_starts_with($error, 'needs_push_service') => self::NEEDS_PUSH_SERVICE,
            str_starts_with($error, 'handover_failed') => self::HANDOVER_FAILED,
            str_starts_with($error, 'apns_auth_error'), str_contains($error, 'THIRD_PARTY_AUTH_ERROR') => self::APPLE_KEY_MISSING,
            str_starts_with($error, 'sender_id_mismatch'), str_contains($error, 'SENDER_ID_MISMATCH') => self::WRONG_PROJECT,
            str_starts_with($error, 'Google sign-in'), str_contains($error, 'Google refused') => self::SIGN_IN_FAILED,
            str_contains($error, 'PERMISSION_DENIED'), str_contains($error, 'HTTP 403') => self::NOT_ALLOWED,
            (bool) preg_match('/InvalidProviderToken|DeviceTokenNotForTopic|TopicDisallowed|BadTopic|MissingTopic|APNs key/', $error) => self::APPLE_SETUP,
            (bool) preg_match('/HTTP (429|5\d\d)|UNAVAILABLE|INTERNAL|QUOTA_EXCEEDED|timeout|timed out|ECONN|network|No answer from Apple|is failing/i', $error) => self::PROVIDER_UNAVAILABLE,
            default => self::OTHER,
        };
    }
}
