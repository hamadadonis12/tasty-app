<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Proxy numbers that connect two people without revealing either.
 *
 * Unconfigured implementations must report that plainly. The one thing they
 * must never do is fall back to the real number: a restaurant asking to reach
 * a driver is not owed that driver's personal phone, and quietly substituting
 * it would be the failure mode nobody notices until it has already happened.
 */
interface PhoneMasker
{
    /**
     * @return array{number: ?string, expires_at: ?string, simulated: bool, configured: bool}
     */
    public function maskedNumberFor(string $callerReference, string $recipientReference): array;

    public function isConfigured(): bool;

    public function name(): string;
}
