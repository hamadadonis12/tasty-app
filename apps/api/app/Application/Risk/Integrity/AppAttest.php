<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Apple App Attest, checked on the server (enterprise gaps B4).
 *
 * Two steps, as Apple describes them ("Validating apps that connect to your
 * server"):
 *
 * 1. Once per install, the app makes a key in the phone's Secure Enclave and
 *    has Apple vouch for it (an attestation over our challenge). We check the
 *    certificate chain up to Apple's App Attestation root, that the
 *    certificate carries our challenge, that the key is for our team and
 *    bundle id, and keep the key's public half.
 * 2. At sign-in and at checkout the app signs a new challenge with that key
 *    (an assertion). We check the signature with the kept public half, that
 *    it is for our app, and that its counter went up (a copied assertion
 *    cannot be replayed).
 *
 * All local: no call to Apple is needed. Needs the team id, the bundle ids
 * and Apple's root certificate (config/integrity.php).
 */
final class AppAttest
{
    public const METHOD = 'app_attest';

    /** The extension in the credential certificate that carries the challenge. */
    private const NONCE_OID = "\x06\x09\x2A\x86\x48\x86\xF7\x63\x64\x08\x02";

    public function configured(): bool
    {
        $root = config('integrity.apple.app_attest.root_certificate');

        return (bool) config('integrity.apple.app_attest.enabled')
            && is_string(config('integrity.apple.team_id')) && config('integrity.apple.team_id') !== ''
            && is_string($root) && is_readable($root);
    }

    /**
     * Step 1: check an attestation and keep the key.
     */
    public function attest(string $installId, string $app, string $keyId, string $attestation, string $challenge): IntegrityVerdict
    {
        try {
            $object = Cbor::decode($attestation);
        } catch (InvalidArgumentException) {
            return IntegrityVerdict::fail(self::METHOD, 'malformed');
        }

        if (! is_array($object) || ($object['fmt'] ?? null) !== 'apple-appattest'
            || ! is_array($object['attStmt'] ?? null) || ! is_string($object['authData'] ?? null)) {
            return IntegrityVerdict::fail(self::METHOD, 'malformed');
        }

        $chain = $object['attStmt']['x5c'] ?? null;
        if (! is_array($chain) || count($chain) < 2 || ! is_string($chain[0]) || ! is_string($chain[1])) {
            return IntegrityVerdict::fail(self::METHOD, 'malformed');
        }

        $leaf = self::pem($chain[0]);
        $intermediate = self::pem($chain[1]);
        $root = (string) file_get_contents((string) config('integrity.apple.app_attest.root_certificate'));

        // 1. The chain: leaf by the intermediate, intermediate by Apple's root.
        if (! self::signedBy($leaf, $intermediate) || ! self::signedBy($intermediate, $root)
            || ! self::current($leaf) || ! self::current($intermediate)) {
            return IntegrityVerdict::fail(self::METHOD, 'certificate_chain');
        }

        $authData = $object['authData'];

        // 2-4. The certificate carries hash(authData + hash(challenge)).
        $expected = hash('sha256', $authData.hash('sha256', $challenge, true), true);
        if (! hash_equals($expected, (string) self::nonceFrom($chain[0]))) {
            return IntegrityVerdict::fail(self::METHOD, 'nonce_mismatch');
        }

        // 5. The key id is the hash of the certificate's public key.
        $publicKey = openssl_pkey_get_public($leaf);
        $details = $publicKey === false ? false : openssl_pkey_get_details($publicKey);
        if (! is_array($details) || ! isset($details['ec']['x'], $details['ec']['y'])) {
            return IntegrityVerdict::fail(self::METHOD, 'certificate_chain');
        }
        $point = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $keyBytes = base64_decode($keyId, true);
        if ($keyBytes === false || ! hash_equals(hash('sha256', $point, true), $keyBytes)) {
            return IntegrityVerdict::fail(self::METHOD, 'key_mismatch');
        }

        // 6-9. The authenticator data: our app, a new key, the right
        // environment, and the same key id.
        if (strlen($authData) < 55) {
            return IntegrityVerdict::fail(self::METHOD, 'malformed');
        }
        if (! hash_equals(hash('sha256', $this->appId($app), true), substr($authData, 0, 32))) {
            return IntegrityVerdict::fail(self::METHOD, 'wrong_app');
        }
        if (unpack('N', substr($authData, 33, 4))[1] !== 0) {
            return IntegrityVerdict::fail(self::METHOD, 'counter');
        }
        $environment = config('integrity.apple.app_attest.environment') === 'development' ? 'development' : 'production';
        $aaguid = substr($authData, 37, 16);
        $allowed = $environment === 'development' ? ['appattestdevelop', "appattest\0\0\0\0\0\0\0"] : ["appattest\0\0\0\0\0\0\0"];
        if (! in_array($aaguid, $allowed, true)) {
            return IntegrityVerdict::fail(self::METHOD, 'wrong_environment');
        }
        $idLength = unpack('n', substr($authData, 53, 2))[1];
        if (! hash_equals($keyBytes, substr($authData, 55, $idLength))) {
            return IntegrityVerdict::fail(self::METHOD, 'key_mismatch');
        }

        DB::table('app_attest_keys')->upsert([[
            'key_id' => $keyId,
            'install_id' => $installId,
            'app' => $app,
            'public_key' => (string) $details['key'],
            'sign_count' => 0,
            'environment' => $aaguid === 'appattestdevelop' ? 'development' : 'production',
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['key_id'], ['install_id', 'app', 'public_key', 'sign_count', 'environment', 'updated_at']);

        return IntegrityVerdict::pass(self::METHOD);
    }

    /**
     * Step 2: check an assertion made with a kept key.
     */
    public function assert(string $installId, string $app, string $keyId, string $assertion, string $challenge): IntegrityVerdict
    {
        return DB::transaction(function () use ($installId, $app, $keyId, $assertion, $challenge): IntegrityVerdict {
            $key = DB::table('app_attest_keys')->where('key_id', $keyId)->lockForUpdate()->first();

            if ($key === null || $key->install_id !== $installId || $key->app !== $app) {
                return IntegrityVerdict::fail(self::METHOD, 'unknown_key');
            }

            try {
                $object = Cbor::decode($assertion);
            } catch (InvalidArgumentException) {
                return IntegrityVerdict::fail(self::METHOD, 'malformed');
            }

            if (! is_array($object) || ! is_string($object['signature'] ?? null) || ! is_string($object['authenticatorData'] ?? null)
                || strlen($object['authenticatorData']) < 37) {
                return IntegrityVerdict::fail(self::METHOD, 'malformed');
            }

            $authData = $object['authenticatorData'];
            $nonce = hash('sha256', $authData.hash('sha256', $challenge, true), true);

            try {
                $valid = openssl_verify($nonce, $object['signature'], (string) $key->public_key, OPENSSL_ALGO_SHA256) === 1;
            } catch (Throwable) {
                $valid = false;
            }

            if (! $valid) {
                return IntegrityVerdict::fail(self::METHOD, 'signature');
            }

            if (! hash_equals(hash('sha256', $this->appId($app), true), substr($authData, 0, 32))) {
                return IntegrityVerdict::fail(self::METHOD, 'wrong_app');
            }

            $counter = unpack('N', substr($authData, 33, 4))[1];
            if ($counter <= (int) $key->sign_count) {
                return IntegrityVerdict::fail(self::METHOD, 'counter');
            }

            DB::table('app_attest_keys')->where('key_id', $keyId)->update(['sign_count' => $counter, 'updated_at' => now()]);

            return IntegrityVerdict::pass(self::METHOD);
        });
    }

    /** "TEAMID.bundle.id": what the key is for. */
    private function appId(string $app): string
    {
        return config('integrity.apple.team_id').'.'.config("integrity.apple.bundles.{$app}");
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
    }

    private static function signedBy(string $certificate, string $issuer): bool
    {
        $issuerKey = openssl_pkey_get_public($issuer);

        return $issuerKey !== false && openssl_x509_verify($certificate, $issuerKey) === 1;
    }

    private static function current(string $certificate): bool
    {
        $parsed = openssl_x509_parse($certificate);

        return is_array($parsed)
            && (int) ($parsed['validFrom_time_t'] ?? PHP_INT_MAX) <= time()
            && (int) ($parsed['validTo_time_t'] ?? 0) >= time();
    }

    /**
     * The challenge hash in the credential certificate's Apple extension:
     * OCTET STRING { SEQUENCE { [1] { OCTET STRING (32 bytes) } } }.
     */
    public static function nonceFrom(string $certificateDer): ?string
    {
        $at = strpos($certificateDer, self::NONCE_OID);

        if ($at === false) {
            return null;
        }

        $at += strlen(self::NONCE_OID);
        [$tag, $value, $at] = self::tlv($certificateDer, $at);

        // An optional "critical" flag before the value.
        if ($tag === 0x01) {
            [$tag, $value, $at] = self::tlv($certificateDer, $at);
        }

        if ($tag !== 0x04) {
            return null;
        }

        [$tag, $sequence] = self::tlv($value, 0);
        if ($tag !== 0x30) {
            return null;
        }

        [$tag, $tagged] = self::tlv($sequence, 0);
        if ($tag !== 0xA1) {
            return null;
        }

        [$tag, $nonce] = self::tlv($tagged, 0);

        return $tag === 0x04 && strlen($nonce) === 32 ? $nonce : null;
    }

    /** @return array{0: int, 1: string, 2: int} tag, value, position after it */
    private static function tlv(string $bytes, int $at): array
    {
        $tag = ord($bytes[$at] ?? "\0");
        $length = ord($bytes[$at + 1] ?? "\0");
        $at += 2;

        if ($length & 0x80) {
            $count = $length & 0x7F;
            $length = 0;
            for ($i = 0; $i < $count; $i++) {
                $length = ($length << 8) | ord($bytes[$at++] ?? "\0");
            }
        }

        return [$tag, substr($bytes, $at, $length), $at + $length];
    }
}
