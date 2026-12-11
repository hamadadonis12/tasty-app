<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Accounts\AdminAccessRequests;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * "Request access" to the admin console, done in the background
 * (docs/ops/admin-vpn.md), like "forgot password" (audit NF-013): the page
 * answers at once and the same way whether or not the email is an
 * administrator's, and the worker does the rest.
 *
 * Encrypted on the queue: it carries an email address.
 */
final class SendAdminAccessLink implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** One try: a retry would only send a second link. */
    public int $tries = 1;

    public function __construct(
        public readonly string $email,
        public readonly string $address,
        public readonly ?string $userAgent,
    ) {}

    public function handle(AdminAccessRequests $requests): void
    {
        $requests->ask($this->email, $this->address, $this->userAgent);
    }
}
