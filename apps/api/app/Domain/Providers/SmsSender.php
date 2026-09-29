<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Sending an SMS.
 *
 * The result says plainly whether a message actually left the building. An
 * unconfigured provider must report `delivered: false` and `simulated: true`
 * rather than pretending - a customer told "we've sent you a code" who then
 * waits for a message that was never sent has been lied to, and will blame the
 * app rather than the configuration.
 */
interface SmsSender
{
    /**
     * @return array{delivered: bool, simulated: bool, provider: string, reference: ?string}
     */
    public function send(string $e164Phone, string $message): array;

    public function isConfigured(): bool;

    public function name(): string;
}
