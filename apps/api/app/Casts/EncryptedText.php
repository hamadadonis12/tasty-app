<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A text column stored encrypted with APP_KEY (tracker G-71): phone numbers
 * and delivery addresses.
 *
 * Laravel's own "encrypted" cast, with one difference: a value written
 * before the column was encrypted (plain text) is read as it is instead of
 * failing. That keeps every screen working while
 * `privacy:encrypt-contacts` encrypts the existing rows in the background,
 * and while a container of the previous release is still writing plain
 * values during a deploy. The command sweeps those up every hour.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class EncryptedText implements CastsAttributes
{
    /** base64 of '{"iv":', the start of every Laravel ciphertext. */
    public const PREFIX = 'eyJpdiI6';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::decrypt($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::encrypt($value);
    }

    public static function encrypt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return Crypt::encryptString((string) $value);
    }

    public static function decrypt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        if (! self::looksEncrypted($value)) {
            return $value;
        }

        // Ciphertext no key opens (APP_PREVIOUS_KEYS missing after a
        // rotation) throws, rather than showing ciphertext as somebody's
        // phone number.
        return Crypt::decryptString($value);
    }

    /**
     * Whether a stored value is Laravel ciphertext rather than a legacy plain
     * value. A phone number or a street address never starts like this, and
     * the payload must also decode to the encrypter's JSON envelope.
     */
    public static function looksEncrypted(string $value): bool
    {
        if (! str_starts_with($value, self::PREFIX)) {
            return false;
        }

        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            return false;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']);
    }
}
