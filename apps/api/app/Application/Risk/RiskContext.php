<?php

declare(strict_types=1);

namespace App\Application\Risk;

use App\Support\Security\BlindIndex;
use Illuminate\Http\Request;

/**
 * Where a request comes from, as the risk rules see it (enterprise gaps B4).
 *
 * - the phone: the app's own random install id. The customer and driver
 *   apps send it on every request (X-Install-Id), and in the "device" block
 *   at sign-in;
 * - the network address, kept only as a keyed fingerprint;
 * - the phone's system (X-Platform, or the device block): android, ios,
 *   huawei (no Google services) or web;
 * - a step-up pass: proof the customer just typed a code sent to their
 *   phone (X-Step-Up-Token), after a rule asked for one.
 *
 * Built from the current request. In a queued job or a provider's callback
 * there is no person's request, and every part is empty.
 */
final class RiskContext
{
    public function __construct(
        public readonly ?string $installId,
        public readonly ?string $ip,
        public readonly ?string $stepUpToken = null,
        public readonly ?string $platform = null,
    ) {}

    public static function fromRequest(?Request $request = null): self
    {
        $request ??= app()->bound('request') ? request() : null;

        if (! $request instanceof Request) {
            return new self(null, null);
        }

        $install = $request->header('X-Install-Id');
        if (! is_string($install) || $install === '') {
            $install = $request->input('device.install_id');
        }

        $step = $request->header('X-Step-Up-Token');

        $platform = $request->header('X-Platform');
        if (! is_string($platform) || $platform === '') {
            $platform = $request->input('device.platform');
        }

        return new self(
            is_string($install) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $install) === 1 ? $install : null,
            $request->ip(),
            is_string($step) && preg_match('/^[A-Za-z0-9]{20,80}$/', $step) === 1 ? $step : null,
            is_string($platform) && in_array($platform, ['android', 'ios', 'huawei', 'web'], true) ? $platform : null,
        );
    }

    /** The fingerprint of the network address, or null. */
    public function ipHash(): ?string
    {
        return $this->ip === null || $this->ip === '' ? null : BlindIndex::of('ip', $this->ip);
    }

    /** @return list<string> every fingerprint the address may be stored under (key rotation) */
    public function ipHashes(): array
    {
        return $this->ip === null || $this->ip === '' ? [] : BlindIndex::candidates('ip', $this->ip);
    }

    /** A short label for the console: the start of the install id, never all of it. */
    public static function deviceLabel(string $installId): string
    {
        return substr($installId, 0, 6).'…';
    }
}
