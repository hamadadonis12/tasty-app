<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Application\Monitoring\SentEmails;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Mail\AccountInvitation;
use App\Mail\PasswordResetLink;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * How a person with a password gets one.
 *
 * Owners and staff are created by somebody else, with a random password
 * nobody holds - deliberately, so no shared secret is ever minted or sent.
 * Until this existed, that also meant they could never sign in: there was no
 * invitation and no way to reset. Every owner account the console created
 * was dead on arrival.
 *
 * Two kinds of link, from two separate token tables: an invitation lasts three
 * days and a reset one hour, and neither can overwrite the other.
 */
final class PasswordSetup
{
    /** Why an email was not sent, in the "Emails sent" log. */
    private const NO_MAIL_SERVICE = 'No mail service is set up on this live server (MAIL_MAILER), so the email was not sent.';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Email a set-your-password link to someone just given an account.
     *
     * Returns whether the email went. A failure does not undo the account:
     * the person can still use "forgot password", and the caller tells the
     * administrator so rather than reporting success.
     */
    public function invite(User $user, ?User $invitedBy = null): bool
    {
        if (! self::mailCanDeliver()) {
            app(SentEmails::class)->notSent((string) $user->email, 'AccountInvitation', __('Your TastyLife account is ready'), self::NO_MAIL_SERVICE);

            return false;
        }

        /** @var PasswordBroker $invites */
        $invites = Password::broker('invites');
        // A new link retires any earlier one: the broker keeps one per person.
        $token = $invites->createToken($user);

        $mail = new AccountInvitation(
            user: $user,
            link: $this->link($user, $token, 'invite'),
            invitedBy: $invitedBy?->name,
        );

        try {
            // Queued: a slow mail service must not hold the administrator's
            // request open (audit NF-013). The link is encrypted on the queue.
            Mail::to($user->email)->queue($mail);
        } catch (Throwable $e) {
            Log::warning('Invitation email could not be sent.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            app(SentEmails::class)->failed((string) $user->email, 'AccountInvitation', $mail->subjectForLog(), $e);

            return false;
        }

        $this->audit->record(action: 'auth.invitation.sent', subject: $user, actor: $invitedBy);

        return true;
    }

    /** How many invitations one person may be sent again in an hour. */
    public const RESENDS_PER_HOUR = 3;

    /**
     * Send someone's invitation again (staging report, finding 2): the first
     * email was lost, went to spam or expired after three days.
     *
     * A new link is made and the old one stops working (the broker keeps
     * one link per person). Only for an account that has never signed in -
     * someone who has can use "Forgot password". At most RESENDS_PER_HOUR an
     * hour per person, so the button cannot flood an inbox. Audited.
     *
     * Returns whether the email went, like invite().
     */
    public function resendInvitation(User $user, User $by): bool
    {
        if (! $user->hasAnyRole([Role::TastyLifeAdmin->value, Role::RestaurantOwner->value, Role::RestaurantStaff->value, Role::FleetManager->value])) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'user' => [__('Only restaurant owners, restaurant staff and administrators are invited by email.')],
            ]);
        }

        if ($user->suspended_at !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'user' => [__('This account is stopped. Restart it before sending the invitation again.')],
            ]);
        }

        if ($user->last_login_at !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'user' => [__('This person has already signed in. If they forgot their password, they can use "Forgot password" on the sign-in page.')],
            ]);
        }

        $key = 'invitation-resend:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::RESENDS_PER_HOUR)) {
            throw DomainException::of(ErrorCode::RateLimited, message: __('This invitation was sent again several times in the last hour. Wait :minutes minutes before trying again.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ]));
        }

        RateLimiter::hit($key, 3600);

        $sent = $this->invite($user, $by);

        $this->audit->record(
            action: 'auth.invitation.resent',
            subject: $user,
            actor: $by,
            after: ['sent' => $sent],
        );

        return $sent;
    }

    /**
     * Email a reset link, if there is an account to reset.
     *
     * Says nothing either way. The caller answers the same for an address
     * that exists and one that does not, so this endpoint cannot be used to
     * learn who works at which restaurant.
     */
    public function requestReset(string $email): void
    {
        $user = User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();

        // Customers sign in with a one-time code and have no password to set.
        if ($user === null || $user->suspended_at !== null || $user->hasRole(Role::Customer->value)) {
            return;
        }

        /** @var PasswordBroker $broker */
        $broker = Password::broker('users');

        // The broker's own throttle: one link per address per minute, so the
        // endpoint cannot be used to flood somebody's inbox.
        if ($broker->getRepository()->recentlyCreatedToken($user)) {
            return;
        }

        if (! self::mailCanDeliver()) {
            app(SentEmails::class)->notSent((string) $user->email, 'PasswordResetLink', __('Reset your TastyLife password'), self::NO_MAIL_SERVICE);

            return;
        }

        $token = $broker->createToken($user);
        $mail = new PasswordResetLink(user: $user, link: $this->link($user, $token, 'reset'));

        try {
            Mail::to($user->email)->send($mail);
        } catch (Throwable $e) {
            Log::warning('Password reset email could not be sent.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            app(SentEmails::class)->failed((string) $user->email, 'PasswordResetLink', $mail->subjectForLog(), $e);

            return;
        }

        $this->audit->record(action: 'auth.password.reset_requested', subject: $user);
    }

    /**
     * Whether an email would reach anyone (audit G-5).
     *
     * On a live server with no mail service set up, the "log" mailer wrote the
     * whole email - live password link included - into the log, where anyone
     * reading logs could take over an owner or admin account. There, nothing
     * is written and the caller is told the email did not go.
     */
    public static function mailCanDeliver(): bool
    {
        $mailer = (string) config('mail.default');

        if (app()->environment('production') && in_array($mailer, ['log', 'array'], true)) {
            Log::warning('Account emails are not sent: no mail service is set up (MAIL_MAILER).');

            return false;
        }

        return true;
    }

    /**
     * Set a password from a link, whichever kind of link it was.
     *
     * Every existing session ends: if the reset was needed because somebody
     * else had the password, they should not keep a token they took with it.
     */
    public function complete(string $email, string $token, string $password): User
    {
        $user = User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();

        if ($user === null || $user->suspended_at !== null) {
            throw $this->invalidLink();
        }

        /** @var PasswordBroker $invites */
        $invites = Password::broker('invites');
        /** @var PasswordBroker $resets */
        $resets = Password::broker('users');

        $kind = match (true) {
            $invites->tokenExists($user, $token) => 'invites',
            $resets->tokenExists($user, $token) => 'users',
            default => null,
        };

        if ($kind === null) {
            throw $this->invalidLink();
        }

        DB::transaction(function () use ($user, $password, $kind, $invites, $resets): void {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $user->tokens()->delete();

            // Single use, and both kinds at once: setting a password through
            // an invitation also retires any reset link sent meanwhile.
            $invites->deleteToken($user);
            $resets->deleteToken($user);

            $this->audit->record(
                action: $kind === 'invites' ? 'auth.invitation.accepted' : 'auth.password.reset',
                subject: $user,
                actor: $user,
            );
        });

        return $user;
    }

    /**
     * Change a password while signed in (staging report, S16): the current
     * password first, then the new one. Every other session ends, as after a
     * reset - if somebody else knew the old password, they lose their way in
     * - while the device that made the change stays signed in. Any reset link
     * still open is retired too.
     *
     * @return int how many other sessions were signed out
     */
    public function change(User $user, string $current, string $new, ?int $keepTokenId): int
    {
        // An account with no password (a customer signing in by code) never
        // matches: Hash::check is false for an empty or missing hash.
        if (! Hash::check($current, $user->password)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'current_password' => [__('That is not your current password.')],
            ]);
        }

        if (Hash::check($new, $user->password)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'password' => [__('Choose a new password, different from the current one.')],
            ]);
        }

        return DB::transaction(function () use ($user, $new, $keepTokenId): int {
            $user->forceFill(['password' => Hash::make($new)])->save();
            $signedOut = $user->tokens()->when($keepTokenId !== null, fn ($q) => $q->whereKeyNot($keepTokenId))->delete();

            /** @var PasswordBroker $resets */
            $resets = Password::broker('users');
            $resets->deleteToken($user);

            $this->audit->record(action: 'auth.password.changed', subject: $user, actor: $user, after: ['other_sessions_signed_out' => $signedOut]);

            return $signedOut;
        });
    }

    /**
     * Owners and staff set their password in the owner portal, administrators
     * in the admin console. Drivers have neither, so their link goes to the
     * owner portal's page, which works for any account.
     */
    private function link(User $user, string $token, string $kind): string
    {
        $base = match (true) {
            $user->isAdmin() => config('services.portals.admin_url'),
            // Fleet partners set their password on the fleet portal (docs/fleet/README.md).
            $user->hasRole(Role::FleetManager->value) => config('services.portals.fleet_url'),
            default => config('services.portals.owner_url'),
        };

        return $base.'/set-password?'.http_build_query([
            'token' => $token,
            'email' => $user->email,
            'kind' => $kind,
        ]);
    }

    private function invalidLink(): DomainException
    {
        return DomainException::of(ErrorCode::ValidationFailed, [
            'token' => [__('This link has expired or has already been used. Ask for a new one.')],
        ]);
    }
}
