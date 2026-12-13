<?php

declare(strict_types=1);

namespace App\Application\Monitoring;

use App\Models\SentEmail;
use App\Support\Security\BlindIndex;
use App\Support\Security\ContactMask;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * The "Emails sent" log (staging report, finding 1).
 *
 * Every email leaves one row: sent, written to the log only (no mail service
 * set up), not sent (refused before trying), or failed. Staff read it on the
 * console's Emails page, so "the owner never got the invitation" can be
 * checked in a minute instead of guessed at. Addresses are stored masked,
 * the way the console's lists show them, with a keyed fingerprint for
 * searching by a full address.
 *
 * Writing the log never stops an email or the request that sent it: a
 * failure to write is logged and forgotten.
 */
final class SentEmails
{
    public const SENT = 'sent';

    public const NOT_DELIVERED = 'not_delivered';

    public const NOT_SENT = 'not_sent';

    public const FAILED = 'failed';

    /** Mailers that keep the email on the server instead of delivering it. */
    private const LOCAL_MAILERS = ['log', 'array'];

    /** Listens to the framework's "message sent": one row per recipient. */
    public function handleSent(MessageSent $event): void
    {
        // The email has gone by now: nothing here may make it look failed.
        try {
            $this->logSent($event);
        } catch (Throwable $e) {
            Log::warning('The sent-emails log could not be written.', ['error' => $e->getMessage()]);
        }
    }

    private function logSent(MessageSent $event): void
    {
        $mailer = (string) ($event->data['mailer'] ?? config('mail.default'));
        $kind = self::kindOf((string) ($event->data['__laravel_mailable'] ?? ''));
        $original = $event->sent->getOriginalMessage();
        $subject = $original instanceof Email ? (string) $original->getSubject() : '';
        $recipients = $original instanceof Email
            ? array_merge($original->getTo(), $original->getCc(), $original->getBcc())
            : [];

        $local = in_array($mailer, self::LOCAL_MAILERS, true);

        foreach ($recipients as $address) {
            $this->record(
                $address instanceof Address ? $address->getAddress() : (string) $address,
                $kind,
                $subject,
                $local ? self::NOT_DELIVERED : self::SENT,
                $mailer,
                $local ? 'No mail service is set up: the email was written to the server log and nobody received it.' : null,
            );
        }
    }

    /** An email refused before it was handed to any mail service. */
    public function notSent(string $to, string $kind, string $subject, string $reason): void
    {
        $this->record($to, $kind, $subject, self::NOT_SENT, (string) config('mail.default'), $reason);
    }

    /** The mail service refused the email or could not be reached. */
    public function failed(string $to, string $kind, string $subject, Throwable|string $error): void
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;

        $this->record($to, $kind, $subject, self::FAILED, (string) config('mail.default'), $message);
    }

    /**
     * Whether emails reach anyone, for the console's warning.
     *
     * @return array{mailer: string, delivers: bool, warning: string|null}
     */
    public static function mailStatus(): array
    {
        $mailer = (string) config('mail.default');

        if ($mailer === '' || in_array($mailer, self::LOCAL_MAILERS, true)) {
            return [
                'mailer' => $mailer === '' ? 'none' : $mailer,
                'delivers' => false,
                'warning' => __('No mail service is set up on this server (MAIL_MAILER is ":mailer"). Emails such as owner invitations and password links are not delivered to anyone. Ask the person who runs the server to set the mail settings (docs/ops/email.md).', ['mailer' => $mailer === '' ? 'empty' : $mailer]),
            ];
        }

        return ['mailer' => $mailer, 'delivers' => true, 'warning' => null];
    }

    /** "App\Mail\AccountInvitation" becomes "AccountInvitation". */
    public static function kindOf(string $class): string
    {
        return $class === '' ? 'Other' : class_basename($class);
    }

    private function record(string $to, string $kind, string $subject, string $status, ?string $mailer, ?string $error): void
    {
        try {
            $normalised = mb_strtolower(trim($to));

            SentEmail::query()->create([
                'recipient_masked' => (string) ContactMask::email($normalised),
                'recipient_hash' => BlindIndex::of('email', $normalised),
                'kind' => Str::limit($kind, 80, ''),
                'subject' => Str::limit($subject, 255, ''),
                'status' => $status,
                'mailer' => $mailer === null ? null : Str::limit($mailer, 40, ''),
                // An error from a mail service can quote the address back:
                // masked here too.
                'error' => $error === null ? null : Str::limit(str_replace($to, (string) ContactMask::email($normalised), $error), 500, ''),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('The sent-emails log could not be written.', ['error' => $e->getMessage()]);
        }
    }
}
