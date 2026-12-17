<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Domain\Payments\CardGateway;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;

/** No card provider is connected: cards are hidden and every card action is refused. */
final class UnconfiguredCardGateway implements CardGateway
{
    public function name(): string
    {
        return 'none';
    }

    public function available(): bool
    {
        return false;
    }

    public function isSimulated(): bool
    {
        return false;
    }

    public function startSetup(string $customerPublicId): array
    {
        throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'cards']);
    }

    public function parseSetupCallback(string $rawBody, array $headers): ?array
    {
        return null;
    }

    public function charge(string $token, int $amountCentimes, string $currency, string $idempotencyKey): array
    {
        throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'cards']);
    }
}
