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
 * To the person who asked: what was decided (docs/ops/admin-vpn.md). Sent from the queue, encrypted while it waits.
 */
final class AdminAccessDecided extends Mailable implements ShouldBeEncrypted
{
    use LogsFailedSend;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $name,
        public readonly string $address,
        public readonly bool $approved,
        public readonly ?string $until,
        public readonly ?string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your request to use the TastyLife admin console'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.admin-access-decided');
    }
}
