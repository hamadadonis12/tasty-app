<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\LogsFailedSend;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class PasswordResetLink extends Mailable
{
    use LogsFailedSend;

    public function __construct(
        public readonly User $user,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Reset your TastyLife password'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-reset');
    }
}
