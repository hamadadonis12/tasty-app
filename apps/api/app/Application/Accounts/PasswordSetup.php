<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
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
            return false;
        }

        /** @var PasswordBroker $invites */
        $invites = Password::broker('invites');
        $token = $invites->createToken($user);

        try {
            // Queued: a slow mail service must not hold the administrator's
            // request open (audit NF-013). The link is encrypted on the queue.
            Mail::to($user->email)->queue(new AccountInvitation(
                user: $user,
                link: $this->link($user, $token, 'invite'),
                invitedBy: $invitedBy?->name,
            ));
        } catch (Throwable $e) {
            Log::warning('Invitation email could not be sent.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $this->audit->record(action: 'auth.invitation.sent', subject: $user, actor: $invitedBy);

        return true;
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
            return;
        }

        $token = $broker->createToken($user);

        try {
            Mail::to($user->email)->send(new PasswordResetLink(
                user: $user,
                link: $this->link($user, $token, 'reset'),
            ));
        } catch (Throwable $e) {
            Log::warning('Password reset email could not be sent.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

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
        $base = $user->isAdmin()
            ? config('services.portals.admin_url')
            : config('services.portals.owner_url');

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
