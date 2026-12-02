<?php

declare(strict_types=1);

namespace App\Infrastructure\Push;

use App\Domain\Providers\PushSender;
use Illuminate\Support\Facades\Log;

/**
 * No push provider is configured.
 *
 * Records that a notification would have been sent and reports it was not.
 * Clients do not depend on push: the realtime feed carries the same events,
 * so a missing provider costs a notification on a locked phone, not an
 * update.
 */
final class LoggingPushSender implements PushSender
{
    public function send(string $token, string $title, string $body, array $data = []): array
    {
        Log::info('Push not sent: no provider configured.', [
            'token' => '…'.substr($token, -6),
            'type' => $data['type'] ?? null,
        ]);

        return [
            'delivered' => false,
            'simulated' => true,
            'unregistered' => false,
            'provider' => $this->name(),
            'reference' => null,
        ];
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function name(): string
    {
        return 'log';
    }
}
