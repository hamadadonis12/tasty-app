<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * An address kept as JSON (an order's copy of the delivery address, an
 * unfinished sign-up's address) with the parts that say where a person
 * lives encrypted (tracker G-71).
 *
 * The street, building, flat, floor, landmark and directions are encrypted
 * one by one; the commune, neighbourhood and map point stay readable,
 * because reports and dispatch work by area and position and the database
 * must still be able to read them. A whole-column encryption would need the
 * column changed from jsonb to text, which rewrites the orders table under
 * a lock - not something to do to a live database.
 *
 * "_enc": 1 marks a value written this way, so `privacy:encrypt-contacts`
 * can find older rows still to encrypt without reading every order.
 *
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|string|null>
 */
final class EncryptedAddressJson implements CastsAttributes
{
    /** The parts that are encrypted. */
    public const SENSITIVE = ['address', 'building', 'unit', 'floor', 'landmark', 'instructions'];

    public const MARKER = '_enc';

    /** @return array<string, mixed>|null */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($decoded) ? self::reveal($decoded) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? (string) json_encode(self::conceal($value)) : null;
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public static function conceal(array $address): array
    {
        unset($address[self::MARKER]);

        foreach (self::SENSITIVE as $part) {
            if (isset($address[$part]) && is_scalar($address[$part]) && ! EncryptedText::looksEncrypted((string) $address[$part])) {
                $address[$part] = EncryptedText::encrypt($address[$part]);
            }
        }

        $address[self::MARKER] = 1;

        return $address;
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public static function reveal(array $address): array
    {
        unset($address[self::MARKER]);

        foreach (self::SENSITIVE as $part) {
            if (isset($address[$part]) && is_string($address[$part])) {
                $address[$part] = EncryptedText::decrypt($address[$part]);
            }
        }

        return $address;
    }
}
