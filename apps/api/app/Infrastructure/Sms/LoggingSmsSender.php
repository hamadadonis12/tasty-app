<?php

declare(strict_types=1);

namespace App\Infrastructure\Sms;

use App\Domain\Providers\SmsSender;
use Illuminate\Support\Facades\Log;

/**
 * No SMS provider is configured.
 *
 * Records that a message *would* have been sent, and reports `delivered:
 * false` so every surface above can tell the customer the truth. The message
 * body is deliberately not logged: during signup and login it contains the
 * one-time code, and a code in a log file is a code anyone with log access can
 * use.
 */
final class LoggingSmsSender implements SmsSender
{
    public function send(string $e164Phone, string $message): array
    {
        Log::info('SMS not sent: no provider configured.', [
            // Last four digits only. Enough to correlate a support call,
            // not enough to be a phone book.
            'to' => '••••'.substr($e164Phone, -4),
            'length' => strlen($message),
            // The body is never recorded - it carries the one-time code.
        ]);

        return [
            'delivered' => false,
            'simulated' => true,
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
