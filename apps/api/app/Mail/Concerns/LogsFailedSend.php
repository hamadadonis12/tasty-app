<?php

declare(strict_types=1);

namespace App\Mail\Concerns;

use App\Application\Monitoring\SentEmails;
use Illuminate\Mail\Mailable;
use Throwable;

/**
 * A queued email that finally fails (the mail service refused it on every
 * try) is written to the "Emails sent" log as failed, with the error
 * (staging report, finding 1). Emails that go out are logged by
 * SentEmails::handleSent; this covers the ones that never do.
 *
 * @mixin Mailable
 */
trait LogsFailedSend
{
    /** Called by the queue when the last try failed. */
    public function failed(Throwable $error): void
    {
        foreach ($this->to as $recipient) {
            app(SentEmails::class)->failed(
                (string) ($recipient['address'] ?? ''),
                SentEmails::kindOf(static::class),
                $this->subjectForLog(),
                $error,
            );
        }
    }

    /** The subject as the reader would have seen it. */
    public function subjectForLog(): string
    {
        try {
            $subject = $this->envelope()->subject;
        } catch (Throwable) {
            $subject = null;
        }

        return (string) ($subject ?? $this->subject);
    }
}
