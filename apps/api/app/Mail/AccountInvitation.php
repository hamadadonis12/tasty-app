<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\LogsFailedSend;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class AccountInvitation extends Mailable implements ShouldBeEncrypted
{
    use LogsFailedSend;

    // Sent from the queue; the account is stored by reference and the
    // password link is encrypted while it waits for a worker.
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $link,
        public readonly ?string $invitedBy,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Your TastyLife account is ready'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.account-invitation');
    }
}
