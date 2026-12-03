<?php

declare(strict_types=1);

namespace App\Casts;

use App\Console\Commands\AnonymiseAuditLog;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * An audit entry's before/after details, with the personal values in them -
 * email, phone, first and last name - encrypted with the app's key (audit
 * G-71).
 *
 * The keys stay readable, so the database can still remove them after the
 * retention period (audit:anonymise, enforced by a trigger) and the archive
 * can still leave them out; only the values are unreadable to anyone holding
 * a database dump or a read-only database account without APP_KEY. Reading
 * the model decrypts them, so the admin console's audit view is unchanged.
 *
 * Entries written before this existed hold plain values; they are read as
 * they are and lose them on the usual 90-day schedule.
 *
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null>
 */
final class AuditDetails implements CastsAttributes
{
    public const PREFIX = 'enc:v1:';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $details = is_array($value) ? $value : json_decode((string) $value, true);

        if (! is_array($details)) {
            return null;
        }

        foreach (AnonymiseAuditLog::PERSONAL_KEYS as $personal) {
            $stored = $details[$personal] ?? null;

            if (is_string($stored) && str_starts_with($stored, self::PREFIX)) {
                try {
                    $details[$personal] = Crypt::decryptString(substr($stored, strlen(self::PREFIX)));
                } catch (DecryptException) {
                    // Written under an older APP_KEY: shown as withheld, not as
                    // ciphertext and not as an error page.
                    $details[$personal] = null;
                }
            }
        }

        return $details;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $details = (array) $value;

        foreach (AnonymiseAuditLog::PERSONAL_KEYS as $personal) {
            $plain = $details[$personal] ?? null;

            if (is_scalar($plain) && $plain !== '' && ! (is_string($plain) && str_starts_with($plain, self::PREFIX))) {
                $details[$personal] = self::PREFIX.Crypt::encryptString((string) $plain);
            }
        }

        return json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
