<?php

declare(strict_types=1);

namespace App\Infrastructure\Providers;

use App\Domain\Providers\PhoneMasker;

/**
 * No masking provider is configured.
 *
 * Returns no number at all rather than the real one. Every surface that would
 * have offered a call has to render the unavailable state instead, which is
 * the honest outcome: the capability genuinely does not exist yet.
 */
final class NullPhoneMasker implements PhoneMasker
{
    public function maskedNumberFor(string $callerReference, string $recipientReference): array
    {
        return [
            'number' => null,
            'expires_at' => null,
            'simulated' => true,
            'configured' => false,
        ];
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function name(): string
    {
        return 'none';
    }
}
