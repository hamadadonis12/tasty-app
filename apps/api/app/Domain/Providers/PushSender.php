<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Sending a push notification to one app install.
 *
 * Like SmsSender, the result says plainly whether anything left the
 * building. `unregistered` tells the caller the token is dead - the app was
 * uninstalled or the token rotated - so it can be forgotten rather than
 * retried for ever.
 */
interface PushSender
{
    /**
     * @param  array<string, string>  $data
     * @return array{delivered: bool, simulated: bool, unregistered: bool, provider: string, reference: ?string}
     */
    public function send(string $token, string $title, string $body, array $data = []): array;

    public function isConfigured(): bool;

    public function name(): string;
}
