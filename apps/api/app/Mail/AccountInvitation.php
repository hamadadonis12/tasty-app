<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AccountInvitation extends Mailable
{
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
