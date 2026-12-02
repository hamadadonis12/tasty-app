<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Accounts\PasswordSetup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * "Forgot password", done in the background (audit NF-013).
 *
 * The lookup and the email used to happen during the request, and only when
 * the address had an account, so a real owner or admin address got a
 * noticeably slower answer than an unknown one. Now every request answers at
 * once, the same way, and the worker does the rest.
 *
 * Encrypted on the queue: it carries an email address.
 */
final class SendPasswordReset implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** One try: the reset already records its own failures, and a retry would only send a second link. */
    public int $tries = 1;

    public function __construct(public readonly string $email) {}

    public function handle(PasswordSetup $passwords): void
    {
        $passwords->requestReset($this->email);
    }
}
