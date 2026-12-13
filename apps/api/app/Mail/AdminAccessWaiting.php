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
 * To the administrators who decide: a confirmed request is waiting (docs/ops/admin-vpn.md). Sent from the queue, encrypted while it waits.
 */
final class AdminAccessWaiting extends Mailable implements ShouldBeEncrypted
{
    use LogsFailedSend;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $name,
        public readonly string $requester,
        public readonly string $requesterEmail,
        public readonly string $address,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('An administrator asks to use the admin console from a new address'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.admin-access-waiting');
    }
}
