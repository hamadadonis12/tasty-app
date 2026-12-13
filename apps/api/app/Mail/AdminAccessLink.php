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
 * The one-time link that confirms a "Request access" to the admin console (docs/ops/admin-vpn.md). Sent from the queue, encrypted while it waits.
 */
final class AdminAccessLink extends Mailable implements ShouldBeEncrypted
{
    use LogsFailedSend;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $name,
        public readonly string $address,
        public readonly string $link,
        public readonly int $minutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Confirm your request to use the TastyLife admin console'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.admin-access-link');
    }
}
