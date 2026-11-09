<?php

declare(strict_types=1);

namespace App\Infrastructure\Sms;

use App\Domain\Providers\SmsSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/**
 * Bound in production when no real SMS provider is configured.
 *
 * Every send throws. That is the point: a one-time code is the only thing
 * between a phone number and an account, and a deployment that cannot deliver
 * one must refuse to issue it rather than quietly hand out codes nobody
 * receives - or, worse, fall back to a simulated sender and start returning
 * them in responses.
 *
 * Failing closed here means a misconfigured production deployment cannot
 * authenticate anyone at all, which is loud and recoverable. Failing open
 * would mean it authenticates the wrong people, which is neither.
 */
final class UnconfiguredSmsSender implements SmsSender
{
    public function send(string $e164Phone, string $message): array
    {
        throw DomainException::of(ErrorCode::ProviderNotConfigured, [
            'provider' => 'sms',
        ], __('We cannot send verification codes right now. Please try again later.'));
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function name(): string
    {
        return 'unconfigured';
    }
}
