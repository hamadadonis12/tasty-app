<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use RuntimeException;

/**
 * Signs the short tokens Google and Apple ask for when this server calls
 * them: RS256 for a Google service account, ES256 for an Apple key.
 */
final class Jwt
{
    /**
     * @param  array<string, mixed>  $header  must name "alg": RS256 or ES256
     * @param  array<string, mixed>  $claims
     */
    public static function sign(array $header, array $claims, string $privateKeyPem): string
    {
        $input = self::b64(json_encode($header, JSON_THROW_ON_ERROR)).'.'.self::b64(json_encode($claims, JSON_THROW_ON_ERROR));

        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new RuntimeException('The signing key could not be read.');
        }

        if (! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The token could not be signed.');
        }

        if (($header['alg'] ?? null) === 'ES256') {
            $signature = self::derToRaw($signature, 32);
        }

        return $input.'.'.self::b64($signature);
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * OpenSSL writes an ECDSA signature as DER (a SEQUENCE of two INTEGERs);
     * a JWT wants the two numbers side by side, each padded to the curve size.
     */
    public static function derToRaw(string $der, int $size): string
    {
        $at = 0;
        $read = function () use ($der, &$at): string {
            $tag = ord($der[$at++] ?? "\0");
            $length = ord($der[$at++] ?? "\0");
            if ($length & 0x80) {
                $bytes = $length & 0x7F;
                $length = 0;
                for ($i = 0; $i < $bytes; $i++) {
                    $length = ($length << 8) | ord($der[$at++] ?? "\0");
                }
            }
            if ($tag === 0x30) {
                return '';
            }
            $value = substr($der, $at, $length);
            $at += $length;

            return $value;
        };

        $read(); // the SEQUENCE header
        $r = ltrim($read(), "\0");
        $s = ltrim($read(), "\0");

        return str_pad($r, $size, "\0", STR_PAD_LEFT).str_pad($s, $size, "\0", STR_PAD_LEFT);
    }
}
