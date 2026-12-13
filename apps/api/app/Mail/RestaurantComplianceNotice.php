<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\LogsFailedSend;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A message to a restaurant's owner about its papers, contract or payout
 * account (close-out A5): a document refused or about to expire, a new
 * contract to accept, the payout account changed.
 *
 * $subjectKey and $lines are sentences in English, translated with
 * lang/fr.json when the email is written, with $replace filled in. Sent
 * from the queue, encrypted while it waits.
 */
final class RestaurantComplianceNotice extends Mailable implements ShouldBeEncrypted
{
    use LogsFailedSend;
    use Queueable;
    use SerializesModels;

    /**
     * @param  list<string>  $lines
     * @param  array<string, string>  $replace
     */
    public function __construct(
        public readonly string $name,
        public readonly string $subjectKey,
        public readonly array $lines,
        public readonly array $replace = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) __($this->subjectKey, $this->replace));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.restaurant-compliance');
    }
}
