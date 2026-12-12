<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use Illuminate\Support\Facades\DB;

/**
 * App integrity checks, from the app's request to the verdict kept for the
 * phone (enterprise gaps B4; docs/security/app-integrity.md).
 *
 * The apps call, at sign-in and at checkout:
 *  1. POST /integrity/challenge - is a check wanted for this platform, and
 *     the one-time challenge to put in it;
 *  2. (iPhone, once per install) POST /integrity/attest - register the App
 *     Attest key;
 *  3. POST /integrity/verify - the Play Integrity token, the App Attest
 *     assertion, or a DeviceCheck token.
 *
 * Each verdict is kept against the phone (device_integrity_checks). The risk
 * rules read the latest one at sign-in and checkout. Off for a platform
 * until its keys are set: the challenge answer then says "not wanted" and
 * the apps skip the rest.
 */
final class AppIntegrity
{
    public const APPS = ['customer', 'driver'];

    public const PLATFORMS = ['android', 'ios'];

    public function __construct(
        private readonly IntegrityChallenges $challenges,
        private readonly PlayIntegrity $play,
        private readonly AppAttest $appAttest,
        private readonly DeviceCheck $deviceCheck,
    ) {}

    /** Whether any check is set up for this platform. */
    public function configuredFor(?string $platform): bool
    {
        return match ($platform) {
            'android' => $this->play->configured(),
            'ios' => $this->appAttest->configured() || $this->deviceCheck->configured(),
            default => false,
        };
    }

    /** Whether any check is set up at all. */
    public function configuredAnywhere(): bool
    {
        return $this->configuredFor('android') || $this->configuredFor('ios');
    }

    /** @return list<string> the methods this platform may use, best first */
    public function methodsFor(string $platform): array
    {
        return array_values(array_filter([
            $platform === 'android' && $this->play->configured() ? PlayIntegrity::METHOD : null,
            $platform === 'ios' && $this->appAttest->configured() ? AppAttest::METHOD : null,
            $platform === 'ios' && $this->deviceCheck->configured() ? DeviceCheck::METHOD : null,
        ]));
    }

    /**
     * @return array{wanted: bool, methods: list<string>, challenge: string|null, expires_at: string|null}
     */
    public function challenge(string $installId, string $app, string $platform): array
    {
        $methods = $this->methodsFor($platform);

        if ($methods === []) {
            return ['wanted' => false, 'methods' => [], 'challenge' => null, 'expires_at' => null];
        }

        return [
            'wanted' => true,
            'methods' => $methods,
            'challenge' => $this->challenges->issue($installId, $app),
            'expires_at' => now()->addSeconds((int) config('integrity.challenge_seconds', 300))->toIso8601String(),
        ];
    }

    /** iPhone: register the App Attest key of this install. */
    public function attest(string $installId, string $app, string $keyId, string $attestation, string $challenge, ?int $userId): IntegrityVerdict
    {
        if (! $this->appAttest->configured()) {
            return IntegrityVerdict::fail(AppAttest::METHOD, 'not_configured');
        }

        if (! $this->challenges->consume($challenge, $installId, $app)) {
            return $this->keep($installId, $app, 'ios', IntegrityVerdict::fail(AppAttest::METHOD, 'challenge_unknown'), $userId);
        }

        return $this->keep($installId, $app, 'ios', $this->appAttest->attest($installId, $app, $keyId, $attestation, $challenge), $userId);
    }

    /**
     * Check what the app sent and keep the verdict.
     *
     * The token and the assertion are as the app sent them (base64).
     *
     * @param  array{method: string, challenge: string, token?: string|null, key_id?: string|null, assertion?: string|null}  $proof
     */
    public function verify(string $installId, string $app, string $platform, array $proof, ?int $userId): IntegrityVerdict
    {
        $method = $proof['method'];

        if (! in_array($method, $this->methodsFor($platform), true)) {
            return IntegrityVerdict::fail($method, 'not_configured');
        }

        if (! $this->challenges->consume($proof['challenge'], $installId, $app)) {
            return $this->keep($installId, $app, $platform, IntegrityVerdict::fail($method, 'challenge_unknown'), $userId);
        }

        $verdict = match ($method) {
            PlayIntegrity::METHOD => $this->play->verify((string) ($proof['token'] ?? ''), $app, $proof['challenge']),
            DeviceCheck::METHOD => $this->deviceCheck->verify((string) ($proof['token'] ?? '')),
            AppAttest::METHOD => $this->appAttest->assert(
                $installId, $app, (string) ($proof['key_id'] ?? ''),
                (string) base64_decode((string) ($proof['assertion'] ?? ''), true),
                $proof['challenge'],
            ),
            default => IntegrityVerdict::fail($method, 'not_configured'),
        };

        return $this->keep($installId, $app, $platform, $verdict, $userId);
    }

    /**
     * The latest verdict for this phone and app within the age limit.
     *
     * @return array{verdict: string, method: string, reasons: list<string>, checked_at: string}|null
     */
    public function latest(string $installId, string $app, int $maxAgeMinutes): ?array
    {
        $row = DB::table('device_integrity_checks')
            ->where('install_id', $installId)
            ->where('app', $app)
            ->where('checked_at', '>=', now()->subMinutes($maxAgeMinutes))
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'verdict' => (string) $row->verdict,
            'method' => (string) $row->method,
            'reasons' => json_decode((string) ($row->reasons ?? '[]'), true) ?: [],
            'checked_at' => (string) $row->checked_at,
        ];
    }

    /**
     * Keep a verdict. Google or Apple being unreachable is not kept: it says
     * nothing about the phone, and counts as no check.
     */
    private function keep(string $installId, string $app, string $platform, IntegrityVerdict $verdict, ?int $userId): IntegrityVerdict
    {
        if (in_array('provider_unavailable', $verdict->reasons, true) || in_array('not_configured', $verdict->reasons, true)) {
            return $verdict;
        }

        DB::table('device_integrity_checks')->insert([
            'install_id' => $installId,
            'app' => $app,
            'platform' => $platform,
            'method' => $verdict->method,
            'verdict' => $verdict->passed ? 'passed' : 'failed',
            'reasons' => $verdict->reasons === [] ? null : json_encode($verdict->reasons, JSON_THROW_ON_ERROR),
            'user_id' => $userId,
            'checked_at' => now(),
        ]);

        return $verdict;
    }
}
